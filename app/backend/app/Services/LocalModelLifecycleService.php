<?php

namespace App\Services;

use App\Models\SubtitleJob;
use App\Services\Transcription\CohereLanguageSupport;
use App\Services\Transcription\CohereLocalTranscriptionService;
use Illuminate\Support\Facades\Cache;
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
}
