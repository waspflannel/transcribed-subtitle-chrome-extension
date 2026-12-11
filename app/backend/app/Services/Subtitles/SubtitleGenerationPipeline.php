<?php

namespace App\Services\Subtitles;

use App\Exceptions\SubtitleProcessingException;
use App\Jobs\AnalyzeSubtitleCueBatch;
use App\Jobs\MergeSubtitleTranscript;
use App\Jobs\OptimizeSubtitleAudio;
use App\Jobs\PrepareSubtitleCuesAfterAnalysisBatches;
use App\Jobs\TranscribeSubtitleAudioChunk;
use App\Jobs\TranscribeSubtitleAudioChunkBatch;
use App\Models\CachedVideoTranscript;
use App\Models\SubtitleJob;
use App\Services\Audio\AudioPrefetchService;
use App\Services\Audio\ScribeAudioChunker;
use App\Services\Audio\SubtitleAudioWorkspace;
use App\Services\Audio\TemporaryAudioFile;
use App\Services\Audio\YouTubeAudioSource;
use App\Services\Audio\YouTubeCreatorCaptions;
use App\Services\InstanceSettings;
use App\Services\Languages\LanguageCatalog;
use App\Services\LocalModelLifecycleService;
use App\Services\Text\SubtitleText;
use App\Services\Transcription\CohereLanguageSupport;
use App\Services\Transcription\CohereLocalTranscriptionService;
use App\Services\Transcription\ElevenLabsScribeTranscriptionService;
use App\Services\Transcription\ScribeTranscriptNormalizer;
use App\Services\Transcription\TimestampedTranscript;
use App\Services\Transcription\TranscriptionProvider;
use App\Services\Transcription\TranscriptionProviderResolver;
use App\Services\Transcription\VideoTranscriptCache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

class SubtitleGenerationPipeline
{
    public function __construct(
        private readonly YouTubeAudioSource $audioSource,
        private readonly ElevenLabsScribeTranscriptionService $transcriptionService,
        private readonly ScribeAudioChunker $chunker,
        private readonly VideoTranscriptCache $transcriptCache,
        private readonly TimestampedSubtitleTrackGenerator $tracks,
        private readonly SubtitleWorkflowLogger $logger,
        private readonly SubtitleJobArtifactStore $artifacts,
        private readonly SubtitlePipelineTelemetry $telemetry,
        private readonly SubtitleBatchDispatcher $batchDispatcher,
        private readonly SubtitleJobFailureHandler $failureHandler,
    ) {}

    /**
     * Generation stage 1: claim the preparing job and download the source
     * audio, then hand off to OptimizeSubtitleAudio. A cached transcript
     * skips the audio stages and queues its persisted transcript continuation.
     */
    public function acquireAudioAndContinue(int $subtitleJobId, string $runId, ?int $queuedAtMs = null): void
    {
        // A delivery can die after committing its handoff but before publishing it.
        // Replay the durable continuation; downstream run locks/results drop duplicates.
        $current = $this->loadRunningJob($subtitleJobId, $runId);
        if ($current === null) {
            return;
        }
        if ($current->stage === 'acquiring-audio' && $this->artifacts->hasArtifact($current, SubtitleJobArtifactStore::TRANSCRIPT)) {
            $job = $this->claimAcquisition($subtitleJobId, $runId);
            if ($job !== null) {
                MergeSubtitleTranscript::dispatch($job->id, $job->run_id, $this->telemetry->currentTimeMs())
                    ->onQueue(SubtitleQueue::batchName());
            }

            return;
        }
        if ($current->stage === 'optimizing-audio') {
            $this->dispatchAcquiredAudio($current);

            return;
        }
        if ($current->stage === 'transcribing') {
            $this->dispatchPlannedTranscription($current);

            return;
        }
        if ($current->stage === 'tokenizing') {
            DB::transaction(function () use ($subtitleJobId, $runId): void {
                $job = $this->lockRunningJob($subtitleJobId, $runId);
                if ($job?->stage === 'tokenizing') {
                    $this->dispatchAnalysisIndexes($job, $this->artifacts->pendingAnalysisIndexes($job));
                }
            }, attempts: 5);

            return;
        }

        $job = $this->claimAcquisition($subtitleJobId, $runId);

        if ($job === null) {
            return;
        }

        $this->telemetry->recordQueueWait($job, 'acquiring-audio', null, $queuedAtMs);

        $stage = 'acquiring-audio';

        try {
            $hasBrowserCaptions = $job->transcript_source === 'browser_captions'
                && $this->artifacts->hasArtifact($job, SubtitleJobArtifactStore::TRANSCRIPT);

            $cached = $hasBrowserCaptions ? null : $this->transcriptCache->find(
                $job->youtube_video_id,
                $job->source_language,
                $job->transcription_ingestion_mode,
                $job->transcription_provider ?: 'elevenlabs',
                $job->transcription_model,
            );

            if ($job->use_creator_captions && ! $hasBrowserCaptions && ! $this->artifacts->hasArtifact($job, 'creator_captions')) {
                $this->artifacts->putCreatorCaptions($job, app(YouTubeCreatorCaptions::class)->fetch($job));
            }

            $hotPath = app(StreamingHotPathOrchestrator::class);
            if ($hotPath->isEligible($job, $hasBrowserCaptions, $cached !== null)
                && $hotPath->execute($job, $runId, $cached, $hasBrowserCaptions)) {
                return;
            }

            if ($hasBrowserCaptions) {
                $stage = 'transcribing';
                $this->continueWithBrowserCaptions($job);

                return;
            }
            // A cached transcript for this video makes acquire, optimize, and
            // transcribe unnecessary -- roughly 45% of a job's wall time.

            if ($cached !== null) {
                $stage = 'transcribing';
                $this->continueWithCachedTranscript($job, $cached);

                return;
            }

            $this->telemetry->recordStageStarted($job, 'acquiring-audio');
            $this->logger->audioAcquisitionStarted($job);

            $audioStartedAtMs = $this->telemetry->currentTimeMs();
            if ($job->transcription_ingestion_mode === 'youtube_url') {
                $this->dispatchUrlTranscription($job, $audioStartedAtMs);

                return;
            }
            $provider = $this->transcriptionProviderForJob($job);
            $workDirectory = SubtitleAudioWorkspace::directory($runId);
            $prefetchedAudio = app(AudioPrefetchService::class)->copyPrefetchedAudio($job->youtube_video_id, $workDirectory);
            if ($prefetchedAudio !== null) {
                Log::info('backend.audio_prefetch_hit', [
                    'job_id' => $job->public_id,
                    'youtube_video_id' => $job->youtube_video_id,
                ]);
            }
            $audio = $prefetchedAudio ?? $this->audioSource->acquire(
                youtubeUrl: $job->youtube_url,
                workDirectory: $workDirectory,
                videoId: $job->youtube_video_id,
            );

            $chunkPlan = [];
            $usesCohereSlices = CohereLanguageSupport::isCohereProvider($provider->providerId()) && $provider->supportsDirectAudioSlices();
            $inlineDirect = $usesCohereSlices
                || (config('subtitles.audio_preparation.inline_direct_optimization', true)
                    && config('subtitles.audio_preparation.direct_chunks', false)
                    && $audio->mimeType === 'audio/mp4'
                    && ($chunkPlan = $this->chunker->plan($audio->durationSeconds, $provider->providerId())) !== []);
            if ($inlineDirect) {
                $provider->assertAudioCanBePrepared($audio);
                if ($chunkPlan === []) {
                    $chunkPlan = $this->chunker->plan($audio->durationSeconds, $provider->providerId());
                }
            }

            $prefetchedChunk0Payload = null;
            if (
                $inlineDirect
                && $prefetchedAudio !== null
                && CohereLanguageSupport::isCohereProvider($provider->providerId())
                && $job->source_language === 'auto'
            ) {
                $chunk0Bounds = $chunkPlan === []
                    ? ['audioStart' => 0.0, 'audioEnd' => null]
                    : $chunkPlan[0];
                $expectedModel = $job->transcription_model ?: $provider->defaultModel();
                $prefetchedChunk0Payload = app(AudioPrefetchService::class)->matchingPrefetchedChunk0(
                    youtubeVideoId: $job->youtube_video_id,
                    model: $expectedModel,
                    audioStartSeconds: (float) $chunk0Bounds['audioStart'],
                    audioEndSeconds: $chunk0Bounds['audioEnd'] !== null ? (float) $chunk0Bounds['audioEnd'] : null,
                );
                if ($prefetchedChunk0Payload !== null) {
                    Log::info('backend.audio_prefetch_chunk0_hit', [
                        'job_id' => $job->public_id,
                        'youtube_video_id' => $job->youtube_video_id,
                    ]);
                }
            }

            $continued = DB::transaction(function () use (
                $subtitleJobId,
                $runId,
                $audio,
                $audioStartedAtMs,
                $inlineDirect,
                $chunkPlan,
                $prefetchedChunk0Payload,
            ): bool {
                $currentJob = $this->lockRunningJob($subtitleJobId, $runId);

                if (! $currentJob instanceof SubtitleJob) {
                    return false;
                }

                $currentJob->update(['video_duration_seconds' => $audio->durationSeconds]);
                $this->logger->audioAcquisitionCompleted($currentJob, $audio);
                $this->telemetry->recordStageCompleted($currentJob, 'acquiring-audio', $audioStartedAtMs);

                if ($inlineDirect) {
                    $chunks = $chunkPlan === []
                        ? [['audioStart' => 0.0, 'nominalStart' => 0.0, 'nominalEnd' => null, 'audioEnd' => null]]
                        : $chunkPlan;
                    $chunkJobs = $this->buildChunkJobs($subtitleJobId, $runId, $audio, $chunks);
                    $this->persistTranscriptionPlanAndMarkTranscribing(
                        $currentJob,
                        $audio,
                        $chunkPlan,
                        $chunkJobs,
                    );
                    if ($prefetchedChunk0Payload !== null) {
                        $firstChunkJob = $chunkJobs[0];
                        $this->artifacts->putTranscriptChunk(
                            job: $currentJob,
                            chunkIndex: 0,
                            chunkCount: count($chunkJobs),
                            payload: $prefetchedChunk0Payload,
                            audioStartSeconds: $firstChunkJob->audioStartSeconds,
                            nominalStartSeconds: $firstChunkJob->nominalStartSeconds,
                            nominalEndSeconds: $firstChunkJob->nominalEndSeconds,
                            nextAudioStartSeconds: $firstChunkJob->nextAudioStartSeconds,
                        );
                    }
                    DB::afterCommit(function () use ($currentJob, $prefetchedChunk0Payload): void {
                        if ($prefetchedChunk0Payload !== null) {
                            $this->publishTranscribedPrefix($currentJob->id, $currentJob->run_id);
                        }
                        $this->dispatchPlannedTranscription($currentJob);
                        app(SubtitleJobEventBus::class)->publish($currentJob->public_id);
                    });

                    return true;
                }

                $this->markJobRunning($currentJob, 'optimizing-audio', 35);
                $this->artifacts->putAcquiredAudio($currentJob, $audio);
                DB::afterCommit(function () use ($currentJob): void {
                    $this->dispatchAcquiredAudio($currentJob);
                    app(SubtitleJobEventBus::class)->publish($currentJob->public_id);
                });

                return true;
            }, attempts: 5);

            if (! $continued) {
                SubtitleAudioWorkspace::delete($runId);
            }
        } catch (Throwable $exception) {
            SubtitleAudioWorkspace::delete($runId);
            $this->failureHandler->failJob($subtitleJobId, $stage, $exception, $runId);

            throw $exception;
        }
    }

    private function dispatchUrlTranscription(SubtitleJob $job, int $startedAtMs): void
    {
        $duration = $this->audioSource->validatedDuration(
            'https://www.youtube.com/watch?v='.$job->youtube_video_id);

        DB::transaction(function () use ($job, $duration, $startedAtMs): void {
            $currentJob = $this->lockRunningJob($job->id, $job->run_id);
            if ($currentJob === null) {
                return;
            }
            $currentJob->update(['video_duration_seconds' => $duration]);
            $this->telemetry->recordStageCompleted($currentJob, 'acquiring-audio', $startedAtMs);
            $this->markJobRunning($currentJob, 'transcribing', 50);
            $this->logger->transcriptionStarted($currentJob);
            $this->telemetry->recordStageStarted($currentJob, 'transcribing');
            $transcribingStartedAtMs = $this->telemetry->currentTimeMs();
            $this->artifacts->putTranscriptionPlan($currentJob, [
                'audio' => null,
                'chunks' => [['audioStartSeconds' => 0.0, 'nominalStartSeconds' => 0.0, 'nominalEndSeconds' => null]],
                'startedAtMs' => $transcribingStartedAtMs,
                'dispatched' => false,
            ]);
            DB::afterCommit(fn () => $this->dispatchPlannedTranscription($currentJob));
        }, attempts: 5);
    }

    private function dispatchAcquiredAudio(SubtitleJob $job): void
    {
        DB::transaction(function () use ($job): void {
            $job = $this->lockRunningJob($job->id, $job->run_id);
            if ($job?->stage !== 'optimizing-audio') {
                return;
            }
            $audio = $this->artifacts->acquiredAudio($job);
            if ($audio !== null) {
                $job->touch();
                OptimizeSubtitleAudio::dispatch($job->id, $job->run_id, $audio)
                    ->onQueue(SubtitleQueue::generationName())->afterCommit();
            }
        }, attempts: 5);
    }

    /**
     * Generation stage 2: normalize the audio for Scribe, plan its chunks,
     * and fan out extraction/upload jobs as a generation-family batch whose
     * completion merges the transcript. Audio too short to chunk rides the
     * same path as a single whole-file chunk.
     */
    public function optimizeAudioAndDispatchTranscription(
        int $subtitleJobId,
        string $runId,
        TemporaryAudioFile $audio,
        ?int $queuedAtMs = null,
    ): void {
        $job = $this->loadRunningJob($subtitleJobId, $runId);

        if ($job === null) {
            SubtitleAudioWorkspace::delete($runId);

            return;
        }

        if ($job->stage === 'transcribing') {
            $this->dispatchPlannedTranscription($job);

            return;
        }
        if ($job->stage !== 'optimizing-audio') {
            return;
        }

        $this->telemetry->recordQueueWait($job, 'optimizing-audio', null, $queuedAtMs);

        $stage = 'optimizing-audio';

        try {
            $this->telemetry->recordStageStarted($job, 'optimizing-audio');

            $audioOptimizationStartedAtMs = $this->telemetry->currentTimeMs();
            // Direct seeking shifts WebM/Opus audio by its codec delay. Keep
            // that source on the whole-file normalization path.
            $provider = $this->transcriptionProviderForJob($job);
            $usesCohereSlices = CohereLanguageSupport::isCohereProvider($job->transcription_provider ?: 'elevenlabs')
                && $provider->supportsDirectAudioSlices();
            $directChunks = $usesCohereSlices
                || (config('subtitles.audio_preparation.direct_chunks', false)
                    && $audio->mimeType === 'audio/mp4'
                    && $this->chunker->plan($audio->durationSeconds, $job->transcription_provider) !== []);
            if ($directChunks) {
                $provider->assertAudioCanBePrepared($audio);
            }
            $preparedAudio = $directChunks ? $audio : $provider->prepareAudio($audio);
            $stage = 'transcribing';
            $chunkPlan = $this->chunker->plan($preparedAudio->durationSeconds, $job->transcription_provider);
            $chunks = $chunkPlan === []
                ? [['audioStart' => 0.0, 'nominalStart' => 0.0, 'nominalEnd' => null, 'audioEnd' => null]]
                : $chunkPlan;
            $chunkJobs = $this->buildChunkJobs($subtitleJobId, $runId, $preparedAudio, $chunks);

            $continued = DB::transaction(function () use (
                $subtitleJobId,
                $runId,
                $preparedAudio,
                $chunkPlan,
                $chunkJobs,
                $audioOptimizationStartedAtMs,
            ): bool {
                $currentJob = $this->lockRunningJob($subtitleJobId, $runId);

                if (! $currentJob instanceof SubtitleJob || $currentJob->stage !== 'optimizing-audio') {
                    return false;
                }

                $this->telemetry->recordStageCompleted($currentJob, 'optimizing-audio', $audioOptimizationStartedAtMs);
                $this->persistTranscriptionPlanAndMarkTranscribing(
                    $currentJob,
                    $preparedAudio,
                    $chunkPlan,
                    $chunkJobs,
                );
                DB::afterCommit(function () use ($currentJob): void {
                    $this->dispatchPlannedTranscription($currentJob);
                    app(SubtitleJobEventBus::class)->publish($currentJob->public_id);
                });

                return true;
            }, attempts: 5);

            if (! $continued && $this->loadRunningJob($subtitleJobId, $runId) === null) {
                SubtitleAudioWorkspace::delete($runId);
            }
        } catch (Throwable $exception) {
            SubtitleAudioWorkspace::delete($runId);
            $this->failureHandler->failJob($subtitleJobId, $stage, $exception, $runId);

            throw $exception;
        }
    }

    private function dispatchPlannedTranscription(SubtitleJob $job): void
    {
        $job = $this->loadRunningJob($job->id, $job->run_id);
        if ($job === null || $job->stage !== 'transcribing') {
            return;
        }
        $plan = $this->artifacts->transcriptionPlan($job);
        if ($plan === null || $plan['dispatched']) {
            return;
        }
        $audio = $plan['audio'] === null ? null : new TemporaryAudioFile(...$plan['audio']);
        $chunkCount = count($plan['chunks']);
        $provider = $this->transcriptionProviderForJob($job);

        $pendingSlices = [];
        foreach (array_values($plan['chunks']) as $index => $bounds) {
            $chunkIndex = is_int($bounds['chunkIndex'] ?? null) ? $bounds['chunkIndex'] : $index;
            if ($this->artifacts->hasArtifact($job, SubtitleJobArtifactStore::TRANSCRIPT_CHUNK, $chunkIndex)) {
                continue;
            }
            $pendingSlices[] = [
                'chunkIndex' => $chunkIndex,
                'audioStartSeconds' => (float) $bounds['audioStartSeconds'],
                'nominalStartSeconds' => (float) $bounds['nominalStartSeconds'],
                'nominalEndSeconds' => isset($bounds['nominalEndSeconds']) ? (float) $bounds['nominalEndSeconds'] : null,
                'nextAudioStartSeconds' => isset($bounds['nextAudioStartSeconds']) ? (float) $bounds['nextAudioStartSeconds'] : null,
                'audioEndSeconds' => isset($bounds['audioEndSeconds']) ? (float) $bounds['audioEndSeconds'] : null,
            ];
        }

        if ($pendingSlices === []) {
            MergeSubtitleTranscript::dispatch($job->id, $job->run_id, $plan['startedAtMs'])
                ->onConnection(SubtitleQueue::batchConnection())
                ->onQueue(SubtitleQueue::batchName());
            $this->artifacts->putTranscriptionPlan($job, [...$plan, 'dispatched' => true]);

            return;
        }

        $playheadOrdered = ! $job->use_creator_captions && ($job->playhead_seconds ?? 0) > 0 && count($pendingSlices) > 1;
        if ($playheadOrdered) {
            $pendingSlices = array_values($this->chunker->orderChunksForPlayhead($pendingSlices, $job->playhead_seconds));
        }

        $useCohereBatches = CohereLanguageSupport::isCohereProvider($job->transcription_provider ?: 'elevenlabs')
            && $provider instanceof CohereLocalTranscriptionService
            && $provider->supportsDirectAudioSlices()
            && $audio !== null
            && $chunkCount > 1;

        if ($useCohereBatches) {
            $chain = [];
            $tailSlices = $pendingSlices;

            // Always run the lead slice (opening chunk 0, or the playhead chunk) solo first so first-cue latency is never blocked behind tail batches.
            if ($pendingSlices[0]['chunkIndex'] === 0 || $playheadOrdered) {
                $first = $pendingSlices[0];
                $chain[] = new TranscribeSubtitleAudioChunk(
                    subtitleJobId: $job->id,
                    chunkIndex: $first['chunkIndex'],
                    chunkCount: $chunkCount,
                    runId: $job->run_id,
                    chunkAudio: $audio,
                    audioStartSeconds: $first['audioStartSeconds'],
                    nominalStartSeconds: $first['nominalStartSeconds'],
                    nominalEndSeconds: $first['nominalEndSeconds'],
                    nextAudioStartSeconds: $first['nextAudioStartSeconds'],
                    audioEndSeconds: $first['audioEndSeconds'],
                );
                $tailSlices = array_slice($pendingSlices, 1);
            }

            $batchSize = $provider->batchSize();
            foreach (array_chunk($tailSlices, $batchSize) as $group) {
                $allBounded = count($group) > 1
                    && count(array_filter($group, static fn (array $slice): bool => $slice['audioEndSeconds'] !== null)) === count($group);
                if ($allBounded) {
                    $chain[] = new TranscribeSubtitleAudioChunkBatch(
                        subtitleJobId: $job->id,
                        chunkCount: $chunkCount,
                        runId: $job->run_id,
                        chunkAudio: $audio,
                        slices: $group,
                    );
                } else {
                    foreach ($group as $slice) {
                        $chain[] = new TranscribeSubtitleAudioChunk(
                            subtitleJobId: $job->id,
                            chunkIndex: $slice['chunkIndex'],
                            chunkCount: $chunkCount,
                            runId: $job->run_id,
                            chunkAudio: $audio,
                            audioStartSeconds: $slice['audioStartSeconds'],
                            nominalStartSeconds: $slice['nominalStartSeconds'],
                            nominalEndSeconds: $slice['nominalEndSeconds'],
                            nextAudioStartSeconds: $slice['nextAudioStartSeconds'],
                            audioEndSeconds: $slice['audioEndSeconds'],
                        );
                    }
                }
            }

            // Chain [lead slice (if pending), tail batch 1, tail batch 2, ...] inside the transcription batch so the lead slice
            // runs first without competing for the single local GPU while prefix analysis fans out in parallel.
            $this->batchDispatcher->dispatchTranscription($job, [$chain], $plan['startedAtMs']);
            $this->artifacts->putTranscriptionPlan($job, [...$plan, 'dispatched' => true]);

            return;
        }

        if (method_exists($provider, 'transcribeChunksPool') && $audio !== null && count($pendingSlices) > 1) {
            $first = $pendingSlices[0];
            $chain = [
                new TranscribeSubtitleAudioChunk(
                    subtitleJobId: $job->id,
                    chunkIndex: $first['chunkIndex'],
                    chunkCount: $chunkCount,
                    runId: $job->run_id,
                    chunkAudio: $audio,
                    audioStartSeconds: $first['audioStartSeconds'],
                    nominalStartSeconds: $first['nominalStartSeconds'],
                    nominalEndSeconds: $first['nominalEndSeconds'],
                    nextAudioStartSeconds: $first['nextAudioStartSeconds'],
                    audioEndSeconds: $first['audioEndSeconds'],
                ),
            ];

            foreach (array_chunk(array_slice($pendingSlices, 1), 10) as $group) {
                $allBounded = count(array_filter($group, static fn (array $slice): bool => $slice['audioEndSeconds'] !== null)) === count($group);
                if ($allBounded) {
                    $chain[] = new TranscribeSubtitleAudioChunkBatch(
                        subtitleJobId: $job->id,
                        chunkCount: $chunkCount,
                        runId: $job->run_id,
                        chunkAudio: $audio,
                        slices: $group,
                    );
                } else {
                    foreach ($group as $slice) {
                        $chain[] = new TranscribeSubtitleAudioChunk(
                            subtitleJobId: $job->id,
                            chunkIndex: $slice['chunkIndex'],
                            chunkCount: $chunkCount,
                            runId: $job->run_id,
                            chunkAudio: $audio,
                            audioStartSeconds: $slice['audioStartSeconds'],
                            nominalStartSeconds: $slice['nominalStartSeconds'],
                            nominalEndSeconds: $slice['nominalEndSeconds'],
                            nextAudioStartSeconds: $slice['nextAudioStartSeconds'],
                            audioEndSeconds: $slice['audioEndSeconds'],
                        );
                    }
                }
            }

            $this->batchDispatcher->dispatchTranscription($job, [$chain], $plan['startedAtMs']);
            $this->artifacts->putTranscriptionPlan($job, [...$plan, 'dispatched' => true]);

            return;
        }

        $chunks = [];
        foreach ($pendingSlices as $slice) {
            $chunks[] = new TranscribeSubtitleAudioChunk(
                subtitleJobId: $job->id,
                chunkIndex: $slice['chunkIndex'],
                chunkCount: $chunkCount,
                runId: $job->run_id,
                chunkAudio: $audio,
                audioStartSeconds: $slice['audioStartSeconds'],
                nominalStartSeconds: $slice['nominalStartSeconds'],
                nominalEndSeconds: $slice['nominalEndSeconds'],
                nextAudioStartSeconds: $slice['nextAudioStartSeconds'],
                audioEndSeconds: $slice['audioEndSeconds'],
            );
        }
        // A crash after publishing may replay this batch; chunk locks and artifacts
        // make duplicate members harmless. The plan recovers a lost publication.
        $this->batchDispatcher->dispatchTranscription($job, $chunks, $plan['startedAtMs']);
        $this->artifacts->putTranscriptionPlan($job, [...$plan, 'dispatched' => true]);
    }

    /**
     * Generation stage 3, one queue job per chunk: upload the chunk to
     * Scribe and store the raw payload for the merge stage.
     */
    public function transcribeAudioChunk(
        int $subtitleJobId,
        string $runId,
        int $chunkIndex,
        int $chunkCount,
        ?TemporaryAudioFile $chunkAudio,
        float $audioStartSeconds,
        float $nominalStartSeconds,
        ?float $nominalEndSeconds,
        ?int $queuedAtMs = null,
        ?float $nextAudioStartSeconds = null,
        ?float $audioEndSeconds = null,
    ): void {
        $job = $this->loadRunningJob($subtitleJobId, $runId);

        if ($job === null) {
            return;
        }

        if ($this->artifacts->hasArtifact($job, SubtitleJobArtifactStore::TRANSCRIPT_CHUNK, $chunkIndex)) {
            $this->publishTranscribedPrefix($subtitleJobId, $runId);

            return;
        }

        $job = DB::transaction(function () use ($subtitleJobId, $runId, $chunkIndex): ?SubtitleJob {
            $job = $this->lockRunningJob($subtitleJobId, $runId);
            if ($job === null || $this->artifacts->hasArtifact($job, SubtitleJobArtifactStore::TRANSCRIPT_CHUNK, $chunkIndex)) {
                return null;
            }

            // Each bounded retry gets its own watchdog window; completed
            // chunk redelivery must not extend an abandoned run's lifetime.
            $job->touch();

            return $job;
        }, attempts: 5);

        if ($job === null) {
            return;
        }

        $this->telemetry->recordQueueWait($job, 'transcribing', null, $queuedAtMs);

        $provider = $this->transcriptionProviderForJob($job);
        $directSlices = CohereLanguageSupport::isCohereProvider($job->transcription_provider ?: 'elevenlabs')
            && $provider->supportsDirectAudioSlices();

        if ($chunkAudio !== null && $audioEndSeconds !== null && ! $directSlices) {
            $preparationStartedAtMs = $this->telemetry->currentTimeMs();
            $chunkAudio = $this->chunker->extractChunk($chunkAudio, $chunkIndex, $audioStartSeconds, $audioEndSeconds);
            $job = $this->loadRunningJob($subtitleJobId, $runId);
            if ($job === null) {
                return;
            }
            $this->telemetry->recordAudioChunkPrepared($job, $chunkIndex, $preparationStartedAtMs, $chunkAudio->sizeBytes);
        }

        $requestStartedAtMs = $this->telemetry->currentTimeMs();
        if ($chunkAudio === null) {
            if ($job->transcription_ingestion_mode !== 'youtube_url' || $chunkIndex !== 0 || $chunkCount !== 1
                || $audioStartSeconds !== 0.0 || $nominalStartSeconds !== 0.0 || $nominalEndSeconds !== null) {
                throw SubtitleProcessingException::transcriptionFailed(context: ['reason' => 'invalid_url_transcription_chunk']);
            }
            $payload = $this->transcriptionService->transcribeYouTube($job->youtube_video_id, $job->source_language, job: $job);
        } else {
            $payload = $provider->transcribeChunk(
                $chunkAudio,
                $job->source_language,
                job: $job,
                startSeconds: $audioStartSeconds,
                endSeconds: $audioEndSeconds,
            );
        }

        $this->telemetry->recordTranscriptionChunkCompleted($job, $chunkIndex, $requestStartedAtMs, $chunkAudio?->sizeBytes);
        $job = $this->loadRunningJob($subtitleJobId, $runId);

        if ($job === null) {
            return;
        }

        $this->artifacts->putTranscriptChunk(
            job: $job,
            chunkIndex: $chunkIndex,
            chunkCount: $chunkCount,
            payload: $payload,
            audioStartSeconds: $audioStartSeconds,
            nominalStartSeconds: $nominalStartSeconds,
            nominalEndSeconds: $nominalEndSeconds,
            nextAudioStartSeconds: $nextAudioStartSeconds,
        );
        $this->publishTranscribedPrefix($subtitleJobId, $runId);
        if ($chunkIndex > 0) {
            $this->publishPlayheadPartialCues($subtitleJobId, $runId);
        }
    }

    /**
     * Generation stage 3 (GPU-batched direct-slice path): transcribe a group of
     * Cohere slices in one /v1/transcribe-batch call, store each chunk artifact,
     * and publish any newly completed prefix to parallel analysis workers.
     *
     * @param  list<array{chunkIndex: int, audioStartSeconds: float, nominalStartSeconds: float, nominalEndSeconds: ?float, nextAudioStartSeconds: ?float, audioEndSeconds: float}>  $slices
     */
    public function transcribeAudioChunkBatch(
        int $subtitleJobId,
        string $runId,
        int $chunkCount,
        TemporaryAudioFile $chunkAudio,
        array $slices,
        ?int $queuedAtMs = null,
    ): void {
        $job = $this->loadRunningJob($subtitleJobId, $runId);
        if ($job === null || $slices === []) {
            return;
        }

        $pendingSlices = array_values(array_filter(
            $slices,
            fn (array $slice): bool => ! $this->artifacts->hasArtifact($job, SubtitleJobArtifactStore::TRANSCRIPT_CHUNK, (int) $slice['chunkIndex']),
        ));

        if ($pendingSlices === []) {
            $this->publishTranscribedPrefix($subtitleJobId, $runId);

            return;
        }

        $locked = DB::transaction(function () use ($subtitleJobId, $runId, $pendingSlices): ?array {
            $current = $this->lockRunningJob($subtitleJobId, $runId);
            if ($current === null) {
                return null;
            }
            $stillPending = array_values(array_filter(
                $pendingSlices,
                fn (array $slice): bool => ! $this->artifacts->hasArtifact($current, SubtitleJobArtifactStore::TRANSCRIPT_CHUNK, (int) $slice['chunkIndex']),
            ));
            if ($stillPending === []) {
                return null;
            }

            $current->touch();

            return [$current, $stillPending];
        }, attempts: 5);

        if ($locked === null) {
            return;
        }

        [$job, $pendingSlices] = $locked;
        $this->telemetry->recordQueueWait($job, 'transcribing', null, $queuedAtMs);

        $provider = $this->transcriptionProviderForJob($job);
        $directSlices = CohereLanguageSupport::isCohereProvider($job->transcription_provider ?: 'elevenlabs')
            && $provider->supportsDirectAudioSlices();
        $chunkBytesByIndex = [];

        if ($provider instanceof CohereLocalTranscriptionService && $directSlices) {
            $requestStartedAtMs = $this->telemetry->currentTimeMs();
            $batchRequest = array_map(
                static fn (array $slice): array => [
                    'chunk_index' => (int) $slice['chunkIndex'],
                    'start_seconds' => (float) $slice['audioStartSeconds'],
                    'end_seconds' => (float) $slice['audioEndSeconds'],
                ],
                $pendingSlices,
            );
            $payloadsByIndex = $provider->transcribeBatch(
                audio: $chunkAudio,
                sourceLanguage: $job->source_language,
                slices: $batchRequest,
                job: $job,
            );
        } else {
            $extractedByIndex = [];
            $cleanupFiles = [];

            try {
                if (! $directSlices) {
                    $preparationStartedAtMs = $this->telemetry->currentTimeMs();
                    if (method_exists($this->chunker, 'extractChunksBatch')) {
                        $extractionSlices = array_map(
                            static fn (array $slice): array => [
                                'chunkIndex' => (int) $slice['chunkIndex'],
                                'startSeconds' => (float) $slice['audioStartSeconds'],
                                'endSeconds' => (float) $slice['audioEndSeconds'],
                            ],
                            $pendingSlices,
                        );
                        $extractedByIndex = $this->chunker->extractChunksBatch($chunkAudio, $extractionSlices);
                    } else {
                        foreach ($pendingSlices as $slice) {
                            $idx = (int) $slice['chunkIndex'];
                            $extractedByIndex[$idx] = $this->chunker->extractChunk(
                                $chunkAudio,
                                $idx,
                                (float) $slice['audioStartSeconds'],
                                (float) $slice['audioEndSeconds'],
                            );
                        }
                    }

                    $cleanupFiles = array_values($extractedByIndex);
                    $job = $this->loadRunningJob($subtitleJobId, $runId);
                    if ($job === null) {
                        return;
                    }

                    foreach ($pendingSlices as $slice) {
                        $idx = (int) $slice['chunkIndex'];
                        $sliceAudio = $extractedByIndex[$idx] ?? $chunkAudio;
                        $chunkBytesByIndex[$idx] = $sliceAudio->sizeBytes;
                        $this->telemetry->recordAudioChunkPrepared($job, $idx, $preparationStartedAtMs, $sliceAudio->sizeBytes);
                    }
                }

                $requestStartedAtMs = $this->telemetry->currentTimeMs();

                if (method_exists($provider, 'transcribeChunksPool')) {
                    $poolSlices = array_map(
                        static function (array $slice) use ($extractedByIndex, $chunkAudio, $directSlices): array {
                            $idx = (int) $slice['chunkIndex'];

                            return [
                                'chunkIndex' => $idx,
                                'audio' => $extractedByIndex[$idx] ?? $chunkAudio,
                                'startSeconds' => $directSlices ? (float) $slice['audioStartSeconds'] : 0.0,
                                'endSeconds' => $directSlices ? (float) $slice['audioEndSeconds'] : null,
                            ];
                        },
                        $pendingSlices,
                    );
                    $payloadsByIndex = $provider->transcribeChunksPool($poolSlices, $job->source_language, $job);
                } elseif ($provider instanceof CohereLocalTranscriptionService) {
                    $batchRequest = array_map(
                        static fn (array $slice): array => [
                            'chunk_index' => (int) $slice['chunkIndex'],
                            'start_seconds' => (float) $slice['audioStartSeconds'],
                            'end_seconds' => (float) $slice['audioEndSeconds'],
                        ],
                        $pendingSlices,
                    );
                    $payloadsByIndex = $provider->transcribeBatch(
                        audio: $chunkAudio,
                        sourceLanguage: $job->source_language,
                        slices: $batchRequest,
                        job: $job,
                    );
                } else {
                    $payloadsByIndex = [];
                    foreach ($pendingSlices as $slice) {
                        $idx = (int) $slice['chunkIndex'];
                        $payloadsByIndex[$idx] = $provider->transcribeChunk(
                            $extractedByIndex[$idx] ?? $chunkAudio,
                            $job->source_language,
                            job: $job,
                            startSeconds: $directSlices ? (float) $slice['audioStartSeconds'] : 0.0,
                            endSeconds: $directSlices ? (float) $slice['audioEndSeconds'] : null,
                        );
                    }
                }
            } finally {
                foreach ($cleanupFiles as $tempFile) {
                    if ($tempFile instanceof TemporaryAudioFile && $tempFile->path !== $chunkAudio->path) {
                        @unlink($tempFile->path);
                    }
                }
            }
        }

        foreach ($pendingSlices as $slice) {
            $idx = (int) $slice['chunkIndex'];
            $this->telemetry->recordTranscriptionChunkCompleted(
                $job,
                $idx,
                $requestStartedAtMs,
                $chunkBytesByIndex[$idx] ?? $chunkAudio->sizeBytes,
            );
        }

        $job = $this->loadRunningJob($subtitleJobId, $runId);
        if ($job === null) {
            return;
        }

        foreach ($pendingSlices as $slice) {
            $chunkIndex = (int) $slice['chunkIndex'];
            $this->artifacts->putTranscriptChunk(
                job: $job,
                chunkIndex: $chunkIndex,
                chunkCount: $chunkCount,
                payload: $payloadsByIndex[$chunkIndex],
                audioStartSeconds: (float) $slice['audioStartSeconds'],
                nominalStartSeconds: (float) $slice['nominalStartSeconds'],
                nominalEndSeconds: $slice['nominalEndSeconds'],
                nextAudioStartSeconds: $slice['nextAudioStartSeconds'],
            );
        }

        $this->publishTranscribedPrefix($subtitleJobId, $runId);
        $this->publishPlayheadPartialCues($subtitleJobId, $runId);
    }

    private function publishTranscribedPrefix(int $subtitleJobId, string $runId): void
    {
        $candidate = $this->loadRunningJob($subtitleJobId, $runId);
        if ($candidate !== null && ($captions = $this->artifacts->creatorCaptions($candidate))
            && (! empty($captions['text']) || ! empty($captions['deferred']))) {
            return;
        }

        $shouldAnalyzeBatchZeroInline = false;

        DB::transaction(function () use ($subtitleJobId, $runId, &$shouldAnalyzeBatchZeroInline): void {
            $job = $this->lockRunningJob($subtitleJobId, $runId);
            if ($job === null || $job->stage !== 'transcribing') {
                return;
            }
            $transcript = $this->transcriptionService->stableTranscriptPrefix(
                $this->artifacts->transcriptChunks($job, contiguousPrefix: true),
                $job->source_language,
                (int) $job->video_duration_seconds,
            );
            if ($transcript === null || $transcript->segments === []) {
                return;
            }
            // This label describes the available audio prefix. AI requests keep
            // the requested language so an intro cannot lock later cues.
            $this->recordDetectedSourceLanguage($job, $job->source_language, $transcript->language);
            $indexes = $this->artifacts->appendDraftCues($job, $this->tracks->draftCues($transcript));
            if ($indexes === []) {
                return;
            }
            if ($indexes[0] === 0) {
                $this->telemetry->recordFirstCueAvailable($job);
                if ($job->usesTwoSpeedPipeline()) {
                    $shouldAnalyzeBatchZeroInline = true;
                }
            }
            $this->dispatchAnalysisIndexes($job, $indexes);
            DB::afterCommit(fn () => app(SubtitleJobEventBus::class)->publish($job->public_id));
        }, attempts: 5);

        if ($shouldAnalyzeBatchZeroInline) {
            try {
                app(SubtitleCueBatchProcessor::class)->analyzeCueBatch($subtitleJobId, 0, $runId, bestEffort: true);
            } catch (Throwable) {
                // Queued AnalyzeSubtitleCueBatch(0) remains the durable retry fallback.
            }
        }
    }

    /**
     * Publish transient out-of-order playhead cues when a mid-video playhead slice
     * completes ahead of the contiguous prefix starting at chunk 0.
     */
    private function publishPlayheadPartialCues(int $subtitleJobId, string $runId): void
    {
        $job = $this->loadRunningJob($subtitleJobId, $runId);
        if ($job === null || $job->stage !== 'transcribing' || $job->use_creator_captions || ($job->playhead_seconds ?? 0) <= 0) {
            return;
        }

        if (($captions = $this->artifacts->creatorCaptions($job))
            && (! empty($captions['text']) || ! empty($captions['deferred']))) {
            return;
        }

        $allChunks = $this->artifacts->availableTranscriptChunksByIndex($job);
        if ($allChunks === []) {
            return;
        }

        $contiguousPrefixEndIndex = -1;
        while (isset($allChunks[$contiguousPrefixEndIndex + 1])) {
            $contiguousPrefixEndIndex++;
        }

        $nonPrefixChunks = array_values(array_filter(
            $allChunks,
            static fn (array $chunk): bool => $chunk['chunkIndex'] > $contiguousPrefixEndIndex,
        ));
        if ($nonPrefixChunks === []) {
            return;
        }

        $nonPrefixChunks = array_values($this->chunker->orderChunksForPlayhead($nonPrefixChunks, $job->playhead_seconds));
        $hadPlayheadArtifact = $this->artifacts->hasArtifact($job, SubtitleJobArtifactStore::PLAYHEAD_PARTIAL_CUES);
        $existingByCueId = [];
        if ($hadPlayheadArtifact) {
            foreach ($this->artifacts->playheadPartialCues($job) as $existingCue) {
                if (is_string($existingCue['cueId'] ?? null)) {
                    $existingByCueId[$existingCue['cueId']] = $existingCue;
                }
            }
        }

        $normalizer = app(ScribeTranscriptNormalizer::class);
        $translatedLeadSlice = false;
        $playheadCues = [];

        foreach ($nonPrefixChunks as $chunk) {
            $chunkIndex = $chunk['chunkIndex'];
            $audioStart = $chunk['audioStartSeconds'];
            $nominalStart = $chunk['nominalStartSeconds'];
            $nominalEnd = $chunk['nominalEndSeconds'];
            $rawWords = $chunk['payload']['words'] ?? null;

            if (! is_array($rawWords) || $rawWords === []) {
                continue;
            }

            $boundedWords = [];
            foreach ($rawWords as $token) {
                if (! is_array($token) || ($token['type'] ?? null) !== 'word') {
                    continue;
                }
                if (! is_numeric($token['start'] ?? null) || ! is_numeric($token['end'] ?? null)) {
                    continue;
                }

                $absStart = (float) $token['start'] + $audioStart;
                $absEnd = (float) $token['end'] + $audioStart;
                if ($absEnd <= $absStart || $absStart < $nominalStart) {
                    continue;
                }
                if ($nominalEnd !== null && $absEnd > $nominalEnd) {
                    continue;
                }

                $boundedWords[] = [
                    ...$token,
                    'start' => $absStart,
                    'end' => $absEnd,
                ];
            }

            if ($boundedWords === []) {
                continue;
            }

            $detectedChunkLanguage = LanguageCatalog::normalizeCode($chunk['payload']['language_code'] ?? null)
                ?? $job->detected_source_language;
            if ($job->source_language === 'auto' && $detectedChunkLanguage === null) {
                continue;
            }

            try {
                $chunkTranscript = $normalizer->normalize(
                    payload: [
                        'words' => $boundedWords,
                        ...($detectedChunkLanguage !== null ? ['language_code' => $detectedChunkLanguage] : []),
                    ],
                    requestedSourceLanguage: $job->source_language,
                    durationSeconds: is_int($job->video_duration_seconds) ? (float) $job->video_duration_seconds : null,
                );
                $sliceCues = $this->tracks->draftCues($chunkTranscript);
            } catch (Throwable) {
                continue;
            }

            if ($sliceCues === []) {
                continue;
            }

            foreach ($sliceCues as $pos => &$cue) {
                $cueId = sprintf('playhead-%d-%d', $chunkIndex, $pos);
                $cue['cueId'] = $cueId;
                $cue['index'] = $pos;

                $existing = $existingByCueId[$cueId] ?? null;
                if (is_array($existing) && ($existing['sourceText'] ?? null) === $cue['sourceText']) {
                    if (is_string($existing['translatedText'] ?? null) && $existing['translatedText'] !== '') {
                        $cue['translatedText'] = $existing['translatedText'];
                    }
                    if (is_string($existing['romanization'] ?? null) && $existing['romanization'] !== '') {
                        $cue['romanization'] = $existing['romanization'];
                    }
                    if (is_array($existing['tokens'] ?? null) && $existing['tokens'] !== []) {
                        $cue['tokens'] = $existing['tokens'];
                    }
                }
            }
            unset($cue);

            if (! $hadPlayheadArtifact && ! $translatedLeadSlice && $job->usesTwoSpeedPipeline()) {
                $translatedLeadSlice = true;
                $window = array_slice($sliceCues, 0, 5);
                try {
                    $previewJob = (clone $job)->forceFill([
                        'detected_source_language' => $job->detected_source_language ?: $detectedChunkLanguage,
                    ]);
                    $enriched = app(SubtitleRefinementPipeline::class)->buildFastCues($previewJob, $window);
                    $enrichedById = [];
                    foreach ($enriched->cues as $enrichedCue) {
                        if (is_string($enrichedCue['cueId'] ?? null)) {
                            $enrichedById[$enrichedCue['cueId']] = $enrichedCue;
                        }
                    }
                    foreach ($sliceCues as $pos => $cue) {
                        if (isset($enrichedById[$cue['cueId']])) {
                            $sliceCues[$pos] = $enrichedById[$cue['cueId']];
                        }
                    }
                } catch (Throwable) {
                    // Best-effort inline playhead translation; source cues still stream immediately.
                }
            }

            array_push($playheadCues, ...$sliceCues);
        }

        if ($playheadCues === []) {
            return;
        }

        usort($playheadCues, static fn (array $a, array $b): int => ((int) $a['startMs']) <=> ((int) $b['startMs']));

        $current = $this->loadRunningJob($subtitleJobId, $runId);
        if ($current === null || $current->stage !== 'transcribing') {
            return;
        }

        $this->artifacts->putPlayheadPartialCues($current, $playheadCues);
        app(SubtitleJobEventBus::class)->publish($current->public_id);
    }

    /**
     * Generation stage 4 (transcription batch completion): merge the chunk
     * payloads into one normalized transcript, store the draft cues, and
     * dispatch the analysis batches. The audio workspace is finished after
     * this point and is removed on success and failure alike.
     */
    public function mergeTranscriptAndDispatchAnalysis(
        int $subtitleJobId,
        string $runId,
        int $transcribingStartedAtMs,
        ?int $queuedAtMs = null,
    ): void {
        $job = $this->loadRunningJob($subtitleJobId, $runId);

        if ($job === null) {
            SubtitleAudioWorkspace::delete($runId);

            return;
        }

        $this->telemetry->recordQueueWait($job, 'transcribing', null, $queuedAtMs, SubtitleQueue::FAMILY_BATCH);

        try {
            if ($job->stage === 'tokenizing') {
                // A crash right after the merge commit can lose its analysis
                // dispatch. Replaying pending batches is safe: analysis locks
                // and stored results drop duplicates.
                $this->dispatchAnalysisIndexes($job, $this->artifacts->pendingAnalysisIndexes($job));

                return;
            }

            if ($job->stage === 'acquiring-audio' && $this->artifacts->hasArtifact($job, SubtitleJobArtifactStore::TRANSCRIPT)) {
                DB::transaction(function () use ($subtitleJobId, $runId): void {
                    $current = $this->lockRunningJob($subtitleJobId, $runId);
                    if ($current?->stage === 'acquiring-audio') {
                        $this->dispatchAnalysisBatches($current);
                    }
                }, attempts: 5);

                return;
            }

            $durationSeconds = (int) $job->video_duration_seconds;
            $transcript = $this->transcriptionService->forProvider($job->transcription_provider ?: 'elevenlabs')->transcriptFromChunkPayloads(
                chunks: $this->artifacts->transcriptChunks($job),
                sourceLanguage: $job->source_language,
                durationSeconds: $durationSeconds,
                jobId: $job->public_id,
                runId: $job->run_id,
            );
            $draftCues = $this->captionCues($job, $transcript);

            $merged = DB::transaction(function () use ($subtitleJobId, $runId, $transcript, $draftCues, $durationSeconds, $transcribingStartedAtMs): bool {
                $job = $this->lockRunningJob($subtitleJobId, $runId);
                if ($job === null || $job->stage !== 'transcribing') {
                    return false;
                }
                $this->failWithoutSpeech($draftCues);
                $this->telemetry->recordStageCompleted($job, 'transcribing', $transcribingStartedAtMs);
                $this->logger->transcriptionCompleted($job, $transcript, $durationSeconds);
                $this->recordDetectedSourceLanguage($job, $job->source_language, $transcript->language);
                $this->artifacts->putTranscript($job, $transcript);
                $indexes = $this->artifacts->appendDraftCues($job, $draftCues);
                if (in_array(0, $indexes, true)) {
                    $this->telemetry->recordFirstCueAvailable($job);
                }
                $this->dispatchAnalysisBatches($job);
                DB::afterCommit(fn () => app(SubtitleJobEventBus::class)->publish($job->public_id));

                return true;
            }, attempts: 5);

            if ($merged) {
                $this->cacheTranscript($job, $transcript, $durationSeconds);
            }
        } catch (Throwable $exception) {
            $this->failureHandler->failJob($subtitleJobId, 'transcribing', $exception, $runId);

            throw $exception;
        } finally {
            SubtitleAudioWorkspace::delete($runId);
        }
    }

    /** Prefer manual text while retaining Scribe-derived timing slots. */
    private function captionCues(SubtitleJob $job, TimestampedTranscript $transcript): array
    {
        $cues = $this->tracks->draftCues($transcript);
        if (! $job->use_creator_captions) {
            return $cues;
        }
        $captions = $this->artifacts->creatorCaptions($job);
        if (! empty($captions['deferred'])) {
            $captions = app(YouTubeCreatorCaptions::class)->fetch($job, $transcript->language);
            $this->artifacts->putCreatorCaptions($job, $captions);
        }
        SubtitleJob::query()->whereKey($job->id)->where('run_id', $job->run_id)->where('status', 'running')->update(['transcript_source' => 'scribe']);
        if (empty($captions['text']) || ($captions['language'] ?? null) !== $transcript->language) {
            return $cues;
        }
        try {
            if ($this->loadRunningJob($job->id, $job->run_id) === null) {
                return $cues;
            }
            $aligned = app(LyricsCorrectionService::class)->alignCreatorCaptions($job, $cues, $captions['text'], $transcript->language);
            if ($aligned !== []) {
                SubtitleJob::query()->whereKey($job->id)->where('run_id', $job->run_id)->where('status', 'running')->update(['transcript_source' => 'creator_captions']);

                return $aligned;
            }
        } catch (Throwable) {
            Log::info('backend.creator_caption_alignment_failed', ['job_id' => $job->public_id]);
        }

        return $cues;
    }

    private function continueWithBrowserCaptions(SubtitleJob $job): void
    {
        $transcript = $this->artifacts->transcript($job);
        $draftCues = $this->tracks->draftCues($transcript);

        DB::transaction(function () use ($job, $transcript, $draftCues): void {
            $locked = $this->lockRunningJob($job->id, $job->run_id);

            if ($locked === null || $locked->stage !== 'acquiring-audio') {
                return;
            }

            $this->failWithoutSpeech($draftCues);
            $this->recordDetectedSourceLanguage($locked, $locked->source_language, $transcript->language);
            $this->artifacts->putCueCollection($locked, SubtitleJobArtifactStore::DRAFT_CUES, $draftCues);
            $this->telemetry->recordFirstCueAvailable($locked);
            MergeSubtitleTranscript::dispatch($locked->id, $locked->run_id, $this->telemetry->currentTimeMs())
                ->onQueue(SubtitleQueue::batchName())->afterCommit();
            DB::afterCommit(fn () => app(SubtitleJobEventBus::class)->publish($locked->public_id));
        }, attempts: 5);
    }

    private function continueWithCachedTranscript(SubtitleJob $job, CachedVideoTranscript $cached): void
    {
        $transcript = $this->transcriptCache->transcript($cached);
        $draftCues = $this->captionCues($job, $transcript);

        DB::transaction(function () use ($job, $cached, $transcript, $draftCues): void {
            $job = $this->lockRunningJob($job->id, $job->run_id);

            if ($job === null || $job->stage !== 'acquiring-audio') {
                return;
            }
            $this->failWithoutSpeech($draftCues);

            $this->telemetry->recordTranscriptCacheHit($job);
            $job->update(['video_duration_seconds' => $cached->audio_duration_seconds]);
            $this->recordDetectedSourceLanguage($job, $job->source_language, $transcript->language);
            $this->artifacts->putTranscript($job, $transcript);
            $this->artifacts->putCueCollection($job, SubtitleJobArtifactStore::DRAFT_CUES, $draftCues);
            $this->telemetry->recordFirstCueAvailable($job);
            MergeSubtitleTranscript::dispatch($job->id, $job->run_id, $this->telemetry->currentTimeMs())
                ->onQueue(SubtitleQueue::batchName())->afterCommit();
            DB::afterCommit(fn () => app(SubtitleJobEventBus::class)->publish($job->public_id));
        }, attempts: 5);
    }

    /**
     * Analysis batch completion: once every batch has landed, assemble the
     * analyzed cues and publish the track in one locked transaction. A crash
     * before commit leaves the run in `tokenizing` with its artifacts, so the
     * redelivered continuation publishes it again.
     */
    public function prepareCuesAfterCompletedAnalysisBatches(int $subtitleJobId, string $runId, ?int $queuedAtMs = null): void
    {
        if ($this->loadRunningJob($subtitleJobId, $runId)?->stage !== 'tokenizing') {
            return;
        }

        $stage = 'tokenizing';

        try {
            $published = DB::transaction(function () use ($subtitleJobId, $runId, $queuedAtMs, &$stage): ?array {
                // Retention changes and publication share settings -> job -> track order.
                app(InstanceSettings::class)->lockForUpdate();
                $job = $this->lockRunningJob($subtitleJobId, $runId);
                if ($job === null || $job->stage !== 'tokenizing' || ! $this->artifacts->analysisIsComplete($job)) {
                    return null;
                }
                $this->telemetry->recordQueueWait($job, 'assembling-analysis-results', null, $queuedAtMs, SubtitleQueue::FAMILY_BATCH);
                $this->telemetry->recordStageStarted($job, 'assembling-analysis-results', queueFamily: SubtitleQueue::FAMILY_BATCH);
                $startedAtMs = $this->telemetry->currentTimeMs();
                $analyzed = $this->artifacts->cueResultFromBatchArtifacts($job, SubtitleJobArtifactStore::ANALYZED_CUES);
                $this->logger->tokenizationCompleted($job, $analyzed);
                $this->telemetry->recordStageCompleted($job, 'assembling-analysis-results', $startedAtMs);

                $stage = 'finalizing';
                $this->telemetry->recordStageStarted($job, $stage, queueFamily: SubtitleQueue::FAMILY_BATCH);
                $startedAtMs = $this->telemetry->currentTimeMs();
                $audioDurationSeconds = (int) ($job->video_duration_seconds
                    ?? $this->artifacts->transcript($job)->durationSeconds ?? 0);
                $job->track()->delete();
                $twoSpeed = $job->usesTwoSpeedPipeline();
                $track = $this->tracks->generate(
                    job: $job,
                    enrichment: $analyzed,
                    qualityTier: $twoSpeed ? 'fast' : 'refined',
                    refinementStatus: 'none',
                );
                $job->update([
                    'status' => 'completed',
                    'stage' => 'finalizing',
                    'progress_percent' => 100,
                    'quality_tier' => $track->quality_tier,
                    'refinement_status' => 'none',
                    'refinement_run_id' => null,
                    'error_code' => null,
                    'error_message' => null,
                    'expires_at' => $track->expires_at,
                ]);
                if ($twoSpeed) {
                    app(SubtitleRefinementPipeline::class)->dispatchIfEligible($job, $track);
                }
                $this->artifacts->deleteForJob($job);

                return [$job, $track, $startedAtMs, $audioDurationSeconds];
            }, attempts: 5);
        } catch (Throwable $exception) {
            $this->failureHandler->failJob($subtitleJobId, $stage, $exception, $runId);

            throw $exception;
        }

        if ($published === null) {
            return;
        }

        [$job, $track, $startedAtMs, $audioDurationSeconds] = $published;
        $job->setRelation('track', $track);
        $this->logger->trackGenerated(job: $job, track: $track, audioDurationSeconds: $audioDurationSeconds);
        $this->telemetry->recordStageCompleted($job, 'finalizing', $startedAtMs);
        $this->logger->completedTrackTiming($job, (int) abs(now()->diffInMilliseconds($job->created_at)));
        $this->telemetry->recordJobCompleted($job);
        app(SubtitleJobEventBus::class)->publish($job->public_id);
        app(LocalModelLifecycleService::class)->handleJobFinished();
    }

    /**
     * @param  array<int, array{audioStart: float, nominalStart: float, nominalEnd: ?float, audioEnd: ?float}>  $chunks
     * @return list<TranscribeSubtitleAudioChunk>
     */
    private function buildChunkJobs(int $subtitleJobId, string $runId, TemporaryAudioFile $preparedAudio, array $chunks): array
    {
        $chunkCount = count($chunks);
        $chunkJobs = [];

        foreach ($chunks as $chunkIndex => $chunk) {
            $chunkJobs[] = new TranscribeSubtitleAudioChunk(
                subtitleJobId: $subtitleJobId,
                chunkIndex: $chunkIndex,
                chunkCount: $chunkCount,
                runId: $runId,
                chunkAudio: $preparedAudio,
                audioStartSeconds: $chunk['audioStart'],
                nominalStartSeconds: $chunk['nominalStart'],
                nominalEndSeconds: $chunkIndex === $chunkCount - 1 ? null : $chunk['nominalEnd'],
                nextAudioStartSeconds: $chunks[$chunkIndex + 1]['audioStart'] ?? null,
                audioEndSeconds: $chunk['audioEnd'],
            );
        }

        return $chunkJobs;
    }

    /**
     * @param  array<int, array<string, mixed>>  $chunkPlan
     * @param  list<TranscribeSubtitleAudioChunk>  $chunkJobs
     */
    private function persistTranscriptionPlanAndMarkTranscribing(
        SubtitleJob $currentJob,
        TemporaryAudioFile $preparedAudio,
        array $chunkPlan,
        array $chunkJobs,
    ): void {
        if ($chunkPlan !== []) {
            Log::info('backend.transcription_chunked', [
                'job_id' => $currentJob->public_id,
                'audio_duration_seconds' => $preparedAudio->durationSeconds,
                'chunk_count' => count($chunkJobs),
            ]);
        }

        // Keep chronological order so contiguous prefix streaming starts at chunk 0 without starvation.
        $orderedChunkJobs = array_values($chunkJobs);

        $this->markJobRunning($currentJob, 'transcribing', 50);
        $this->logger->transcriptionStarted($currentJob);
        $this->telemetry->recordStageStarted($currentJob, 'transcribing');
        $transcribingStartedAtMs = $this->telemetry->currentTimeMs();
        $this->artifacts->putTranscriptionPlan($currentJob, [
            'audio' => get_object_vars($preparedAudio),
            'chunks' => array_map(fn (TranscribeSubtitleAudioChunk $chunk): array => [
                'chunkIndex' => $chunk->chunkIndex,
                'audioStartSeconds' => $chunk->audioStartSeconds,
                'nominalStartSeconds' => $chunk->nominalStartSeconds,
                'nominalEndSeconds' => $chunk->nominalEndSeconds,
                'nextAudioStartSeconds' => $chunk->nextAudioStartSeconds,
                'audioEndSeconds' => $chunk->audioEndSeconds,
            ], $orderedChunkJobs),
            'startedAtMs' => $transcribingStartedAtMs,
            'dispatched' => false,
        ]);
    }

    private function dispatchAnalysisBatches(SubtitleJob $job): void
    {
        $this->markJobRunning($job, 'tokenizing', 65);
        $cueCount = $this->artifacts->cueCount($job, SubtitleJobArtifactStore::DRAFT_CUES);
        $translationRequested = $this->translationRequested($job);
        $romanize = $this->shouldRomanize($job);

        $this->logger->tokenizationStarted($job, $cueCount);

        if ($translationRequested) {
            $this->logger->translationStarted($job, $cueCount);
        }

        if ($romanize) {
            $this->logger->romanizationStarted($job, $cueCount);
        }

        // Reconcile early dispatches as well as new cues. A worker can die
        // after committing a prefix but before publishing its queue batch.
        // Existing analysis locks and result checks make redelivery safe.
        $indexes = $this->artifacts->pendingAnalysisIndexes($job);
        $this->dispatchAnalysisIndexes($job, $indexes);
    }

    private function dispatchAnalysisIndexes(SubtitleJob $job, array $indexes): void
    {
        if ($indexes === []) {
            PrepareSubtitleCuesAfterAnalysisBatches::dispatch($job->id, $job->run_id)
                ->onQueue(SubtitleQueue::batchName())->afterCommit();

            return;
        }
        $jobs = array_map(fn (int $index): AnalyzeSubtitleCueBatch => new AnalyzeSubtitleCueBatch($job->id, $index, $job->run_id), $indexes);
        DB::afterCommit(fn () => $this->batchDispatcher->dispatchAnalysis($job, $jobs));
    }

    /**
     * Sound symbols such as "♪" produce no draft cues, so a whole transcript
     * without cues has no speech to subtitle.
     *
     * @param  array<int, array<string, mixed>>  $draftCues
     */
    private function failWithoutSpeech(array $draftCues): void
    {
        if ($draftCues === []) {
            throw SubtitleProcessingException::transcriptionFailed('No speech was found in this video.', [
                'reason' => 'no_speech',
            ]);
        }
    }

    /**
     * Runs after the merge commit. The cache only saves a future transcription,
     * so a failed write must not fail a run that already paid for Scribe.
     */
    private function cacheTranscript(SubtitleJob $job, TimestampedTranscript $transcript, int $durationSeconds): void
    {
        try {
            $this->transcriptCache->store(
                youtubeVideoId: $job->youtube_video_id,
                requestedSourceLanguage: $job->source_language,
                transcript: $transcript,
                audioDurationSeconds: $durationSeconds,
                ingestionMode: $job->transcription_ingestion_mode,
                transcriptionProvider: $job->transcription_provider ?: 'elevenlabs',
                transcriptionModel: $job->transcription_model,
            );
        } catch (Throwable $exception) {
            Log::warning('backend.transcript_cache_write_failed', [
                'job_id' => $job->public_id,
                'run_id' => $job->run_id,
                'exception' => $exception::class,
            ]);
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

    private function lockRunningJob(int $subtitleJobId, string $runId): ?SubtitleJob
    {
        $job = SubtitleJobLock::current($subtitleJobId, $runId);

        if (
            ! $job instanceof SubtitleJob
            || $job->run_id !== $runId
            || $job->status !== 'running'
            || $job->hasReadyTrack()
        ) {
            return null;
        }

        return $job;
    }

    /**
     * Claims the run for audio acquisition and refreshes its watchdog clock.
     * A redelivery after a worker crash re-claims `acquiring-audio` for the
     * same run: the per-run workspace makes downloading again safe, and the
     * job's run lock keeps two deliveries from overlapping.
     */
    private function claimAcquisition(int $subtitleJobId, string $runId): ?SubtitleJob
    {
        $updated = SubtitleJob::query()
            ->whereKey($subtitleJobId)
            ->where('status', 'running')
            ->whereIn('stage', ['preparing', 'acquiring-audio'])
            ->where('run_id', $runId)
            ->update([
                'stage' => 'acquiring-audio',
                'progress_percent' => 20,
                'error_code' => null,
                'error_message' => null,
            ]);

        if ($updated !== 1) {
            $job = SubtitleJob::query()->find($subtitleJobId);

            if ($job !== null && $job->run_id !== $runId) {
                $this->telemetry->recordStaleRunSkipped($job, $runId, 'acquiring-audio');
            }

            return null;
        }

        return $this->loadRunningJob($subtitleJobId, $runId);
    }

    private function translationRequested(SubtitleJob $job): bool
    {
        return $job->include_translation && ! $this->isSameLanguageGeneration($job);
    }

    private function shouldRomanize(SubtitleJob $job): bool
    {
        if (! $job->include_romanization) {
            return false;
        }

        $draftCues = $this->artifacts->cueCollection($job, SubtitleJobArtifactStore::DRAFT_CUES)->cues;

        return SubtitleText::hasNonLatinCues($draftCues);
    }

    private function recordDetectedSourceLanguage(
        SubtitleJob $job,
        string $requestedSourceLanguage,
        string $transcriptLanguage,
    ): void {
        if ($requestedSourceLanguage !== 'auto') {
            return;
        }

        $detectedSourceLanguage = LanguageCatalog::normalizeCode($transcriptLanguage);

        if ($detectedSourceLanguage === null) {
            throw SubtitleProcessingException::transcriptionFailed(
                'Transcription provider did not return a supported detected language.',
                [
                    'reason' => 'unsupported_detected_source_language',
                    'detected_source_language' => $transcriptLanguage,
                ],
            );
        }

        $job->update(['detected_source_language' => $detectedSourceLanguage]);
    }

    private function isSameLanguageGeneration(SubtitleJob $job): bool
    {
        return $job->source_language === $job->target_language;
    }

    private function markJobRunning(SubtitleJob $job, string $stage, int $progressPercent): void
    {
        $job->update([
            'status' => 'running',
            'stage' => $stage,
            'progress_percent' => $progressPercent,
            'error_code' => null,
            'error_message' => null,
        ]);
    }

    private function transcriptionProviderForJob(SubtitleJob $job): TranscriptionProvider
    {
        return app(TranscriptionProviderResolver::class)->forProvider($job->transcription_provider ?: 'elevenlabs');
    }
}
