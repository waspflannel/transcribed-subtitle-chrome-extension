<?php

namespace App\Services;

use App\Models\SubtitleJob;
use App\Services\Transcription\CohereLanguageSupport;
use App\Services\Transcription\CohereLocalTranscriptionService;
use App\Support\ProviderEndpointUrl;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Coordinates on-demand model residency for the local Cohere ASR (:8787)
 * sidecar so unused models release VRAM/RAM promptly without interrupting
 * active subtitle jobs.
 */
class LocalModelLifecycleService
{
    public const DEFERRED_COHERE_KEY = 'local_model_deferred_unload:cohere_local';

    private const DEFERRED_TTL_MINUTES = 30;

    public function __construct(
        private readonly CohereLocalTranscriptionService $cohere,
        private readonly InstanceSettings $instanceSettings,
    ) {}

    /**
     * Synchronize local Cohere ASR residency with the user's current selection.
     * Never eagerly loads a standby model — loading happens lazily on generation/preload.
     *
     * @return array{ok: true, actions: list<string>, settings: array<string, mixed>}
     */
    public function sync(
        bool $cohereSelected,
        ?string $cohereModel = null,
    ): array {
        $actions = $this->reconcileCohere($cohereSelected, $cohereModel);

        return [
            'ok' => true,
            'actions' => $actions,
            'settings' => $this->instanceSettings->summary(),
        ];
    }

    /**
     * Synchronize Cohere residency after a /v1/settings update changes
     * transcriptionProvider or cohereModel.
     *
     * @return list<string>
     */
    public function syncCoherePreference(bool $cohereSelected, ?string $cohereModel = null): array
    {
        return $this->reconcileCohere($cohereSelected, $cohereModel);
    }

    /**
     * Proactively warm standby local ASR and loopback Speed-1 LLM servers on job start
     * using short timeouts so job creation never blocks on full model load.
     */
    public function warmForJob(SubtitleJob $job): void
    {
        if (app()->runningUnitTests() && ! config('subtitles.two_speed.warm_models_in_tests', false)) {
            return;
        }

        try {
            $this->instanceSettings->apply();
        } catch (Throwable) {
            // Best-effort warmup must never fail when settings storage is unavailable.
        }

        if (is_string($job->transcription_provider) && CohereLanguageSupport::isCohereProvider($job->transcription_provider)) {
            $this->warmCohere($job->transcription_provider, $job->transcription_model);
        }

        $hasInitialProvider = is_string($job->initial_ai_provider) && trim($job->initial_ai_provider) !== '';
        $activeProvider = $hasInitialProvider
            ? trim($job->initial_ai_provider)
            : (is_string($job->ai_provider) ? trim($job->ai_provider) : '');
        $selectedModel = $hasInitialProvider ? $job->initial_ai_model : $job->ai_model;

        if ($activeProvider === 'openai_compatible') {
            $this->warmLoopbackOpenAiCompatible($selectedModel);
        }
    }

    /**
     * Drain any deferred Cohere unload once no active subtitle jobs need it.
     * Runs on job completion, failure, and cancellation; exits immediately with zero
     * DB/HTTP work when no deferred-unload flag is set.
     */
    public function handleJobFinished(): void
    {
        try {
            if (! $this->isDeferredUnload(self::DEFERRED_COHERE_KEY)) {
                return;
            }

            if (! $this->hasActiveCohereJob()) {
                $this->clearDeferredUnload(self::DEFERRED_COHERE_KEY);
                if ($this->cohere->liveHealth()['loaded']) {
                    $this->cohere->unload();
                }
            }
        } catch (Throwable $exception) {
            Log::warning('backend.local_model_deferred_unload_failed', [
                'exception' => $exception::class,
                'message' => $exception->getMessage(),
            ]);
        }
    }

    public function hasActiveCohereJob(): bool
    {
        return SubtitleJob::query()
            ->whereIn('status', ['queued', 'running'])
            ->whereIn('transcription_provider', CohereLanguageSupport::PROVIDERS)
            ->exists();
    }

    /**
     * @return list<string>
     */
    private function reconcileCohere(bool $cohereSelected, ?string $cohereModel): array
    {
        $actions = [];

        if (! $cohereSelected) {
            $cohereHealth = $this->cohere->liveHealth();
            if ($cohereHealth['loaded']) {
                if ($this->hasActiveCohereJob()) {
                    $this->setDeferredUnload(self::DEFERRED_COHERE_KEY);
                    $actions[] = 'deferred_unload_cohere';
                } else {
                    $this->clearDeferredUnload(self::DEFERRED_COHERE_KEY);
                    if ($this->cohere->unload()) {
                        $actions[] = 'unloaded_cohere';
                    }
                }
            } else {
                $this->clearDeferredUnload(self::DEFERRED_COHERE_KEY);
            }

            return $actions;
        }

        $this->clearDeferredUnload(self::DEFERRED_COHERE_KEY);

        if (is_string($cohereModel) && trim($cohereModel) !== '') {
            $requestedModel = trim($cohereModel);
            $cohereHealth = $this->cohere->liveHealth();
            if (
                $cohereHealth['loaded']
                && $cohereHealth['model'] !== null
                && $cohereHealth['model'] !== $requestedModel
            ) {
                if ($this->hasActiveCohereJob()) {
                    $this->setDeferredUnload(self::DEFERRED_COHERE_KEY);
                    $actions[] = 'deferred_unload_cohere';
                } elseif ($this->cohere->unload()) {
                    $actions[] = 'unloaded_cohere_for_model_switch';
                }
            }
        }

        return $actions;
    }

    private function isDeferredUnload(string $key): bool
    {
        try {
            return (bool) Cache::get($key, false);
        } catch (Throwable) {
            return false;
        }
    }

    private function setDeferredUnload(string $key): void
    {
        try {
            Cache::put($key, true, now()->addMinutes(self::DEFERRED_TTL_MINUTES));
        } catch (Throwable) {
            // Ignore cache errors.
        }
    }

    private function clearDeferredUnload(string $key): void
    {
        try {
            Cache::forget($key);
        } catch (Throwable) {
            // Ignore cache errors.
        }
    }

    private function warmCohere(string $provider, ?string $jobModel): void
    {
        try {
            $cohereUrl = $this->cohereBaseUrl($provider);
            if ($cohereUrl === '') {
                return;
            }

            $model = is_string($jobModel) && trim($jobModel) !== ''
                ? trim($jobModel)
                : $this->cohere->forProvider($provider)->defaultModel();
            $payload = $model !== '' ? ['model' => $model] : [];

            $request = Http::acceptJson()->connectTimeout(0.3)->timeout(0.5);
            $providerToken = config("ai.providers.{$provider}.key");
            $token = is_string($providerToken) && trim($providerToken) !== ''
                ? trim($providerToken)
                : config('subtitles.cohere.token');
            if (is_string($token) && trim($token) !== '') {
                $request = $request->withToken(trim($token));
            }

            $request->post($cohereUrl.'/v1/load', $payload);
            $this->cohere->forProvider($provider)->clearHealthCache();
        } catch (Throwable) {
            // Best-effort fire-and-continue warmup; sidecar continues loading asynchronously.
        }
    }

    private function warmLoopbackOpenAiCompatible(?string $jobModel): void
    {
        try {
            $baseUrl = trim((string) config('ai.providers.openai_compatible.url', ''));
            if (! ProviderEndpointUrl::isValid($baseUrl) || ! ProviderEndpointUrl::isLoopback($baseUrl)) {
                return;
            }

            $configuredModel = trim((string) config('ai.providers.openai_compatible.models.text.default', ''));
            $model = is_string($jobModel) && trim($jobModel) !== ''
                ? trim($jobModel)
                : ($configuredModel !== '' ? $configuredModel : 'local');

            $configuredKey = config('ai.providers.openai_compatible.key');
            $token = is_string($configuredKey) && trim($configuredKey) !== ''
                ? trim($configuredKey)
                : 'local';

            Http::acceptJson()
                ->withoutRedirecting()
                ->withToken($token)
                ->connectTimeout(0.25)
                ->timeout(0.35)
                ->post(rtrim($baseUrl, '/').'/chat/completions', [
                    'model' => $model,
                    'max_tokens' => 1,
                    'messages' => [
                        ['role' => 'user', 'content' => 'ok'],
                    ],
                ]);
        } catch (Throwable) {
            // Best-effort warmup must never delay or fail job creation.
        }
    }

    private function cohereBaseUrl(string $provider): string
    {
        $providerUrl = trim((string) config("ai.providers.{$provider}.url", ''));
        $fallbackUrl = trim((string) config('subtitles.cohere.url', 'http://127.0.0.1:8787'));
        $url = $providerUrl !== '' ? $providerUrl : ($fallbackUrl !== '' ? $fallbackUrl : 'http://127.0.0.1:8787');

        $fallbackHost = strtolower((string) parse_url($fallbackUrl, PHP_URL_HOST));
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        if ($fallbackHost === 'host.docker.internal' && in_array($host, ['127.0.0.1', 'localhost', '::1', '[::1]'], true)) {
            $parts = parse_url($url);
            if (is_array($parts)) {
                $scheme = $parts['scheme'] ?? 'http';
                $port = isset($parts['port']) ? ':'.$parts['port'] : '';
                $path = $parts['path'] ?? '';
                $url = "{$scheme}://host.docker.internal{$port}{$path}";
            }
        }

        return rtrim($url, '/');
    }
}
