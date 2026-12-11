<?php

namespace App\Services\Subtitles;

use App\Ai\SubtitleModel;
use App\Exceptions\SubtitleProcessingException;
use App\Jobs\AcquireSubtitleAudio;
use App\Models\SubtitleJob;
use App\Services\Audio\SubtitleAudioWorkspace;
use App\Services\Audio\YouTubeCreatorCaptions;
use App\Services\InstanceSettings;
use App\Services\Languages\LanguageCatalog;
use App\Services\LocalModelLifecycleService;
use App\Services\Transcription\TimestampedTranscript;
use App\Services\Transcription\TranscriptionProviderResolver;
use App\Support\PostgresErrors;
use App\Support\SubtitleProcessingVersion;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Throwable;

class SubtitleJobService
{
    private const VERSION_PREFIX = SubtitleProcessingVersion::JOB;

    private const PROCESSING_FEATURE_SETS = [
        [false, false],
        [true, false],
        [false, true],
        [true, true],
    ];

    private const DISPATCH_STATE_REUSED = 'reused';

    private const DISPATCH_STATE_CREATED = 'created';

    private const DISPATCH_STATE_RESET = 'reset';

    public function __construct(
        private readonly SubtitleWorkflowLogger $logger,
        private readonly SubtitleRuntimeTracer $tracer,
        private readonly SubtitleJobFailureHandler $failureHandler,
        private readonly SubtitleJobArtifactStore $artifacts,
    ) {}

    /**
     * @return array<int, string>
     */
    public static function currentProcessingVersions(): array
    {
        $versions = [];

        foreach (self::PROCESSING_FEATURE_SETS as [$includeRomanization, $includeTranslation]) {
            $versions[] = self::processingVersionFor($includeRomanization, $includeTranslation, true);
            $versions[] = self::processingVersionFor($includeRomanization, $includeTranslation, false);
        }

        return $versions;
    }

    public static function processingVersionFor(
        bool $includeRomanization,
        bool $includeTranslation,
        ?bool $creatorCaptions = null,
    ): string {
        return self::VERSION_PREFIX
            .'on-demand'
            .(($creatorCaptions ?? config('subtitles.creator_captions', false)) ? '-captions' : '-scribe')
            .($includeRomanization ? '-romanized' : '')
            .($includeTranslation ? '-translated' : '');
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public function generate(
        array $payload,
        string $installId,
    ): SubtitleJob {
        $mode = (string) config('subtitles.transcription.ingestion_mode', 'upload');
        if (! in_array($mode, ['upload', 'youtube_url'], true)) {
            throw new InvalidArgumentException('Unsupported transcription ingestion mode.');
        }
        $payload['youtubeUrl'] = 'https://www.youtube.com/watch?v='.$payload['youtubeVideoId'];
        $selection = SubtitleModel::configured($payload['aiProvider'] ?? null, $payload['aiModel'] ?? null, $payload['aiFastMode'] ?? false);
        $payload['aiProvider'] = $selection->provider;
        $payload['aiModel'] = $selection->model;
        $payload['aiFastMode'] = $selection->fastMode;
        $rawInitialProvider = $payload['initialAiProvider'] ?? null;
        if (is_string($rawInitialProvider) && $rawInitialProvider !== '') {
            $initialSelection = SubtitleModel::configured($rawInitialProvider, $payload['initialAiModel'] ?? null, $payload['initialAiFastMode'] ?? false);
            $payload['initialAiProvider'] = $initialSelection->provider;
            $payload['initialAiModel'] = $initialSelection->model;
            $payload['initialAiFastMode'] = $initialSelection->fastMode;
        } else {
            $payload['initialAiProvider'] = null;
            $payload['initialAiModel'] = null;
            $payload['initialAiFastMode'] = false;
        }
        $payload['refinementEnabled'] = array_key_exists('refinementEnabled', $payload)
            ? (bool) $payload['refinementEnabled']
            : null;
        $effectiveRefinementEnabled = $payload['refinementEnabled'] ?? (bool) config('subtitles.two_speed.refinement_enabled', true);
        $transcription = app(TranscriptionProviderResolver::class)->resolveForJob(
            $payload['transcriptionProvider'] ?? null,
            $payload['sourceLanguage'],
            $payload['transcriptionModel'] ?? null,
        );
        $payload['transcriptionProvider'] = $transcription['provider'];
        $payload['transcriptionModel'] = $transcription['model'];
        if ($payload['transcriptionProvider'] !== 'elevenlabs') {
            $mode = 'upload';
        }
        $payload['transcriptionIngestionMode'] = $mode;
        $payload['transcriptionOptionsHash'] = SubtitleProcessingVersion::transcriptionOptionsHash($mode);
        $includeRomanization = $payload['includeRomanization'];
        $includeTranslation = $payload['includeTranslation'];
        $processingVersion = $this->processingVersion($includeRomanization, $includeTranslation);
        $customAiUrl = $payload['aiProvider'] === 'openai_compatible'
            ? (string) config('ai.providers.openai_compatible.url', '')
            : null;
        $customInitialAiUrl = $payload['initialAiProvider'] === 'openai_compatible'
            ? (string) config('ai.providers.openai_compatible.url', '')
            : null;
        $customTxUrl = $payload['transcriptionProvider'] === 'whisper_compatible'
            ? (string) config('ai.providers.whisper_compatible.url', '')
            : null;
        $payload['reuseKey'] = hash('sha256', json_encode([
            $payload['youtubeVideoId'], $payload['sourceLanguage'], $payload['targetLanguage'],
            $processingVersion, $payload['transcriptionOptionsHash'],
            ...($payload['transcriptionProvider'] !== 'elevenlabs' ? [$payload['transcriptionProvider'], $payload['transcriptionModel']] : []),
            ...($customTxUrl !== null ? [$customTxUrl] : []),
            $payload['aiProvider'], $payload['aiModel'],
            ...($customAiUrl !== null ? [$customAiUrl] : []),
            ...(in_array($selection->provider, ['codex', 'anthropic'], true) ? [$selection->fastMode] : []),
            ...($payload['initialAiProvider'] !== null ? [
                $payload['initialAiProvider'],
                $payload['initialAiModel'],
                ...(in_array($payload['initialAiProvider'], ['codex', 'anthropic'], true) ? [$payload['initialAiFastMode']] : []),
                ...($customInitialAiUrl !== null ? [$customInitialAiUrl] : []),
            ] : []),
            ...($payload['refinementEnabled'] === false ? ['no_refinement'] : []),
        ], JSON_THROW_ON_ERROR));
        $dispatchState = self::DISPATCH_STATE_REUSED;

        try {
            $job = DB::transaction(function () use (
                $payload,
                $installId,
                $processingVersion,
                $includeRomanization,
                $includeTranslation,
                $effectiveRefinementEnabled,
                &$dispatchState,
            ): SubtitleJob {
                $job = $this->compatibleJobQuery($payload, $processingVersion)
                    ->with('track')
                    ->lockForUpdate()
                    ->first();

                if ($job) {
                    if ($job->reuse_key === null) {
                        SubtitleJob::withoutTimestamps(fn () => $job->updateQuietly(['reuse_key' => $payload['reuseKey']]));
                    }
                    if ($job->hasReadyTrack() && ! ($payload['forceRegenerate'] ?? false)) {
                        $dispatchState = self::DISPATCH_STATE_REUSED;

                        return $job;
                    }

                    if (in_array($job->status, ['running', 'queued'], true) && ! $this->isStalePreparingJob($job)) {
                        $dispatchState = self::DISPATCH_STATE_REUSED;

                        return $job;
                    }

                    if ($job->track?->lyricsCorrection()->whereIn('status', ['queued', 'running'])->exists()) {
                        throw SubtitleProcessingException::lyricsCorrectionInProgress();
                    }

                    app(InstanceSettings::class)->requireGenerationKeys(
                        $payload['aiProvider'],
                        $payload['transcriptionProvider'],
                        $payload['sourceLanguage'],
                        $payload['initialAiProvider'],
                        $effectiveRefinementEnabled,
                    );
                    $this->logger->incompleteJobReused($job);
                    $this->resetJob(
                        job: $job,
                        payload: $payload,
                        installId: $installId,
                        includeRomanization: $includeRomanization,
                        includeTranslation: $includeTranslation,
                    );
                    $dispatchState = self::DISPATCH_STATE_RESET;

                    return $job->refresh();
                }

                app(InstanceSettings::class)->requireGenerationKeys(
                    $payload['aiProvider'],
                    $payload['transcriptionProvider'],
                    $payload['sourceLanguage'],
                    $payload['initialAiProvider'],
                    $effectiveRefinementEnabled,
                );
                $job = $this->createJob(
                    payload: $payload,
                    installId: $installId,
                    processingVersion: $processingVersion,
                    includeRomanization: $includeRomanization,
                    includeTranslation: $includeTranslation,
                );
                $this->logger->jobCreated($job);
                $dispatchState = self::DISPATCH_STATE_CREATED;

                return $job;
            });
        } catch (QueryException $exception) {
            if (! PostgresErrors::isUniqueViolation($exception)) {
                throw $exception;
            }

            $job = DB::transaction(function () use ($payload, $processingVersion): ?SubtitleJob {
                return $this->compatibleJobQuery($payload, $processingVersion)
                    ->with('track')
                    ->lockForUpdate()
                    ->first();
            }, attempts: 5);

            if ($job === null) {
                throw $exception;
            }

            $dispatchState = self::DISPATCH_STATE_REUSED;
        }

        $job = $job->refresh()->load('track');

        if ($job->hasReadyTrack()) {
            $this->logger->trackReused($job);

            return $job;
        }

        if ($job->status === 'running'
            && in_array($dispatchState, [self::DISPATCH_STATE_CREATED, self::DISPATCH_STATE_RESET], true)) {
            $lifecycle = app(LocalModelLifecycleService::class);
            if (method_exists($lifecycle, 'warmForJob')) {
                try {
                    $lifecycle->warmForJob($job);
                } catch (Throwable) {
                    // Best-effort model warmup must never block job creation.
                }
            }

            $this->attachBrowserCaptionsIfEligible($job, $payload);

            try {
                AcquireSubtitleAudio::dispatch($job->id, $job->run_id)
                    ->onConnection(SubtitleQueue::connection())
                    ->onQueue(SubtitleQueue::generationName());
            } catch (Throwable $exception) {
                if (SubtitleQueue::connection() === 'sync') {
                    throw $exception;
                }

                $this->failureHandler->failJob(
                    subtitleJobId: $job->id,
                    stage: 'preparing',
                    exception: SubtitleProcessingException::queuePublicationFailed(
                        ['reason' => 'queue_publication_failed'],
                        $exception,
                    ),
                    runId: (string) $job->run_id,
                    context: ['reason' => 'queue_publication_failed'],
                );
            }

            $job = $job->refresh()->load('track');
        }

        return $job;
    }

    public const TERMINAL_STATUSES = ['completed', 'failed', 'cancelled'];

    /** With $terminalOnly, queued and running jobs are refused so deletion never races a worker. */
    public function delete(SubtitleJob $job, bool $terminalOnly = false): bool
    {
        return DB::transaction(function () use ($job, $terminalOnly): bool {
            $current = SubtitleJobLock::current($job->id);

            if ($current === null || ($terminalOnly && ! in_array($current->status, self::TERMINAL_STATUSES, true))) {
                return false;
            }

            $runId = $current->run_id;
            app(SubtitleRefinementPipeline::class)->cancelActiveRefinement($current);
            $current->delete();
            DB::afterCommit(function () use ($runId, $current): void {
                SubtitleAudioWorkspace::delete($runId);
                app(SubtitleJobEventBus::class)->publish($current->public_id);
                app(LocalModelLifecycleService::class)->handleJobFinished();
            });

            return true;
        }, attempts: 5);
    }

    public function cancel(SubtitleJob $job): SubtitleJob
    {
        $cancelled = DB::transaction(function () use ($job): SubtitleJob {
            $current = SubtitleJobLock::current($job->id, $job->run_id);

            if ($current === null) {
                throw (new ModelNotFoundException)->setModel(SubtitleJob::class, [$job->id]);
            }

            if ($current->status === 'cancelled') {
                return $current->load('track');
            }

            if (! in_array($current->status, ['queued', 'running'], true)) {
                throw SubtitleProcessingException::generationNotCancellable([
                    'status' => $current->status,
                ]);
            }

            $runId = (string) $current->run_id;
            $this->artifacts->deleteForJob($current);
            app(SubtitleRefinementPipeline::class)->cancelActiveRefinement($current);
            $current->forceFill([
                'status' => 'cancelled',
                'error_code' => 'generation_cancelled',
                'error_message' => 'Generation was cancelled.',
                'expires_at' => now()->addDays(30),
            ])->save();
            $this->tracer->jobEvent($current, 'job.cancelled', [
                'stage' => $current->stage,
                'status' => 'cancelled',
                'reason' => 'generation_cancelled',
            ]);
            DB::afterCommit(function () use ($runId, $current): void {
                SubtitleAudioWorkspace::delete($runId);
                app(SubtitleJobEventBus::class)->publish($current->public_id);
                app(LocalModelLifecycleService::class)->handleJobFinished();
            });

            return $current->refresh()->load('track');
        }, attempts: 5);

        return $cancelled;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return Builder<SubtitleJob>
     */
    private function compatibleJobQuery(array $payload, string $processingVersion): Builder
    {
        return SubtitleJob::query()
            ->withExists(['track as has_reusable_track' => fn ($query) => $query
                ->where(fn ($query) => $query->whereNull('expires_at')->orWhere('expires_at', '>', now()))])
            ->where('youtube_video_id', $payload['youtubeVideoId'])
            ->where('source_language', $payload['sourceLanguage'])
            ->where('target_language', $payload['targetLanguage'])
            ->where('transcription_options_hash', $payload['transcriptionOptionsHash'])
            ->where('ai_provider', $payload['aiProvider'])
            ->where('ai_model', $payload['aiModel'])
            ->where('ai_fast_mode', $payload['aiFastMode'])
            ->where('transcription_provider', $payload['transcriptionProvider'])
            ->where('transcription_model', $payload['transcriptionModel'])
            ->where(fn ($query) => $query->where('reuse_key', $payload['reuseKey'])->orWhereNull('reuse_key'))
            ->where('processing_version', $processingVersion)
            ->orderByRaw('case when reuse_key is null then 1 else 0 end')
            ->orderByDesc('has_reusable_track')
            ->orderByDesc('id');
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function createJob(
        array $payload,
        string $installId,
        string $processingVersion,
        bool $includeRomanization,
        bool $includeTranslation,
    ): SubtitleJob {
        $createdAt = now();

        $job = SubtitleJob::create([
            'public_id' => (string) Str::uuid(),
            'reuse_key' => $payload['reuseKey'],
            'run_id' => (string) Str::uuid(),
            'youtube_video_id' => $payload['youtubeVideoId'],
            'youtube_url' => $payload['youtubeUrl'],
            'video_duration_seconds' => $payload['videoDurationSeconds'] ?? null,
            'playhead_seconds' => $payload['playheadSeconds'] ?? null,
            'source_language' => $payload['sourceLanguage'],
            'detected_source_language' => null,
            'use_creator_captions' => (bool) config('subtitles.creator_captions', false),
            'transcript_source' => 'scribe',
            'target_language' => $payload['targetLanguage'],
            'processing_version' => $processingVersion,
            'ai_provider' => $payload['aiProvider'],
            'ai_model' => $payload['aiModel'],
            'ai_fast_mode' => $payload['aiFastMode'],
            'initial_ai_provider' => $payload['initialAiProvider'],
            'initial_ai_model' => $payload['initialAiModel'],
            'initial_ai_fast_mode' => $payload['initialAiFastMode'],
            'refinement_enabled' => $payload['refinementEnabled'],
            'transcription_provider' => $payload['transcriptionProvider'],
            'transcription_model' => $payload['transcriptionModel'],
            'transcription_ingestion_mode' => $payload['transcriptionIngestionMode'],
            'transcription_options_hash' => $payload['transcriptionOptionsHash'],
            'include_romanization' => $includeRomanization,
            'include_translation' => $includeTranslation,
            'status' => 'running',
            'stage' => 'preparing',
            'progress_percent' => 5,
            'install_id' => $installId,
        ]);
        $job->forceFill(['created_at' => $createdAt])->saveQuietly();

        $this->tracer->jobEvent($job, 'job.created', [
            'stage' => 'preparing',
            'status' => $job->status,
            'youtube_video_id' => $job->youtube_video_id,
            'processing_version' => $job->processing_version,
            'queue' => SubtitleQueue::generationName(),
            'provider' => $job->ai_provider,
            'model' => $job->ai_model,
            ...(in_array($job->ai_provider, ['codex', 'anthropic'], true) ? ['fast_mode' => (bool) $job->ai_fast_mode] : []),
        ]);

        return $job;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function resetJob(
        SubtitleJob $job,
        array $payload,
        string $installId,
        bool $includeRomanization,
        bool $includeTranslation,
    ): void {
        $job->track()->delete();
        $job->artifacts()->delete();
        $job->unsetRelation('track');
        // Stage jobs of the superseded run no-op on the run-id guard, so the
        // old run's audio workspace is reclaimed here.
        $oldRunId = (string) $job->run_id;
        DB::afterCommit(fn () => SubtitleAudioWorkspace::delete($oldRunId));
        $createdAt = now();

        $job->forceFill([
            'youtube_url' => $payload['youtubeUrl'],
            'reuse_key' => $payload['reuseKey'],
            'run_id' => (string) Str::uuid(),
            'video_duration_seconds' => $payload['videoDurationSeconds'] ?? null,
            'playhead_seconds' => $payload['playheadSeconds'] ?? null,
            'ai_provider' => $payload['aiProvider'],
            'ai_model' => $payload['aiModel'],
            'ai_fast_mode' => $payload['aiFastMode'],
            'initial_ai_provider' => $payload['initialAiProvider'],
            'initial_ai_model' => $payload['initialAiModel'],
            'initial_ai_fast_mode' => $payload['initialAiFastMode'],
            'refinement_enabled' => $payload['refinementEnabled'],
            'transcription_provider' => $payload['transcriptionProvider'],
            'transcription_model' => $payload['transcriptionModel'],
            'detected_source_language' => null,
            'use_creator_captions' => (bool) config('subtitles.creator_captions', false),
            'transcript_source' => 'scribe',
            'include_romanization' => $includeRomanization,
            'include_translation' => $includeTranslation,
            'status' => 'running',
            'stage' => 'preparing',
            'progress_percent' => 5,
            'error_code' => null,
            'error_message' => null,
            'quality_tier' => 'refined',
            'refinement_status' => 'none',
            'refinement_run_id' => null,
            'install_id' => $installId,
            'expires_at' => null,
            'created_at' => $createdAt,
        ])->save();

        $this->tracer->jobEvent($job->refresh(), 'job.reset', [
            'stage' => 'preparing',
            'status' => $job->status,
            'youtube_video_id' => $job->youtube_video_id,
            'processing_version' => $job->processing_version,
            'queue' => SubtitleQueue::generationName(),
            'provider' => $job->ai_provider,
            'model' => $job->ai_model,
            ...(in_array($job->ai_provider, ['codex', 'anthropic'], true) ? ['fast_mode' => (bool) $job->ai_fast_mode] : []),
        ]);
    }

    private function processingVersion(bool $includeRomanization, bool $includeTranslation): string
    {
        return self::processingVersionFor($includeRomanization, $includeTranslation);
    }

    private function isStalePreparingJob(SubtitleJob $job): bool
    {
        // Legacy queued jobs are not running and cannot be stale workers.
        if ($job->status !== 'running' || $job->stage !== 'preparing') {
            return false;
        }

        $seconds = max(1, (int) config('subtitles.queue.stale_preparing_seconds', 60));

        return $job->updated_at->lte(now()->subSeconds($seconds));
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function attachBrowserCaptionsIfEligible(SubtitleJob $job, array $payload): void
    {
        if (! config('subtitles.caption_fast_path.enabled', true)) {
            return;
        }

        $captions = $payload['prefetchedCaptions'] ?? null;
        if (! is_array($captions)) {
            return;
        }

        $isAutoGenerated = ($captions['isAutoGenerated'] ?? false) === true;
        if ($isAutoGenerated && ! config('subtitles.caption_fast_path.speed0_preview_enabled', true)) {
            return;
        }

        $language = LanguageCatalog::normalizeCode(is_string($captions['language'] ?? null) ? $captions['language'] : null);
        if ($language === null || ($job->source_language !== 'auto' && $job->source_language !== $language)) {
            return;
        }

        $webVtt = is_string($captions['webVtt'] ?? null) ? $captions['webVtt'] : '';
        $transcript = app(YouTubeCreatorCaptions::class)->parseTimedCues($webVtt, $language);
        if ($transcript === null) {
            return;
        }

        if ($isAutoGenerated) {
            $this->attachAutoCaptionSpeed0Preview($job, $transcript, $language);

            return;
        }

        $updates = [
            'transcript_source' => 'browser_captions',
            'detected_source_language' => $language,
        ];
        if ($job->video_duration_seconds === null && $transcript->durationSeconds !== null && $transcript->durationSeconds > 0) {
            $updates['video_duration_seconds'] = max(1, (int) ceil($transcript->durationSeconds));
        }

        $this->artifacts->putTranscript($job, $transcript);
        $job->forceFill($updates)->save();
    }

    /**
     * Store YouTube auto-generated captions solely as a transient Speed-0 preview
     * artifact while real verbatim ASR runs in full.
     */
    private function attachAutoCaptionSpeed0Preview(
        SubtitleJob $job,
        TimestampedTranscript $transcript,
        string $language,
    ): void {
        try {
            $previewCues = app(TimestampedSubtitleTrackGenerator::class)->draftCues($transcript);
        } catch (Throwable) {
            return;
        }

        if ($previewCues === []) {
            return;
        }

        foreach ($previewCues as $index => &$cue) {
            $cue['cueId'] = 'preview-cue-'.$index;
            $cue['index'] = $index;
        }
        unset($cue);

        if ($job->usesTwoSpeedPipeline()) {
            $playheadMs = max(0, (int) ($job->playhead_seconds ?? 0) * 1000);
            $windowStartMs = $playheadMs - 2000;
            $windowEndMs = $playheadMs + 18000;

            $overlapping = array_values(array_filter(
                $previewCues,
                static fn (array $cue): bool => (int) $cue['endMs'] > $windowStartMs && (int) $cue['startMs'] < $windowEndMs,
            ));
            $windowCues = $overlapping !== []
                ? array_slice($overlapping, 0, 4)
                : array_slice($previewCues, 0, 3);

            if ($windowCues !== []) {
                try {
                    $previewJob = (clone $job)->forceFill([
                        'detected_source_language' => $job->detected_source_language ?: $language,
                    ]);
                    $enriched = app(SubtitleRefinementPipeline::class)->buildFastCues($previewJob, $windowCues);
                    $enrichedById = [];
                    foreach ($enriched->cues as $enrichedCue) {
                        if (is_string($enrichedCue['cueId'] ?? null)) {
                            $enrichedById[$enrichedCue['cueId']] = $enrichedCue;
                        }
                    }
                    foreach ($previewCues as $index => $cue) {
                        if (isset($enrichedById[$cue['cueId']])) {
                            $previewCues[$index] = $enrichedById[$cue['cueId']];
                        }
                    }
                } catch (Throwable) {
                    // Best-effort Speed-0 preview translation must never fail job creation.
                }
            }
        }

        $this->artifacts->putSpeed0PreviewCues($job, $previewCues);
        app(SubtitleJobEventBus::class)->publish($job->public_id);
    }
}
