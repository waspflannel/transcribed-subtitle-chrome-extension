<?php

namespace App\Services\Subtitles;

use App\Ai\SubtitleModel;
use App\Exceptions\SubtitleProcessingException;
use App\Models\SubtitleJob;
use App\Services\Text\SubtitleText;
use App\Services\TranslationAnalysis\LaravelAiTranslationAnalysisProvider;
use Illuminate\Support\Facades\DB;
use Throwable;

class SubtitleCueBatchProcessor
{
    public function __construct(
        private readonly LaravelAiTranslationAnalysisProvider $translationAnalysis,
        private readonly SubtitleJobArtifactStore $artifacts,
        private readonly SubtitleJobFailureHandler $failureHandler,
        private readonly SubtitlePipelineTelemetry $telemetry,
    ) {}

    public function analyzeCueBatch(
        int $subtitleJobId,
        int $batchIndex,
        string $runId,
        ?int $queuedAtMs = null,
        bool $bestEffort = false,
    ): void {
        $job = $this->loadRunningJob($subtitleJobId, $runId);

        if ($job === null || $this->artifacts->hasArtifact($job, SubtitleJobArtifactStore::ANALYZED_CUES, $batchIndex)) {
            return;
        }

        if (! $bestEffort) {
            $this->telemetry->recordQueueWait($job, 'tokenizing', $batchIndex, $queuedAtMs, SubtitleQueue::FAMILY_BATCH);
            $this->telemetry->recordStageStarted($job, 'tokenizing', $batchIndex, SubtitleQueue::FAMILY_BATCH);
        }

        try {
            $startedAtMs = $this->telemetry->currentTimeMs();
            $includeTranslation = $job->include_translation && $job->source_language !== $job->target_language;
            ['batch' => $batch, 'context' => $context] = $this->artifacts->cueBatchWithContext($job, SubtitleJobArtifactStore::DRAFT_CUES, $batchIndex);
            $includeRomanization = $job->include_romanization && SubtitleText::hasNonLatinCues($batch);

            if ($job->usesTwoSpeedPipeline()) {
                $onCueUpdated = null;
                if (count($batch) >= 4) {
                    $streamedCues = [];
                    $updatedCount = 0;
                    $lastFlushNs = hrtime(true);
                    $flushImmediately = (bool) config('subtitles.streaming.flush_partial_batches_immediately', false);
                    $batchTotal = count($batch);
                    $onCueUpdated = function (array $updatedCue) use (
                        $job,
                        $batchIndex,
                        $batchTotal,
                        &$streamedCues,
                        &$updatedCount,
                        &$lastFlushNs,
                        $flushImmediately,
                    ): void {
                        $cueId = $updatedCue['cueId'] ?? null;
                        if (! is_string($cueId)) {
                            return;
                        }
                        $isNewCue = ! isset($streamedCues[$cueId]);
                        $streamedCues[$cueId] = $updatedCue;
                        if ($isNewCue) {
                            $updatedCount++;
                        }
                        if ($updatedCount >= $batchTotal) {
                            return;
                        }
                        $nowNs = hrtime(true);
                        if ($updatedCount % 3 === 0 && ($flushImmediately || ($nowNs - $lastFlushNs) >= 100_000_000)) {
                            $lastFlushNs = $nowNs;
                            try {
                                $this->artifacts->putStreamingCueBatchProgress($job, $batchIndex, array_values($streamedCues));
                                app(SubtitleJobEventBus::class)->publish($job->public_id);
                            } catch (Throwable) {
                                // Best-effort intra-batch progress flush must never interrupt translation.
                            }
                        }
                    };
                }
                $result = app(SubtitleRefinementPipeline::class)->buildFastCues($job, $batch, $onCueUpdated);
            } else {
                $selection = is_string($job->initial_ai_provider) && in_array($job->initial_ai_provider, ['codex', 'claude'], true)
                    ? new SubtitleModel($job->initial_ai_provider, (string) $job->initial_ai_model, (bool) $job->initial_ai_fast_mode)
                    : SubtitleModel::forJob($job);
                $result = $this->translationAnalysis->analyzeCueBatch(
                    batch: $batch,
                    allCues: $context,
                    sourceLanguage: $job->source_language,
                    targetLanguage: $job->target_language,
                    includeTranslation: $includeTranslation,
                    includeRomanization: $includeRomanization,
                    beforeRetry: fn (): bool => $this->loadRunningJob($subtitleJobId, $runId) !== null,
                    selection: $selection,
                    job: $job,
                );
            }

            $job = $this->loadRunningJob($subtitleJobId, $runId);

            if ($job === null) {
                return;
            }

            DB::transaction(function () use ($job, $batchIndex, $result, $startedAtMs, $bestEffort): void {
                $job = SubtitleJobLock::current($job->id, $job->run_id);
                if ($job === null || $job->status !== 'running' || $job->hasReadyTrack()) {
                    return;
                }
                if ($this->artifacts->hasArtifact($job, SubtitleJobArtifactStore::ANALYZED_CUES, $batchIndex)) {
                    return;
                }
                if ($bestEffort) {
                    $this->telemetry->recordStageStarted($job, 'tokenizing', $batchIndex, SubtitleQueue::FAMILY_BATCH);
                }
                $this->artifacts->putCueBatchResult($job, SubtitleJobArtifactStore::ANALYZED_CUES, $batchIndex, $result);
                if ($batchIndex === 0) {
                    $this->telemetry->recordFirstAnnotatedCueAvailable($job, $result->cues[array_key_last($result->cues)]['endMs']);
                }
                $this->telemetry->recordStageCompleted($job, 'tokenizing', $startedAtMs, $batchIndex);
                DB::afterCommit(fn () => app(SubtitleJobEventBus::class)->publish($job->public_id));
            }, attempts: 5);
        } catch (Throwable $exception) {
            if ($bestEffort || $this->loadRunningJob($subtitleJobId, $runId) === null) {
                return;
            }

            if (! ($exception instanceof SubtitleProcessingException && $exception->isTransient())) {
                $this->failureHandler->failJob($subtitleJobId, 'tokenizing', $exception, $runId, [
                    'batch_index' => $batchIndex,
                ]);
            }

            throw $exception;
        }
    }

    private function loadRunningJob(int $subtitleJobId, string $runId): ?SubtitleJob
    {
        $job = SubtitleJob::query()
            ->with('track')
            ->find($subtitleJobId);

        if ($job === null) {
            return null;
        }

        if ($job->run_id !== $runId) {
            $this->telemetry->recordStaleRunSkipped($job, $runId, (string) ($job->stage ?? 'unknown'));

            return null;
        }

        if ($job->status !== 'running' || $job->hasReadyTrack()) {
            return null;
        }

        return $job;
    }
}
