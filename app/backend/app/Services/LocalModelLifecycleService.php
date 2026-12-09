<?php

namespace App\Services;

use App\Models\SubtitleJob;
use App\Services\Transcription\CohereLocalTranscriptionService;
use App\Services\TranslationAnalysis\LocalFastTranslationService;
use App\Services\TranslationAnalysis\LocalHyTranslationService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Coordinates on-demand model residency for the local Cohere ASR (:8787) and
 * local fast translator (`jinference`, :8788) sidecars so unused models release
 * VRAM/RAM promptly without interrupting active subtitle jobs.
 */
class LocalModelLifecycleService
{
    public const DEFERRED_COHERE_KEY = 'local_model_deferred_unload:cohere_local';

    public const DEFERRED_LOCAL_FAST_KEY = 'local_model_deferred_unload:local_fast_translator';

    public const DEFERRED_LOCAL_HY_KEY = 'local_model_deferred_unload:local_hy_translator';

    private const DEFERRED_TTL_MINUTES = 30;

    public function __construct(
        private readonly CohereLocalTranscriptionService $cohere,
        private readonly LocalFastTranslationService $localFastTranslator,
        private readonly InstanceSettings $instanceSettings,
        private readonly ?LocalHyTranslationService $localHyTranslator = null,
    ) {}

    /**
     * Synchronize local sidecar model residency with the user's current provider selections.
     * Never eagerly loads a standby model — loading happens lazily on generation/preload.
     *
     * @return array{ok: true, actions: list<string>, settings: array<string, mixed>}
     */
    public function sync(
        bool $cohereSelected,
        ?string $cohereModel,
        bool $localFastTranslatorSelected,
        bool $localHyTranslatorSelected = false,
    ): array {
        $actions = [];

        if (! $localFastTranslatorSelected) {
            $qwenHealth = $this->localFastTranslator->liveHealth();
            if ($qwenHealth['loaded']) {
                if ($this->hasActiveLocalFastTranslatorJob()) {
                    $this->setDeferredUnload(self::DEFERRED_LOCAL_FAST_KEY);
                    $actions[] = 'deferred_unload_local_fast_translator';
                } else {
                    $this->clearDeferredUnload(self::DEFERRED_LOCAL_FAST_KEY);
                    if ($this->localFastTranslator->unload()) {
                        $actions[] = 'unloaded_local_fast_translator';
                    }
                }
            } else {
                $this->clearDeferredUnload(self::DEFERRED_LOCAL_FAST_KEY);
            }
        } else {
            $this->clearDeferredUnload(self::DEFERRED_LOCAL_FAST_KEY);
        }

        $hyTranslator = $this->localHyTranslator();
        if (! $localHyTranslatorSelected) {
            $hyHealth = $hyTranslator->liveHealth();
            if ($hyHealth['loaded']) {
                if ($this->hasActiveLocalHyTranslatorJob()) {
                    $this->setDeferredUnload(self::DEFERRED_LOCAL_HY_KEY);
                    $actions[] = 'deferred_unload_local_hy_translator';
                } else {
                    $this->clearDeferredUnload(self::DEFERRED_LOCAL_HY_KEY);
                    if ($hyTranslator->unload()) {
                        $actions[] = 'unloaded_local_hy_translator';
                    }
                }
            } else {
                $this->clearDeferredUnload(self::DEFERRED_LOCAL_HY_KEY);
            }
        } else {
            $this->clearDeferredUnload(self::DEFERRED_LOCAL_HY_KEY);
        }

        $cohereActions = $this->reconcileCohere($cohereSelected, $cohereModel);
        $actions = [...$actions, ...$cohereActions];

        if (in_array('unloaded_cohere', $actions, true) && $localFastTranslatorSelected) {
            if ($this->maybeReloadLocalFastTranslatorForVram()) {
                $actions[] = 'reloaded_local_fast_translator_for_vram';
            }
        }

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
        $actions = $this->reconcileCohere($cohereSelected, $cohereModel);

        if (
            in_array('unloaded_cohere', $actions, true)
            && ! $this->isDeferredUnload(self::DEFERRED_LOCAL_FAST_KEY)
            && $this->maybeReloadLocalFastTranslatorForVram()
        ) {
            $actions[] = 'reloaded_local_fast_translator_for_vram';
        }

        return $actions;
    }

    /**
     * Drain any deferred local-model unloads once no active subtitle jobs need them.
     * Runs on job completion, failure, and cancellation; exits immediately with zero
     * DB/HTTP work when no deferred-unload flags are set.
     */
    public function handleJobFinished(): void
    {
        try {
            $deferredLocalFast = $this->isDeferredUnload(self::DEFERRED_LOCAL_FAST_KEY);
            $deferredLocalHy = $this->isDeferredUnload(self::DEFERRED_LOCAL_HY_KEY);
            $deferredCohere = $this->isDeferredUnload(self::DEFERRED_COHERE_KEY);

            if (! $deferredLocalFast && ! $deferredLocalHy && ! $deferredCohere) {
                return;
            }

            if ($deferredLocalFast && ! $this->hasActiveLocalFastTranslatorJob()) {
                $this->clearDeferredUnload(self::DEFERRED_LOCAL_FAST_KEY);
                $deferredLocalFast = false;
                if ($this->localFastTranslator->liveHealth()['loaded']) {
                    $this->localFastTranslator->unload();
                }
            }

            if ($deferredLocalHy && ! $this->hasActiveLocalHyTranslatorJob()) {
                $this->clearDeferredUnload(self::DEFERRED_LOCAL_HY_KEY);
                $hyTranslator = $this->localHyTranslator();
                if ($hyTranslator->liveHealth()['loaded']) {
                    $hyTranslator->unload();
                }
            }

            $unloadedCohere = false;
            if ($deferredCohere && ! $this->hasActiveCohereJob()) {
                $this->clearDeferredUnload(self::DEFERRED_COHERE_KEY);
                if ($this->cohere->liveHealth()['loaded']) {
                    $unloadedCohere = $this->cohere->unload();
                }
            }

            if ($unloadedCohere && ! $deferredLocalFast) {
                $this->maybeReloadLocalFastTranslatorForVram();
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
            ->where('transcription_provider', 'cohere_local')
            ->exists();
    }

    public function hasActiveLocalFastTranslatorJob(): bool
    {
        return SubtitleJob::query()
            ->whereIn('status', ['queued', 'running'])
            ->where(function ($query): void {
                $query->where('initial_ai_provider', LocalFastTranslationService::PROVIDER_ID);

                if ($this->localFastTranslator->isEnabled()) {
                    $query->orWhere(function ($autoQuery): void {
                        $autoQuery->whereNull('initial_ai_provider')
                            ->whereNotIn('ai_provider', ['codex', 'claude']);
                    });
                }
            })
            ->exists();
    }

    public function hasActiveLocalHyTranslatorJob(): bool
    {
        return SubtitleJob::query()
            ->whereIn('status', ['queued', 'running'])
            ->where('initial_ai_provider', LocalHyTranslationService::PROVIDER_ID)
            ->exists();
    }

    private function localHyTranslator(): LocalHyTranslationService
    {
        return $this->localHyTranslator ?? app(LocalHyTranslationService::class);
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

    /**
     * When Cohere frees VRAM while Qwen is loaded with CPU spillover, reload Qwen
     * so jinference re-plans layers into the newly available GPU memory.
     */
    private function maybeReloadLocalFastTranslatorForVram(): bool
    {
        if (! $this->localFastTranslator->isEnabled() || $this->hasActiveLocalFastTranslatorJob()) {
            return false;
        }

        $qwenHealth = $this->localFastTranslator->liveHealth();
        if (! $qwenHealth['loaded'] || ($qwenHealth['cpuLayers'] ?? 0) <= 0) {
            return false;
        }

        if (! $this->localFastTranslator->unload()) {
            return false;
        }

        return $this->localFastTranslator->load();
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
