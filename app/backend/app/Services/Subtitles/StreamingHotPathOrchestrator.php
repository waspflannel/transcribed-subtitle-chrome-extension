<?php

namespace App\Services\Subtitles;

use App\Ai\SubtitleModel;
use App\Exceptions\SubtitleProcessingException;
use App\Models\CachedVideoTranscript;
use App\Models\SubtitleJob;
use App\Services\Audio\ScribeAudioChunker;
use App\Services\Audio\SubtitleAudioWorkspace;
use App\Services\Audio\TemporaryAudioFile;
use App\Services\Audio\YouTubeAudioSource;
use App\Services\InstanceSettings;
use App\Services\Languages\LanguageCatalog;
use App\Services\Transcription\CohereLocalTranscriptionService;
use App\Services\Transcription\ScribeChunkPayloadMerger;
use App\Services\Transcription\ScribeTranscriptNormalizer;
use App\Services\Transcription\TimestampedTranscript;
use App\Services\Transcription\VideoTranscriptCache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

class StreamingHotPathOrchestrator
{
    public function __construct(
        private readonly YouTubeAudioSource $audioSource,
        private readonly ScribeAudioChunker $chunker,
        private readonly CohereLocalTranscriptionService $cohere,
        private readonly ScribeChunkPayloadMerger $chunkMerger,
        private readonly ScribeTranscriptNormalizer $normalizer,
        private readonly VideoTranscriptCache $transcriptCache,
        private readonly SubtitleJobArtifactStore $artifacts,
        private readonly TimestampedSubtitleTrackGenerator $tracks,
        private readonly SubtitleRefinementPipeline $refinement,
        private readonly SubtitleJobFailureHandler $failureHandler,
        private readonly SubtitlePipelineTelemetry $telemetry,
        private readonly SubtitleWorkflowLogger $logger,
    ) {}

    public function isEligible(SubtitleJob $job, bool $hasBrowserCaptions, bool $hasCachedTranscript): bool
    {
        if (! config('subtitles.hot_path.enabled', true) || ! config('subtitles.two_speed.enabled', true)) {
            return false;
        }

        if ($job->use_creator_captions && ! $hasBrowserCaptions) {
            return false;
        }

        if (in_array(SubtitleModel::forJob($job)->provider, ['codex', 'claude'], true)) {
            return false;
        }

        if ($job->transcription_ingestion_mode !== 'upload') {
            return false;
        }

        $maxDuration = max(1, (int) config('subtitles.hot_path.max_duration_seconds', 1800));
        if (is_int($job->video_duration_seconds) && $job->video_duration_seconds > $maxDuration) {
            return false;
        }

        return $hasBrowserCaptions || $hasCachedTranscript;
    }

    /**
     * Execute single-batch instant sources (browser captions or cached transcript)
     * within one worker invocation with zero intermediate queue hops. Multi-batch
     * runs and audio transcription hand off to the parallel pipeline so progressive
     * first-cue delivery and parallel translation workers stay active.
     */
    public function execute(
        SubtitleJob $job,
        string $runId,
        ?CachedVideoTranscript $cached = null,
        bool $hasBrowserCaptions = false,
    ): bool {
        if (! $this->isEligible($job, $hasBrowserCaptions, $cached !== null)) {
            return false;
        }

        $stage = 'acquiring-audio';
        $eventBus = app(SubtitleJobEventBus::class);
        $shouldCleanupWorkspace = true;

        try {
            $resolved = $this->resolveTranscript($job, $runId, $cached, $hasBrowserCaptions, $stage);
            if ($resolved === null) {
                // Post-acquire duration exceeded hot_path.max_duration_seconds: hand off to parallel pipeline.
                $shouldCleanupWorkspace = false;

                return false;
            }
            [$transcript, $durationSeconds] = $resolved;

            if (! $this->isStillRunning($job->id, $runId)) {
                return true;
            }

            $stage = 'tokenizing';
            $draftCues = $this->tracks->draftCues($transcript);
            if ($draftCues === []) {
                throw SubtitleProcessingException::transcriptionFailed('No speech was found in this video.', [
                    'reason' => 'no_speech',
                ]);
            }

            $needsRemoteTranslation = $job->include_translation && $job->source_language !== $job->target_language;
            $plannedBatches = $this->artifacts->batchPlan($draftCues, $job, forPlayback: true);
            if ($needsRemoteTranslation && count($plannedBatches) > 1) {
                // Hand off multi-batch work so subtitle-batch workers translate in parallel.
                $shouldCleanupWorkspace = false;

                return false;
            }

            if ($cached instanceof CachedVideoTranscript && ! $hasBrowserCaptions) {
                $this->telemetry->recordTranscriptCacheHit($job);
            }

            $initialized = DB::transaction(function () use ($job, $runId, $transcript, $draftCues, $durationSeconds): ?SubtitleJob {
                $locked = SubtitleJobLock::current($job->id, $runId);
                if (! $locked instanceof SubtitleJob || $locked->status !== 'running' || $locked->hasReadyTrack()) {
                    return null;
                }

                $updates = [
                    'stage' => 'tokenizing',
                    'progress_percent' => 65,
                ];
                if ($durationSeconds > 0 && $locked->video_duration_seconds === null) {
                    $updates['video_duration_seconds'] = $durationSeconds;
                }
                if ($locked->source_language === 'auto') {
                    $detected = LanguageCatalog::normalizeCode($transcript->language);
                    if ($detected !== null) {
                        $updates['detected_source_language'] = $detected;
                    }
                }
                $locked->update($updates);

                $this->artifacts->putTranscript($locked, $transcript);
                $this->artifacts->putCueCollection($locked, SubtitleJobArtifactStore::DRAFT_CUES, $draftCues);
                $this->telemetry->recordFirstCueAvailable($locked);

                return $locked->refresh();
            }, attempts: 5);

            if ($initialized === null) {
                return true;
            }

            $eventBus->publish($initialized->public_id);

            $pendingBatches = $this->artifacts->pendingAnalysisIndexes($initialized);
            $batchCount = max(1, count($pendingBatches));

            foreach ($pendingBatches as $completedIndex => $batchIndex) {
                $current = $this->loadRunningJob($job->id, $runId);
                if ($current === null) {
                    return true;
                }

                $batch = $this->artifacts->cueBatch($current, SubtitleJobArtifactStore::DRAFT_CUES, $batchIndex);
                $result = $this->withTransientRetry(
                    fn () => $this->refinement->buildFastCues($current, $batch),
                    fn (): bool => $this->isStillRunning($job->id, $runId),
                );

                $saved = DB::transaction(function () use ($job, $runId, $batchIndex, $result, $completedIndex, $batchCount): bool {
                    $locked = SubtitleJobLock::current($job->id, $runId);
                    if (! $locked instanceof SubtitleJob || $locked->status !== 'running' || $locked->hasReadyTrack()) {
                        return false;
                    }

                    $this->artifacts->putCueBatchResult($locked, SubtitleJobArtifactStore::ANALYZED_CUES, $batchIndex, $result);
                    $progress = min(95, 65 + (int) round((($completedIndex + 1) / $batchCount) * 30));
                    $locked->update(['progress_percent' => max($locked->progress_percent, $progress)]);

                    return true;
                }, attempts: 5);

                if (! $saved) {
                    return true;
                }

                if ($batchIndex === 0 && $result->cues !== []) {
                    $lastCue = $result->cues[array_key_last($result->cues)];
                    $this->telemetry->recordFirstAnnotatedCueAvailable($current, (int) $lastCue['endMs']);
                }

                $eventBus->publish($current->public_id);
            }

            $stage = 'finalizing';
            $published = DB::transaction(function () use ($job, $runId): ?array {
                app(InstanceSettings::class)->lockForUpdate();
                $locked = SubtitleJobLock::current($job->id, $runId);
                if (! $locked instanceof SubtitleJob || $locked->status !== 'running' || $locked->hasReadyTrack()) {
                    return null;
                }

                $analyzed = $this->artifacts->cueResultFromBatchArtifacts($locked, SubtitleJobArtifactStore::ANALYZED_CUES);
                $locked->track()->delete();
                $track = $this->tracks->generate(
                    job: $locked,
                    enrichment: $analyzed,
                    qualityTier: 'fast',
                    refinementStatus: 'none',
                );
                $locked->update([
                    'status' => 'completed',
                    'stage' => 'finalizing',
                    'progress_percent' => 100,
                    'quality_tier' => 'fast',
                    'refinement_status' => 'none',
                    'refinement_run_id' => null,
                    'error_code' => null,
                    'error_message' => null,
                    'expires_at' => $track->expires_at,
                ]);
                $this->refinement->dispatchIfEligible($locked, $track);
                $this->artifacts->deleteForJob($locked);

                return [$locked->refresh(), $track];
            }, attempts: 5);

            if ($published !== null) {
                [$completedJob, $track] = $published;
                $completedJob->setRelation('track', $track);
                $this->logger->trackGenerated(
                    job: $completedJob,
                    track: $track,
                    audioDurationSeconds: $durationSeconds,
                );
                $this->telemetry->recordJobCompleted($completedJob);
                $eventBus->publish($completedJob->public_id);
            }

            return true;
        } catch (Throwable $exception) {
            if (! $this->isStillRunning($job->id, $runId)) {
                return true;
            }

            $this->failureHandler->failJob($job->id, $stage, $exception, $runId);

            throw $exception;
        } finally {
            if ($shouldCleanupWorkspace) {
                SubtitleAudioWorkspace::delete($runId);
            }
        }
    }

    /**
     * @return array{TimestampedTranscript, int}|null
     */
    private function resolveTranscript(
        SubtitleJob $job,
        string $runId,
        ?CachedVideoTranscript $cached,
        bool $hasBrowserCaptions,
        string &$stage,
    ): ?array {
        if ($hasBrowserCaptions) {
            $transcript = $this->artifacts->transcript($job);
            $duration = (int) ($job->video_duration_seconds ?? ceil($transcript->durationSeconds ?? 0));

            return [$transcript, max(0, $duration)];
        }

        if ($cached instanceof CachedVideoTranscript) {
            return [
                $this->transcriptCache->transcript($cached),
                (int) $cached->audio_duration_seconds,
            ];
        }

        $stage = 'acquiring-audio';
        $this->telemetry->recordStageStarted($job, 'acquiring-audio');
        $this->logger->audioAcquisitionStarted($job);
        $audioStartedAtMs = $this->telemetry->currentTimeMs();
        $audio = $this->audioSource->acquire(
            youtubeUrl: $job->youtube_url,
            workDirectory: SubtitleAudioWorkspace::directory($runId),
            videoId: $job->youtube_video_id,
        );
        $this->telemetry->recordStageCompleted($job, 'acquiring-audio', $audioStartedAtMs);
        $this->logger->audioAcquisitionCompleted($job, $audio);

        $job->update(['video_duration_seconds' => $audio->durationSeconds]);

        $maxDuration = max(1, (int) config('subtitles.hot_path.max_duration_seconds', 1800));
        if ($audio->durationSeconds > $maxDuration) {
            return null;
        }

        $stage = 'transcribing';
        $job->update(['stage' => 'transcribing', 'progress_percent' => max($job->progress_percent, 40)]);
        $this->logger->transcriptionStarted($job);
        $this->telemetry->recordStageStarted($job, 'transcribing');
        $transcribingStartedAtMs = $this->telemetry->currentTimeMs();

        $chunkPlan = $this->chunker->plan($audio->durationSeconds, 'cohere_local');
        if ($chunkPlan === []) {
            $chunkPlan = [[
                'nominalStart' => 0.0,
                'nominalEnd' => (float) $audio->durationSeconds,
                'audioStart' => 0.0,
                'audioEnd' => (float) $audio->durationSeconds,
            ]];
        }

        $indexedPlan = [];
        foreach (array_values($chunkPlan) as $index => $slice) {
            $indexedPlan[$index] = [
                'chunkIndex' => $index,
                'audioStart' => $slice['audioStart'],
                'nominalStart' => $slice['nominalStart'],
                'nominalEnd' => $index === count($chunkPlan) - 1 ? null : $slice['nominalEnd'],
                'audioEnd' => $slice['audioEnd'],
            ];
        }

        $this->cohere->assertAudioCanBePrepared($audio);
        $preparedAudio = $this->cohere->supportsDirectAudioSlices()
            ? $audio
            : $this->cohere->prepareAudio($audio);

        $rawPayloads = [];
        $totalChunks = max(1, count($indexedPlan));
        $directSlices = $this->cohere->supportsDirectAudioSlices();

        if ($directSlices && count($indexedPlan) > 1) {
            // Run opening chunk 0 solo first so first-cue latency stays minimal and decode cache warms once.
            if (! $this->isStillRunning($job->id, $runId)) {
                return [$this->normalizer->normalize(['words' => [], 'language_code' => $job->source_language], $job->source_language, $audio->durationSeconds), $audio->durationSeconds];
            }

            $opening = $indexedPlan[0];
            $openingStartedAtMs = $this->telemetry->currentTimeMs();
            $openingPayload = $this->withTransientRetry(
                fn () => $this->cohere->transcribeChunk(
                    audio: $preparedAudio,
                    sourceLanguage: $job->source_language,
                    job: $job,
                    startSeconds: $opening['audioStart'],
                    endSeconds: $opening['audioEnd'],
                ),
                fn (): bool => $this->isStillRunning($job->id, $runId),
            );
            $this->telemetry->recordTranscriptionChunkCompleted($job, $opening['chunkIndex'], $openingStartedAtMs, $preparedAudio->sizeBytes);

            $rawPayloads[$opening['chunkIndex']] = [
                'chunkIndex' => $opening['chunkIndex'],
                'audioStartSeconds' => $opening['audioStart'],
                'nominalStartSeconds' => $opening['nominalStart'],
                'nominalEndSeconds' => $opening['nominalEnd'],
                'payload' => $openingPayload,
            ];

            $completedChunks = 1;
            $progress = min(64, 40 + (int) round(($completedChunks / $totalChunks) * 24));
            SubtitleJob::query()->whereKey($job->id)->where('run_id', $runId)
                ->where('status', 'running')
                ->update(['progress_percent' => $progress, 'updated_at' => now()]);

            $batchSize = $this->cohere->batchSize();
            foreach (array_chunk(array_slice($indexedPlan, 1), $batchSize) as $group) {
                if (! $this->isStillRunning($job->id, $runId)) {
                    return [$this->normalizer->normalize(['words' => [], 'language_code' => $job->source_language], $job->source_language, $audio->durationSeconds), $audio->durationSeconds];
                }

                $batchStartedAtMs = $this->telemetry->currentTimeMs();
                if (count($group) === 1) {
                    $slice = $group[0];
                    $payloadsByIndex = [
                        $slice['chunkIndex'] => $this->withTransientRetry(
                            fn () => $this->cohere->transcribeChunk(
                                audio: $preparedAudio,
                                sourceLanguage: $job->source_language,
                                job: $job,
                                startSeconds: $slice['audioStart'],
                                endSeconds: $slice['audioEnd'],
                            ),
                            fn (): bool => $this->isStillRunning($job->id, $runId),
                        ),
                    ];
                } else {
                    $batchSlices = array_map(
                        static fn (array $slice): array => [
                            'chunk_index' => $slice['chunkIndex'],
                            'start_seconds' => $slice['audioStart'],
                            'end_seconds' => $slice['audioEnd'],
                        ],
                        $group,
                    );
                    $payloadsByIndex = $this->withTransientRetry(
                        fn () => $this->cohere->transcribeBatch(
                            audio: $preparedAudio,
                            sourceLanguage: $job->source_language,
                            slices: $batchSlices,
                            job: $job,
                        ),
                        fn (): bool => $this->isStillRunning($job->id, $runId),
                    );
                }

                foreach ($group as $slice) {
                    $chunkIndex = $slice['chunkIndex'];
                    $this->telemetry->recordTranscriptionChunkCompleted($job, $chunkIndex, $batchStartedAtMs, $preparedAudio->sizeBytes);
                    $rawPayloads[$chunkIndex] = [
                        'chunkIndex' => $chunkIndex,
                        'audioStartSeconds' => $slice['audioStart'],
                        'nominalStartSeconds' => $slice['nominalStart'],
                        'nominalEndSeconds' => $slice['nominalEnd'],
                        'payload' => $payloadsByIndex[$chunkIndex],
                    ];
                }

                $completedChunks += count($group);
                $progress = min(64, 40 + (int) round(($completedChunks / $totalChunks) * 24));
                SubtitleJob::query()->whereKey($job->id)->where('run_id', $runId)
                    ->where('status', 'running')
                    ->update(['progress_percent' => $progress, 'updated_at' => now()]);
            }
        } else {
            foreach ($indexedPlan as $completedChunks => $slice) {
                if (! $this->isStillRunning($job->id, $runId)) {
                    return [$this->normalizer->normalize(['words' => [], 'language_code' => $job->source_language], $job->source_language, $audio->durationSeconds), $audio->durationSeconds];
                }

                $chunkIndex = $slice['chunkIndex'];
                $sliceAudio = $preparedAudio;
                $sliceFileToDelete = null;

                if (! $directSlices && count($indexedPlan) > 1) {
                    $sliceAudio = $this->chunker->extractChunk(
                        $preparedAudio,
                        $chunkIndex,
                        $slice['audioStart'],
                        $slice['audioEnd'],
                    );
                    $sliceFileToDelete = $sliceAudio;
                    $startOffset = 0.0;
                    $endOffset = null;
                } else {
                    $startOffset = count($indexedPlan) > 1 ? $slice['audioStart'] : 0.0;
                    $endOffset = count($indexedPlan) > 1 ? $slice['audioEnd'] : null;
                }

                $chunkStartedAtMs = $this->telemetry->currentTimeMs();
                try {
                    $payload = $this->withTransientRetry(
                        fn () => $this->cohere->transcribeChunk(
                            audio: $sliceAudio,
                            sourceLanguage: $job->source_language,
                            job: $job,
                            startSeconds: $startOffset,
                            endSeconds: $endOffset,
                        ),
                        fn (): bool => $this->isStillRunning($job->id, $runId),
                    );
                } finally {
                    if ($sliceFileToDelete instanceof TemporaryAudioFile) {
                        @unlink($sliceFileToDelete->path);
                    }
                }
                $this->telemetry->recordTranscriptionChunkCompleted($job, $chunkIndex, $chunkStartedAtMs, $sliceAudio->sizeBytes);

                $rawPayloads[$chunkIndex] = [
                    'chunkIndex' => $chunkIndex,
                    'audioStartSeconds' => $slice['audioStart'],
                    'nominalStartSeconds' => $slice['nominalStart'],
                    'nominalEndSeconds' => $slice['nominalEnd'],
                    'payload' => $payload,
                ];

                $progress = min(64, 40 + (int) round((($completedChunks + 1) / $totalChunks) * 24));
                SubtitleJob::query()->whereKey($job->id)->where('run_id', $runId)
                    ->where('status', 'running')
                    ->update(['progress_percent' => $progress, 'updated_at' => now()]);
            }
        }

        ksort($rawPayloads);
        $mergedPayload = $this->chunkMerger->merge(array_values($rawPayloads));
        $transcript = $this->normalizer->normalize(
            payload: $mergedPayload,
            requestedSourceLanguage: $job->source_language,
            durationSeconds: $audio->durationSeconds,
        );

        $this->telemetry->recordStageCompleted($job, 'transcribing', $transcribingStartedAtMs);
        $this->logger->transcriptionCompleted($job, $transcript, $audio->durationSeconds);

        try {
            $this->transcriptCache->store(
                youtubeVideoId: $job->youtube_video_id,
                requestedSourceLanguage: $job->source_language,
                transcript: $transcript,
                audioDurationSeconds: $audio->durationSeconds,
                ingestionMode: $job->transcription_ingestion_mode,
                transcriptionProvider: $job->transcription_provider ?: 'cohere_local',
                transcriptionModel: $job->transcription_model,
            );
        } catch (Throwable $exception) {
            Log::warning('backend.transcript_cache_write_failed', [
                'job_id' => $job->public_id,
                'run_id' => $runId,
                'exception' => $exception::class,
            ]);
        }

        return [$transcript, $audio->durationSeconds];
    }

    private function isStillRunning(int $subtitleJobId, string $runId): bool
    {
        return $this->loadRunningJob($subtitleJobId, $runId) !== null;
    }

    private function loadRunningJob(int $subtitleJobId, string $runId): ?SubtitleJob
    {
        $job = SubtitleJob::query()->with('track')->find($subtitleJobId);

        if (! $job instanceof SubtitleJob || $job->status !== 'running' || $job->run_id !== $runId || $job->hasReadyTrack()) {
            return null;
        }

        return $job;
    }

    /**
     * @template T
     *
     * @param  callable(): T  $callback
     * @param  callable(): bool  $isStillActive
     * @return T
     */
    private function withTransientRetry(callable $callback, callable $isStillActive): mixed
    {
        $maxAttempts = 3;
        for ($attempt = 1; $attempt <= $maxAttempts; $attempt++) {
            try {
                return $callback();
            } catch (SubtitleProcessingException $exception) {
                $isRetryable = $exception->isTransient()
                    || ($exception->context['reason'] ?? null) === 'provider_admission';

                if (! $isRetryable || $attempt >= $maxAttempts || ! $isStillActive()) {
                    throw $exception;
                }

                usleep(250_000 * $attempt);
            }
        }

        return $callback();
    }
}
