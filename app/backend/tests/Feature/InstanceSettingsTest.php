<?php

namespace Tests\Feature;

use App\Exceptions\SubtitleProcessingException;
use App\Models\InstanceSetting;
use App\Models\SubtitleJob;
use App\Models\SubtitleTrack;
use App\Services\InstanceSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Ai\AiManager;
use Tests\TestCase;

class InstanceSettingsTest extends TestCase
{
    use RefreshDatabase;

    public function test_settings_encrypt_keys_and_never_return_them(): void
    {
        $this->withHeader('X-Extension-Install-Id', 'install_settings_test');
        $this->putJson('/v1/settings', [
            'providers' => ['openai' => ['apiKey' => 'test-private-key']],
            'retentionDays' => 90,
        ])->assertOk()->assertJsonPath('providers.openai.configured', true)
            ->assertJsonPath('providers.openai.model', 'gpt-6-luna')
            ->assertJsonPath('retentionDays', 90)->assertDontSee('test-private-key');

        $stored = DB::table('instance_settings')->value('values');
        $this->assertStringNotContainsString('test-private-key', $stored);
        $this->assertStringNotContainsString('test-private-key', InstanceSetting::query()->first()->toJson());
        $this->getJson('/v1/settings')->assertOk()->assertDontSee('test-private-key');
        $this->assertSame('test-private-key', config('ai.providers.openai.key'));
    }

    public function test_blank_keys_keep_configuration_and_null_explicitly_clears_it(): void
    {
        config(['ai.providers.openai.key' => 'environment-secret']);
        $this->withHeader('X-Extension-Install-Id', 'install_settings_test');
        $this->getJson('/v1/settings')->assertJsonPath('providers.openai.configured', true)->assertJsonPath('retentionDays', null);
        $this->putJson('/v1/settings', ['providers' => ['openai' => ['apiKey' => '  ']]])
            ->assertOk()->assertJsonPath('providers.openai.configured', true);
        $this->assertSame('environment-secret', config('ai.providers.openai.key'));
        $this->putJson('/v1/settings', ['providers' => ['openai' => ['apiKey' => null]], 'retentionDays' => null])
            ->assertOk()->assertJsonPath('providers.openai.configured', false)->assertJsonPath('retentionDays', null);
        $this->assertNull(config('ai.providers.openai.key'));
    }

    public function test_validation_rejects_unsupported_provider_fields_and_invalid_retention_without_echoing_keys(): void
    {
        $this->withHeader('X-Extension-Install-Id', 'install_settings_test')
            ->putJson('/v1/settings', [
                'providers' => ['openai' => ['apiKey' => 'do-not-echo', 'url' => 'https://attacker.invalid']],
                'retentionDays' => 0,
            ])->assertUnprocessable()->assertDontSee('do-not-echo');
        $this->assertDatabaseCount('instance_settings', 0);
    }

    public function test_existing_worker_process_reloads_database_settings_and_forgets_cached_ai_provider(): void
    {
        $settings = app(InstanceSettings::class);
        $settings->update(['providers' => ['openai' => ['apiKey' => 'first-key']]]);
        $firstProvider = app(AiManager::class)->textProvider('openai');
        InstanceSetting::query()->findOrFail(1)->update(['values' => [
            'providers' => ['openai' => ['apiKey' => 'rotated-key', 'model' => 'new-model']],
        ]]);
        $settings->apply();
        $this->assertSame('rotated-key', config('ai.providers.openai.key'));
        $this->assertSame('new-model', config('ai.providers.openai.models.text.default'));
        $this->assertNotSame($firstProvider, app(AiManager::class)->textProvider('openai'));

        // Resetting model to null restores the backend default and invalidates the cached provider.
        $secondProvider = app(AiManager::class)->textProvider('openai');
        $settings->update(['providers' => ['openai' => ['model' => null]]]);
        $this->assertSame('gpt-6-luna', config('ai.providers.openai.models.text.default'));
        $this->assertNotSame($secondProvider, app(AiManager::class)->textProvider('openai'));
    }

    public function test_generation_requires_the_selected_provider_key(): void
    {
        config(['ai.providers.eleven.key' => 'eleven-key', 'ai.providers.openai.key' => null]);
        $this->expectException(SubtitleProcessingException::class);
        $this->expectExceptionMessage('Configure the OpenAI API key');
        app(InstanceSettings::class)->requireGenerationKeys('openai');
    }

    public function test_custom_models_save_for_byok_api_providers_and_reject_unsafe_or_forbidden_overrides(): void
    {
        $this->withExtensionInstall('install_settings_test');

        $this->putJson('/v1/settings', [
            'providers' => [
                'openrouter' => ['apiKey' => 'or-secret', 'model' => 'anthropic/claude-sonnet-4'],
                'gemini' => ['apiKey' => 'gem-secret', 'model' => 'gemini-2.5-pro'],
            ],
        ])->assertOk()
            ->assertJsonPath('providers.openrouter.configured', true)
            ->assertJsonPath('providers.openrouter.model', 'anthropic/claude-sonnet-4')
            ->assertJsonPath('providers.gemini.configured', true)
            ->assertJsonPath('providers.gemini.model', 'gemini-2.5-pro')
            ->assertDontSee('or-secret')
            ->assertDontSee('gem-secret');

        config(['ai.providers.eleven.key' => 'eleven-key']);
        app(InstanceSettings::class)->requireGenerationKeys('openrouter');

        $this->putJson('/v1/settings', [
            'providers' => ['openrouter' => ['model' => null]],
        ])->assertOk()->assertJsonPath('providers.openrouter.model', 'openai/gpt-4.1-mini');

        foreach (['../etc', 'a..b', 'bad model'] as $unsafeModel) {
            $this->putJson('/v1/settings', ['providers' => ['openrouter' => ['model' => $unsafeModel]]])
                ->assertUnprocessable();
        }
        foreach (['elevenlabs', 'claude'] as $provider) {
            $this->putJson('/v1/settings', ['providers' => [$provider => ['model' => 'custom-model']]])
                ->assertUnprocessable();
        }
        $this->putJson('/v1/settings', ['providers' => ['anthropic' => ['model' => 'claude-sonnet-4-6']]])
            ->assertOk()
            ->assertJsonPath('providers.anthropic.model', 'claude-sonnet-4-6');
    }

    public function test_settings_reject_retired_routing_provider_and_return_only_supported_providers(): void
    {
        $this->withExtensionInstall('install_settings_test')
            ->putJson('/v1/settings', ['providers' => ['typesafe' => ['apiKey' => 'never-save-this-key']]])
            ->assertUnprocessable()->assertDontSee('never-save-this-key');
        $this->assertDatabaseCount('instance_settings', 0);
        $this->getJson('/v1/settings')->assertOk()->assertJsonCount(13, 'providers')->assertJsonMissingPath('providers.claude.model')
            ->assertJsonPath('transcriptionProvider', 'elevenlabs')
            ->assertJsonMissingPath('providers.typesafe');
    }

    public function test_custom_openai_compatible_and_whisper_compatible_endpoints_enforce_url_safety_and_loopback_keys(): void
    {
        $this->withExtensionInstall('install_settings_test');

        // Reject unsafe or non-loopback HTTP URLs.
        foreach (['http://example.com/v1', 'https://169.254.169.254/latest', 'https://192.168.1.10/v1', 'ftp://localhost/v1'] as $badUrl) {
            $this->putJson('/v1/settings', [
                'providers' => ['openai_compatible' => ['baseUrl' => $badUrl, 'model' => 'llama3']],
            ])->assertUnprocessable();
        }

        // Loopback http:// works without an API key (e.g. Ollama / llama-server).
        $this->putJson('/v1/settings', [
            'providers' => ['openai_compatible' => [
                'label' => 'Ollama',
                'baseUrl' => 'http://127.0.0.1:11434/v1',
                'model' => 'qwen2.5:7b',
                'apiKey' => null,
            ]],
        ])->assertOk()
            ->assertJsonPath('providers.openai_compatible.configured', true)
            ->assertJsonPath('providers.openai_compatible.label', 'Ollama')
            ->assertJsonPath('providers.openai_compatible.baseUrl', 'http://127.0.0.1:11434/v1')
            ->assertJsonPath('providers.openai_compatible.model', 'qwen2.5:7b');

        // Public https:// requires an API key to be configured.
        $this->putJson('/v1/settings', [
            'providers' => ['openai_compatible' => [
                'label' => 'Together',
                'baseUrl' => 'https://api.together.xyz/v1',
                'model' => 'meta-llama/Llama-3.3-70B',
                'apiKey' => null,
            ]],
        ])->assertOk()->assertJsonPath('providers.openai_compatible.configured', false);

        $this->putJson('/v1/settings', [
            'providers' => ['openai_compatible' => ['apiKey' => 'tog-secret']],
        ])->assertOk()->assertJsonPath('providers.openai_compatible.configured', true)->assertDontSee('tog-secret');

        // Whisper-compatible transcription provider and switching transcriptionProvider.
        $this->putJson('/v1/settings', [
            'transcriptionProvider' => 'whisper_compatible',
            'providers' => ['whisper_compatible' => [
                'label' => 'Groq Whisper',
                'baseUrl' => 'https://api.groq.com/openai/v1',
                'model' => 'whisper-large-v3',
                'apiKey' => 'gsk-secret',
            ]],
        ])->assertOk()
            ->assertJsonPath('transcriptionProvider', 'whisper_compatible')
            ->assertJsonPath('providers.whisper_compatible.configured', true)
            ->assertJsonPath('providers.whisper_compatible.label', 'Groq Whisper')
            ->assertDontSee('gsk-secret');

        app(InstanceSettings::class)->requireGenerationKeys('openai_compatible');

        // Removing custom endpoint clears configured status.
        $this->putJson('/v1/settings', [
            'providers' => ['openai_compatible' => ['apiKey' => null, 'baseUrl' => null, 'model' => null]],
        ])->assertOk()->assertJsonPath('providers.openai_compatible.configured', false);
    }

    public function test_claude_settings_save_only_the_token_and_never_return_it(): void
    {
        $this->withExtensionInstall('install_settings_test')->getJson('/v1/settings')->assertOk()
            ->assertJsonMissingPath('providers.claude.model')->assertJsonMissingPath('providers.claude.thinking');

        $this->putJson('/v1/settings', ['providers' => ['claude' => ['apiKey' => 'claude-private-token']]])
            ->assertOk()->assertJsonPath('providers.claude.configured', true)
            ->assertDontSee('claude-private-token');
        $this->assertStringNotContainsString('claude-private-token', DB::table('instance_settings')->value('values'));

        config(['claude-code.token' => null]);
        app(InstanceSettings::class)->apply();
        $this->assertSame('claude-private-token', config('claude-code.token'));
    }

    public function test_claude_settings_reject_the_removed_model_and_thinking_fields(): void
    {
        $this->withExtensionInstall('install_settings_test');
        foreach ([['model' => 'sonnet'], ['thinking' => 'medium']] as $fields) {
            $this->putJson('/v1/settings', ['providers' => ['claude' => $fields]])->assertUnprocessable();
        }
        $this->assertDatabaseCount('instance_settings', 0);
    }

    public function test_retention_changes_update_existing_tracks_and_completed_jobs_from_generation_time(): void
    {
        $this->freezeTime();
        $job = SubtitleJob::factory()->create(['status' => 'completed', 'expires_at' => now()->addDays(30)]);
        $track = SubtitleTrack::factory()->create(['subtitle_job_id' => $job->id, 'generated_at' => now()->subDays(3)]);
        $settings = app(InstanceSettings::class);
        $settings->update(['retentionDays' => null]);
        $this->assertNull($job->refresh()->expires_at);
        $this->assertNull($track->refresh()->expires_at);
        $settings->update(['retentionDays' => 7]);
        $this->assertSame(now()->addDays(4)->toDateTimeString(), $job->refresh()->expires_at->toDateTimeString());
        $this->assertSame(now()->addDays(4)->toDateTimeString(), $track->refresh()->expires_at->toDateTimeString());
    }
}
