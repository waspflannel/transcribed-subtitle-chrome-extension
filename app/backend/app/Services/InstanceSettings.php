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
use App\Support\ProviderEndpointUrl;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Ai\AiManager;

class InstanceSettings
{
    public const TRANSCRIPTION_PROVIDERS = ['elevenlabs', 'whisper_compatible', 'cohere_local', 'cohere_local_nano', 'gemini_transcribe'];

    public const PROVIDER_LABELS = [
        'openai' => 'OpenAI',
        'cerebras' => 'Cerebras',
        'gemini' => 'Google Gemini',
        'openrouter' => 'OpenRouter',
        'groq' => 'Groq',
        'deepseek' => 'DeepSeek',
        'mistral' => 'Mistral',
        'xai' => 'xAI',
        'openai_compatible' => 'Custom',
        'whisper_compatible' => 'OpenAI Whisper',
        'cohere_local' => 'Cohere Transcribe 2 (2B)',
        'cohere_local_nano' => 'Cohere Transcribe 2 Nano',
        'anthropic' => 'Claude',
        'elevenlabs' => 'ElevenLabs',
        'gemini_transcribe' => 'Gemini Transcribe 1',
        'claude' => 'Claude',
    ];

    private const PROVIDERS = [
        'openai' => ['key' => 'ai.providers.openai.key', 'model' => 'ai.providers.openai.models.text.default', 'customModel' => true, 'customEndpoint' => false],
        'cerebras' => ['key' => 'ai.providers.cerebras.key', 'model' => 'ai.providers.cerebras.models.text.default', 'customModel' => true, 'customEndpoint' => false],
        'gemini' => ['key' => 'ai.providers.gemini.key', 'model' => 'ai.providers.gemini.models.text.default', 'customModel' => true, 'customEndpoint' => false],
        'openrouter' => ['key' => 'ai.providers.openrouter.key', 'model' => 'ai.providers.openrouter.models.text.default', 'customModel' => true, 'customEndpoint' => false],
        'groq' => ['key' => 'ai.providers.groq.key', 'model' => 'ai.providers.groq.models.text.default', 'customModel' => true, 'customEndpoint' => false],
        'deepseek' => ['key' => 'ai.providers.deepseek.key', 'model' => 'ai.providers.deepseek.models.text.default', 'customModel' => true, 'customEndpoint' => false],
        'mistral' => ['key' => 'ai.providers.mistral.key', 'model' => 'ai.providers.mistral.models.text.default', 'customModel' => true, 'customEndpoint' => false],
        'xai' => ['key' => 'ai.providers.xai.key', 'model' => 'ai.providers.xai.models.text.default', 'customModel' => true, 'customEndpoint' => false],
        'openai_compatible' => [
            'key' => 'ai.providers.openai_compatible.key',
            'model' => 'ai.providers.openai_compatible.models.text.default',
            'url' => 'ai.providers.openai_compatible.url',
            'label' => 'ai.providers.openai_compatible.label',
            'customModel' => true,
            'customEndpoint' => true,
        ],
        'whisper_compatible' => [
            'key' => 'ai.providers.whisper_compatible.key',
            'model' => 'ai.providers.whisper_compatible.models.transcription.default',
            'url' => 'ai.providers.whisper_compatible.url',
            'label' => 'ai.providers.whisper_compatible.label',
            'customModel' => true,
            'customEndpoint' => true,
        ],
        'cohere_local' => [
            'key' => 'ai.providers.cohere_local.key',
            'model' => 'ai.providers.cohere_local.models.transcription.default',
            'url' => 'ai.providers.cohere_local.url',
            'label' => 'ai.providers.cohere_local.label',
            'customModel' => true,
            'customEndpoint' => true,
        ],
        'cohere_local_nano' => [
            'key' => 'ai.providers.cohere_local_nano.key',
            'model' => 'ai.providers.cohere_local_nano.models.transcription.default',
            'url' => 'ai.providers.cohere_local_nano.url',
            'label' => 'ai.providers.cohere_local_nano.label',
            'customModel' => true,
            'customEndpoint' => true,
        ],
        // Claude API: default model slug can be customized in Settings; jobs can also pin a slug.
        'anthropic' => ['key' => 'ai.providers.anthropic.key', 'model' => 'ai.providers.anthropic.models.text.default', 'customModel' => true, 'customEndpoint' => false],
        'elevenlabs' => ['key' => 'ai.providers.eleven.key', 'model' => 'ai.providers.eleven.models.transcription.default', 'customModel' => false, 'customEndpoint' => false],
        'gemini_transcribe' => ['key' => 'ai.providers.gemini_transcribe.key', 'model' => 'ai.providers.gemini_transcribe.models.transcription.default', 'customModel' => false, 'customEndpoint' => false],
        // Each Claude job carries its own model, like Codex.
        'claude' => ['key' => 'claude-code.token', 'customModel' => false, 'customEndpoint' => false],
    ];

    /** @return list<string> */
    public static function customModelProviders(): array
    {
        return array_keys(array_filter(self::PROVIDERS, static fn (array $paths): bool => $paths['customModel']));
    }

    /** @return list<string> */
    public static function customEndpointProviders(): array
    {
        return array_keys(array_filter(self::PROVIDERS, static fn (array $paths): bool => $paths['customEndpoint']));
    }

    /** @return list<string> */
    public static function allProviderIds(): array
    {
        return array_keys(self::PROVIDERS);
    }

    public function apply(): void
    {
        $values = $this->stored();

        $txBaseKey = 'ai._base_default_for_transcription';
        $txAppliedKey = 'ai._applied_default_for_transcription';
        $tx = $values['transcriptionProvider'] ?? null;
        if (is_string($tx) && in_array($tx, self::TRANSCRIPTION_PROVIDERS, true)) {
            $mapped = $tx === 'whisper_compatible' ? 'whisper_compatible' : 'eleven';
            if (! config()->has($txAppliedKey)) {
                config([$txBaseKey => config('ai.default_for_transcription', 'eleven')]);
            }
            config(['ai.default_for_transcription' => $mapped, $txAppliedKey => $mapped]);
        } elseif (config()->has($txAppliedKey)) {
            $applied = config($txAppliedKey);
            $base = config($txBaseKey);
            if (config('ai.default_for_transcription') === $applied && $base !== null) {
                config(['ai.default_for_transcription' => $base]);
            }
            config([$txAppliedKey => null]);
        }

        foreach (self::PROVIDERS as $provider => $paths) {
            $changed = false;
            $stored = $values['providers'][$provider] ?? [];
            if (array_key_exists('apiKey', $stored)) {
                $value = $stored['apiKey'];
                $changed = config($paths['key']) !== $value;
                config([$paths['key'] => $value]);
            }

            if ($paths['customModel'] && isset($paths['model'])) {
                $changed = $this->applyOverridableConfig(
                    $paths['model'],
                    "ai.providers.{$provider}._base_model",
                    "ai.providers.{$provider}._applied_model",
                    $stored['model'] ?? null,
                ) || $changed;
            }

            if ($paths['customEndpoint']) {
                $changed = $this->applyOverridableConfig(
                    $paths['url'],
                    "ai.providers.{$provider}._base_url",
                    "ai.providers.{$provider}._applied_url",
                    $stored['baseUrl'] ?? null,
                ) || $changed;
                $changed = $this->applyOverridableConfig(
                    $paths['label'],
                    "ai.providers.{$provider}._base_label",
                    "ai.providers.{$provider}._applied_label",
                    $stored['label'] ?? null,
                ) || $changed;
            }

            // Claude Code, whisper_compatible, cohere_local*, and gemini_transcribe do not use Laravel AI SDK cached instances.
            if ($changed && ! in_array($provider, ['claude', 'whisper_compatible', 'cohere_local', 'cohere_local_nano', 'gemini_transcribe'], true)) {
                app(AiManager::class)->forgetInstance($provider === 'elevenlabs' ? 'eleven' : $provider);
            }
        }

        // Reuse the configured Google Gemini API key for Gemini Transcribe 1 unless explicitly overridden or removed.
        $storedGeminiTx = $values['providers']['gemini_transcribe'] ?? [];
        if (! array_key_exists('apiKey', $storedGeminiTx)) {
            $geminiKey = config('ai.providers.gemini.key');
            $this->applyOverridableConfig(
                'ai.providers.gemini_transcribe.key',
                'ai.providers.gemini_transcribe._base_key',
                'ai.providers.gemini_transcribe._applied_key',
                is_string($geminiKey) && trim($geminiKey) !== '' ? $geminiKey : null,
            );
        } else {
            config(['ai.providers.gemini_transcribe._applied_key' => null]);
        }

        $cohereModel = $values['cohereModel'] ?? null;
        $this->applyOverridableConfig(
            'subtitles.cohere.model',
            'subtitles.cohere._base_model',
            'subtitles.cohere._applied_model',
            is_string($cohereModel) && in_array($cohereModel, CohereLanguageSupport::MODELS, true) ? $cohereModel : null,
        );
    }

    public function transcriptionProvider(): string
    {
        $stored = $this->stored()['transcriptionProvider'] ?? null;
        if (is_string($stored) && in_array($stored, self::TRANSCRIPTION_PROVIDERS, true)) {
            return $stored;
        }

        $configured = (string) config('subtitles.transcription.provider', 'elevenlabs');

        if (in_array($configured, ['cohere_local', 'cohere_local_nano', 'whisper_compatible', 'gemini_transcribe'], true)) {
            return $configured;
        }

        return config('ai.default_for_transcription') === 'whisper_compatible'
            ? 'whisper_compatible'
            : 'elevenlabs';
    }

    public function summary(): array
    {
        $this->apply();
        $providers = [];
        foreach (self::PROVIDERS as $provider => $paths) {
            if ($paths['customEndpoint']) {
                $url = config($paths['url']);
                $label = config($paths['label']);
                $providers[$provider] = [
                    'configured' => $this->isCustomEndpointConfigured($paths),
                    'model' => (string) config($paths['model'], ''),
                    'baseUrl' => is_string($url) && trim($url) !== '' ? trim($url) : null,
                    'label' => is_string($label) && trim($label) !== '' ? trim($label) : (self::PROVIDER_LABELS[$provider] ?? $provider),
                ];

                continue;
            }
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
                $previousBaseUrl = $values['providers'][$provider]['baseUrl']
                    ?? (isset(self::PROVIDERS[$provider]['url']) ? config(self::PROVIDERS[$provider]['url']) : null);
                $hasNewApiKey = is_string($fields['apiKey'] ?? null) && trim($fields['apiKey']) !== '';
                $incomingBaseUrl = array_key_exists('baseUrl', $fields) && is_string($fields['baseUrl'])
                    ? trim($fields['baseUrl'])
                    : null;

                if (
                    (self::PROVIDERS[$provider]['customEndpoint'] ?? false) === true
                    && array_key_exists('baseUrl', $fields)
                    && ! $hasNewApiKey
                    && ProviderEndpointUrl::origin($incomingBaseUrl) !== ProviderEndpointUrl::origin($previousBaseUrl)
                ) {
                    $values['providers'][$provider]['apiKey'] = null;
                }

                foreach ($fields as $field => $value) {
                    if ($field === 'apiKey' && is_string($value) && trim($value) === '') {
                        continue;
                    }
                    if (in_array($field, ['model', 'baseUrl', 'label'], true) && is_string($value)) {
                        $value = trim($value);
                        if ($value === '') {
                            $value = null;
                        }
                    }
                    $values['providers'][$provider][$field] = $value;
                }
            }
            if (isset($patch['transcriptionProvider']) && in_array($patch['transcriptionProvider'], self::TRANSCRIPTION_PROVIDERS, true)) {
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

        $shouldSyncCohere = array_key_exists('transcriptionProvider', $patch)
            || array_key_exists('cohereModel', $patch)
            || array_key_exists('cohere_local', $patch['providers'] ?? [])
            || array_key_exists('cohere_local_nano', $patch['providers'] ?? []);

        if ($shouldSyncCohere) {
            $this->apply();
            $activeTx = $this->transcriptionProvider();
            $cohereSelected = CohereLanguageSupport::isCohereProvider($activeTx);
            app(LocalModelLifecycleService::class)->syncCoherePreference(
                cohereSelected: $cohereSelected,
                cohereModel: $cohereSelected
                    ? app(CohereLocalTranscriptionService::class)->forProvider($activeTx)->defaultModel()
                    : app(CohereLocalTranscriptionService::class)->defaultModel(),
            );
        }

        return $this->summary();
    }

    public function requireGenerationKeys(
        string $selection,
        ?string $transcriptionProvider = null,
        ?string $sourceLanguage = null,
        ?string $initialAiProvider = null,
        bool $refinementEnabled = true,
    ): void {
        $effectiveTranscription = $transcriptionProvider ?? $this->transcriptionProvider();
        if (CohereLanguageSupport::isCohereProvider($effectiveTranscription)) {
            if ($sourceLanguage !== null && ! CohereLanguageSupport::supports($sourceLanguage)) {
                if (! config('subtitles.cohere.fallback_to_elevenlabs', true)) {
                    throw new SubtitleProcessingException('transcription_language_unsupported', 'Cohere Transcribe 2 does not support this language.', 422);
                }
                $this->requireProviderKey('elevenlabs');
            } else {
                $health = app(CohereLocalTranscriptionService::class)->forProvider($effectiveTranscription)->healthSummary();
                if (! $health['configured'] && (! config('subtitles.cohere.fallback_to_elevenlabs', true) || blank(config('ai.providers.eleven.key')))) {
                    throw new SubtitleProcessingException('provider_unavailable', 'Local Cohere ASR sidecar is not ready. Start the sidecar or configure ElevenLabs.', 503);
                }
            }
        } else {
            $this->requireProviderKey($effectiveTranscription);
        }

        if ($initialAiProvider !== null) {
            $this->requireProviderKey($initialAiProvider);
        }

        if ($refinementEnabled || $initialAiProvider === null) {
            $this->requireProviderKey($selection);
        }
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
        if ($paths === null) {
            throw new SubtitleProcessingException('provider_not_configured', 'Configure the '.$provider.' API key in Settings before generating.', 422);
        }
        if ($paths['customEndpoint']) {
            if (! $this->isCustomEndpointConfigured($paths)) {
                $label = config($paths['label']);
                $name = is_string($label) && trim($label) !== '' ? trim($label) : (self::PROVIDER_LABELS[$provider] ?? $provider);
                throw new SubtitleProcessingException('provider_not_configured', 'Configure '.$name.' in Settings before generating.', 422);
            }

            return;
        }
        if (blank(config($paths['key'])) || (isset($paths['model']) && blank(config($paths['model'])))) {
            $label = self::PROVIDER_LABELS[$provider] ?? $provider;
            throw new SubtitleProcessingException('provider_not_configured', 'Configure the '.$label.' API key in Settings before generating.', 422);
        }
        if ($provider === 'claude' && ! ClaudeCodeService::available()) {
            throw new SubtitleProcessingException('provider_not_configured', 'Install Claude Code CLI '.ClaudeCodeService::MINIMUM_VERSION.' or newer on the backend and set CLAUDE_BINARY.', 422);
        }
    }

    public function isCustomEndpointConfiguredFor(string $provider): bool
    {
        $paths = self::PROVIDERS[$provider] ?? null;
        if ($paths === null || ! $paths['customEndpoint']) {
            return false;
        }

        return $this->isCustomEndpointConfigured($paths);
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

    private function applyOverridableConfig(string $configKey, string $baseKey, string $appliedKey, mixed $override): bool
    {
        $changed = false;
        if (is_string($override) && trim($override) !== '') {
            $override = trim($override);
            if (! config()->has($appliedKey)) {
                config([$baseKey => config($configKey)]);
            }
            if (config($configKey) !== $override) {
                $changed = true;
            }
            config([$configKey => $override, $appliedKey => $override]);
        } elseif (config()->has($appliedKey)) {
            $applied = config($appliedKey);
            $base = config($baseKey);
            if (config($configKey) === $applied) {
                $changed = config($configKey) !== $base;
                config([$configKey => $base]);
            }
            config([$appliedKey => null]);
        }

        return $changed;
    }

    /** @param array<string, mixed> $paths */
    private function isCustomEndpointConfigured(array $paths): bool
    {
        $url = config($paths['url']);
        $model = config($paths['model']);
        $key = config($paths['key']);
        if (! is_string($url) || trim($url) === '' || ! ProviderEndpointUrl::isValid($url)) {
            return false;
        }
        if (! is_string($model) || trim($model) === '') {
            return false;
        }

        return filled($key) || ProviderEndpointUrl::isLoopback($url);
    }

    private function stored(): array
    {
        // The app also boots for installation and commands before migrations run.
        return Schema::hasTable('instance_settings')
            ? (InstanceSetting::query()->find(1)?->values ?? [])
            : [];
    }
}
