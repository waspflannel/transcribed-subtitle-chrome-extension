<?php

namespace Tests\Feature;

use App\Models\SubtitleJob;
use App\Services\LocalModelLifecycleService;
use App\Services\Subtitles\SubtitleJobService;
use App\Services\Transcription\CohereLanguageSupport;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class LocalModelLifecycleTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'subtitles.cohere.url' => 'http://127.0.0.1:8787',
            'subtitles.cohere.model' => 'cohere-transcribe-2.0-nano',
        ]);

        Cache::forget(LocalModelLifecycleService::DEFERRED_COHERE_KEY);
        Http::preventStrayRequests();
    }

    public function test_standby_health_reports_available_configured_and_not_loaded(): void
    {
        Http::fake([
            '127.0.0.1:8787/health' => Http::response([
                'ok' => true,
                'loaded' => false,
                'model' => 'cohere-transcribe-2.0-nano',
                'backend' => 'torch',
                'device' => 'cuda',
                'languages' => CohereLanguageSupport::CODES,
            ]),
        ]);

        $this->withExtensionInstall('install_standby_health_test')
            ->getJson('/v1/settings')
            ->assertOk()
            ->assertJsonPath('cohereLocal.available', true)
            ->assertJsonPath('cohereLocal.configured', true)
            ->assertJsonPath('cohereLocal.loaded', false)
            ->assertJsonMissingPath('localFastTranslator')
            ->assertJsonMissingPath('localHyTranslator');
    }

    public function test_unselecting_cohere_unloads_cohere(): void
    {
        $cohereLoaded = true;

        Http::fake([
            '127.0.0.1:8787/health' => function () use (&$cohereLoaded) {
                return Http::response([
                    'ok' => true,
                    'loaded' => $cohereLoaded,
                    'model' => 'cohere-transcribe-2.0-nano',
                ]);
            },
            '127.0.0.1:8787/v1/unload' => function () use (&$cohereLoaded) {
                $cohereLoaded = false;

                return Http::response(['ok' => true, 'loaded' => false]);
            },
        ]);

        $this->withExtensionInstall('install_unload_cohere_test')
            ->postJson('/v1/local-models/sync', [
                'cohereSelected' => false,
            ])
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('actions', ['unloaded_cohere'])
            ->assertJsonPath('settings.cohereLocal.loaded', false)
            ->assertJsonPath('settings.cohereLocal.configured', true);

        Http::assertSent(fn (Request $request): bool => $request->method() === 'POST'
            && $request->url() === 'http://127.0.0.1:8787/v1/unload');
    }

    public function test_switching_cohere_model_unloads_mismatched_loaded_model(): void
    {
        $cohereLoaded = true;

        Http::fake([
            '127.0.0.1:8787/health' => function () use (&$cohereLoaded) {
                return Http::response([
                    'ok' => true,
                    'loaded' => $cohereLoaded,
                    'model' => 'cohere-transcribe-2.0-nano',
                ]);
            },
            '127.0.0.1:8787/v1/unload' => function () use (&$cohereLoaded) {
                $cohereLoaded = false;

                return Http::response(['ok' => true, 'loaded' => false]);
            },
        ]);

        $this->withExtensionInstall('install_cohere_model_switch_test')
            ->postJson('/v1/local-models/sync', [
                'cohereSelected' => true,
                'cohereModel' => 'cohere-transcribe-2.0',
            ])
            ->assertOk()
            ->assertJsonPath('actions', ['unloaded_cohere_for_model_switch'])
            ->assertJsonPath('settings.cohereLocal.loaded', false);
    }

    public function test_active_job_defers_unload_until_job_finishes(): void
    {
        $cohereLoaded = true;

        $job = SubtitleJob::factory()->create([
            'status' => 'running',
            'stage' => 'transcribing',
            'transcription_provider' => 'cohere_local',
            'ai_provider' => 'openai',
        ]);

        Http::fake([
            '127.0.0.1:8787/health' => function () use (&$cohereLoaded) {
                return Http::response([
                    'ok' => true,
                    'loaded' => $cohereLoaded,
                    'model' => 'cohere-transcribe-2.0-nano',
                ]);
            },
            '127.0.0.1:8787/v1/unload' => function () use (&$cohereLoaded) {
                $cohereLoaded = false;

                return Http::response(['ok' => true, 'loaded' => false]);
            },
        ]);

        $this->withExtensionInstall('install_deferred_unload_test')
            ->postJson('/v1/local-models/sync', [
                'cohereSelected' => false,
            ])
            ->assertOk()
            ->assertJsonPath('actions', [
                'deferred_unload_cohere',
            ]);

        $this->assertTrue($cohereLoaded);
        $this->assertTrue((bool) Cache::get(LocalModelLifecycleService::DEFERRED_COHERE_KEY));

        // Cancelling the active job triggers handleJobFinished() after commit and drains deferred unloads.
        app(SubtitleJobService::class)->cancel($job);

        $this->assertFalse($cohereLoaded);
        $this->assertFalse((bool) Cache::get(LocalModelLifecycleService::DEFERRED_COHERE_KEY));
    }

    public function test_changing_transcription_provider_via_put_settings_unloads_cohere(): void
    {
        $cohereLoaded = true;

        Http::fake([
            '127.0.0.1:8787/health' => function () use (&$cohereLoaded) {
                return Http::response([
                    'ok' => true,
                    'loaded' => $cohereLoaded,
                    'model' => 'cohere-transcribe-2.0-nano',
                ]);
            },
            '127.0.0.1:8787/v1/unload' => function () use (&$cohereLoaded) {
                $cohereLoaded = false;

                return Http::response(['ok' => true, 'loaded' => false]);
            },
        ]);

        $this->withExtensionInstall('install_settings_unload_cohere_test')
            ->putJson('/v1/settings', [
                'transcriptionProvider' => 'elevenlabs',
            ])
            ->assertOk()
            ->assertJsonPath('transcriptionProvider', 'elevenlabs')
            ->assertJsonPath('cohereLocal.loaded', false);

        $this->assertFalse($cohereLoaded);
        Http::assertSent(fn (Request $request): bool => $request->method() === 'POST'
            && $request->url() === 'http://127.0.0.1:8787/v1/unload');
    }

    public function test_older_sidecar_returning_404_on_unload_succeeds_gracefully(): void
    {
        Http::fake([
            '127.0.0.1:8787/health' => Http::response([
                'ok' => true,
                'loaded' => true,
                'model' => 'cohere-transcribe-2.0-nano',
            ]),
            '127.0.0.1:8787/v1/unload' => Http::response(['detail' => 'Not Found'], 404),
        ]);

        $this->withExtensionInstall('install_older_sidecar_404_test')
            ->postJson('/v1/local-models/sync', [
                'cohereSelected' => false,
            ])
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('actions', []);
    }

    public function test_sync_endpoint_requires_install_id_and_validates_payload(): void
    {
        $this->postJson('/v1/local-models/sync', [
            'cohereSelected' => false,
        ])->assertUnprocessable();

        $this->withExtensionInstall('install_sync_validation_test')
            ->postJson('/v1/local-models/sync', [
                'cohereSelected' => 'not-a-bool',
                'cohereModel' => 'unknown-model',
            ])
            ->assertUnprocessable();
    }
}
