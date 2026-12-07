<?php

namespace App\Services;

use App\Exceptions\SubtitleProcessingException;
use App\Models\InstanceSetting;
use App\Models\SubtitleJob;
use App\Models\SubtitleTrack;
use App\Services\ClaudeCode\ClaudeAccountService;
use App\Services\ClaudeCode\ClaudeCodeService;
use App\Services\Codex\CodexService;
use App\Services\Transcription\CohereLanguageSupport;
use App\Services\Transcription\CohereLocalTranscriptionService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Ai\AiManager;

class InstanceSettings
{
    private const PROVIDERS = [
        'openai' => ['key' => 'ai.providers.openai.key', 'model' => 'ai.providers.openai.models.text.default'],
        'cerebras' => ['key' => 'ai.providers.cerebras.key', 'model' => 'ai.providers.cerebras.models.text.default'],
        // Claude API: each job carries its own model.
        'anthropic' => ['key' => 'ai.providers.anthropic.key'],
        'elevenlabs' => ['key' => 'ai.providers.eleven.key', 'model' => 'ai.providers.eleven.models.transcription.default'],
        // Each Claude job carries its own model, like Codex.
        'claude' => ['key' => 'claude-code.token'],
    ];

    public function apply(): void
    {
        $values = $this->stored();
        foreach (self::PROVIDERS as $provider => $paths) {
            $changed = false;
            if (array_key_exists('apiKey', $values['providers'][$provider] ?? [])) {
                $value = $values['providers'][$provider]['apiKey'];
                $changed = config($paths['key']) !== $value;
                config([$paths['key'] => $value]);
            }
            // Claude Code runs as a CLI, not a Laravel AI SDK provider.
            if ($changed && $provider !== 'claude') {
                app(AiManager::class)->forgetInstance($provider === 'elevenlabs' ? 'eleven' : $provider);
            }
        }

        $cohereModel = $values['cohereModel'] ?? null;
        if (is_string($cohereModel) && in_array($cohereModel, CohereLanguageSupport::MODELS, true)) {
            config(['subtitles.cohere.model' => $cohereModel]);
        }
    }

    public function transcriptionProvider(): string
    {
        $stored = $this->stored()['transcriptionProvider'] ?? null;
        if (is_string($stored) && in_array($stored, ['elevenlabs', 'cohere_local'], true)) {
            return $stored;
        }

        $configured = (string) config('subtitles.transcription.provider', 'elevenlabs');

        return in_array($configured, ['elevenlabs', 'cohere_local'], true) ? $configured : 'elevenlabs';
    }

    public function summary(): array
    {
        $this->apply();
        $providers = [];
        foreach (self::PROVIDERS as $provider => $paths) {
            $providers[$provider] = ['configured' => filled(config($paths['key']))];
            if (isset($paths['model'])) {
                $providers[$provider]['model'] = (string) config($paths['model']);
            }
        }
        $providers['claude']['available'] = ClaudeCodeService::available();
        // A Claude sign-in counts the same as a pasted setup-token.
        $providers['claude']['configured'] = $providers['claude']['configured'] || app(ClaudeAccountService::class)->connected();

        return [
            'providers' => $providers,
            'transcriptionProvider' => $this->transcriptionProvider(),
            'cohereLocal' => app(CohereLocalTranscriptionService::class)->healthSummary(),
            'retentionDays' => $this->retentionDays(),
        ];
    }

    public function update(array $patch): array
    {
        DB::transaction(function () use ($patch): void {
            $settings = $this->lockForUpdate();
            $values = $settings->values;
            foreach ($patch['providers'] ?? [] as $provider => $fields) {
                foreach ($fields as $field => $value) {
                    if ($field === 'apiKey' && is_string($value) && trim($value) === '') {
                        continue;
                    }
                    $values['providers'][$provider][$field] = $value;
                }
            }
            if (isset($patch['transcriptionProvider']) && in_array($patch['transcriptionProvider'], ['elevenlabs', 'cohere_local'], true)) {
                $values['transcriptionProvider'] = $patch['transcriptionProvider'];
            }
            if (isset($patch['cohereModel']) && in_array($patch['cohereModel'], CohereLanguageSupport::MODELS, true)) {
                $values['cohereModel'] = $patch['cohereModel'];
            }
            if (array_key_exists('retentionDays', $patch)) {
                $values['retentionDays'] = $patch['retentionDays'];
                SubtitleTrack::query()->select(['id', 'subtitle_job_id', 'generated_at'])->chunkById(200, function ($tracks) use ($patch): void {
                    foreach ($tracks as $track) {
                        $expiresAt = $patch['retentionDays'] === null ? null : $track->generated_at->addDays($patch['retentionDays']);
                        SubtitleJob::query()->whereKey($track->subtitle_job_id)->where('status', 'completed')->update(['expires_at' => $expiresAt]);
                        $track->update(['expires_at' => $expiresAt]);
                    }
                });
            }
            $settings->update(['values' => $values]);
        });

        return $this->summary();
    }

    public function requireGenerationKeys(string $selection, ?string $transcriptionProvider = null, ?string $sourceLanguage = null): void
    {
        $effectiveTranscription = $transcriptionProvider ?? $this->transcriptionProvider();
        if ($effectiveTranscription === 'cohere_local') {
            if ($sourceLanguage !== null && ! CohereLanguageSupport::supports($sourceLanguage)) {
                if (! config('subtitles.cohere.fallback_to_elevenlabs', true)) {
                    throw new SubtitleProcessingException('transcription_language_unsupported', 'Cohere Transcribe 2 does not support this language.', 422);
                }
                $this->requireProviderKey('elevenlabs');
            } else {
                $health = app(CohereLocalTranscriptionService::class)->healthSummary();
                if (! $health['configured'] && (! config('subtitles.cohere.fallback_to_elevenlabs', true) || blank(config('ai.providers.eleven.key')))) {
                    throw new SubtitleProcessingException('provider_unavailable', 'Local Cohere ASR sidecar is not ready. Start the sidecar or configure ElevenLabs.', 503);
                }
            }
        } else {
            $this->requireProviderKey('elevenlabs');
        }

        $this->requireProviderKey($selection);
    }

    public function requireProviderKey(string $provider): void
    {
        if ($provider === 'codex') {
            app(CodexService::class)->requireConnected();

            return;
        }
        if ($provider === 'claude' && app(ClaudeAccountService::class)->connected()) {
            if (! ClaudeCodeService::available()) {
                throw new SubtitleProcessingException('provider_not_configured', 'Install Claude Code CLI '.ClaudeCodeService::MINIMUM_VERSION.' or newer on the backend and set CLAUDE_BINARY.', 422);
            }

            return;
        }
        $this->apply();
        $provider = $provider === 'eleven' ? 'elevenlabs' : $provider;
        $paths = self::PROVIDERS[$provider] ?? null;
        if ($paths === null || blank(config($paths['key'])) || (isset($paths['model']) && blank(config($paths['model'])))) {
            throw new SubtitleProcessingException('provider_not_configured', 'Configure the '.($provider === 'anthropic' ? 'Claude' : $provider).' API key in Settings before generating.', 422);
        }
        if ($provider === 'claude' && ! ClaudeCodeService::available()) {
            throw new SubtitleProcessingException('provider_not_configured', 'Install Claude Code CLI '.ClaudeCodeService::MINIMUM_VERSION.' or newer on the backend and set CLAUDE_BINARY.', 422);
        }
    }

    public function retentionDays(): ?int
    {
        return $this->stored()['retentionDays'] ?? null;
    }

    /** Acquire inside a transaction, before job or track locks. */
    public function lockForUpdate(): InstanceSetting
    {
        InstanceSetting::query()->firstOrCreate(['id' => 1], ['values' => []]);

        return InstanceSetting::query()->lockForUpdate()->findOrFail(1);
    }

    private function stored(): array
    {
        // The app also boots for installation and commands before migrations run.
        return Schema::hasTable('instance_settings')
            ? (InstanceSetting::query()->find(1)?->values ?? [])
            : [];
    }
}
