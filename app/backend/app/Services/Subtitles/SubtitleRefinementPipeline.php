<?php

namespace App\Services\Subtitles;

use App\Ai\SubtitleModel;
use App\Exceptions\SubtitleProcessingException;
use App\Jobs\RefineSubtitleTrackJob;
use App\Models\SubtitleJob;
use App\Models\SubtitleTrack;
use App\Services\Text\LocalCueRomanizer;
use App\Services\Text\LocalCueTokenizer;
use App\Services\Text\SubtitleText;
use App\Services\TranslationAnalysis\CueEnrichmentResult;
use App\Services\TranslationAnalysis\FastTranslationModelSelector;
use App\Services\TranslationAnalysis\LaravelAiTranslationAnalysisProvider;
use App\Services\TranslationAnalysis\StreamingCompactTranslationService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

class SubtitleRefinementPipeline
{
    public function __construct(
        private readonly LocalCueTokenizer $tokenizer,
        private readonly LocalCueRomanizer $romanizer,
        private readonly StreamingCompactTranslationService $streamingTranslator,
        private readonly LaravelAiTranslationAnalysisProvider $translationAnalysis,
    ) {}

    /**
     * Build Speed 1 cues using deterministic local tokenization + romanization and
     * compact streaming translation.
     *
     * @param  array<int, array<string, mixed>>  $batch
     * @param  (callable(array<string, mixed>): void)|null  $onCueUpdated
     */
    public function buildFastCues(SubtitleJob $job, array $batch, ?callable $onCueUpdated = null): CueEnrichmentResult
    {
        $language = is_string($job->detected_source_language) && $job->detected_source_language !== ''
            ? $job->detected_source_language
            : $job->source_language;
        $includeTranslation = $job->include_translation && $job->source_language !== $job->target_language;

        $indexed = [];
        $positionByCueIndex = [];
        $needsAiRomanization = false;
        $preparedByIndex = $this->tokenizer->prepareBatch(
            cues: $batch,
            sourceLanguage: $language,
            includeRomanization: $job->include_romanization && SubtitleText::hasNonLatinCues($batch),
        );

        foreach (array_values($batch) as $pos => $sourceCue) {
            $cue = $sourceCue;
            $cueIndex = (int) $cue['index'];
            $sourceText = (string) $cue['sourceText'];
            $prepared = $preparedByIndex[$cueIndex] ?? null;
            $cue['tokens'] = is_array($prepared['tokens'] ?? null)
                ? $prepared['tokens']
                : $this->tokenizer->tokenize($sourceText, $language);

            if ($job->include_romanization && SubtitleText::hasNonLatinCues([$cue])) {
                $romanization = is_string($prepared['romanization'] ?? null) && $prepared['romanization'] !== ''
                    ? $prepared['romanization']
                    : $this->romanizer->romanize($sourceText, $language, allowSidecar: $prepared === null);
                if ($romanization !== null) {
                    $cue['romanization'] = $romanization;
                } else {
                    unset($cue['romanization']);
                    $needsAiRomanization = true;
                }
            } else {
                unset($cue['romanization']);
            }

            $cue['translatedText'] = $sourceText;
            $indexed[$pos] = $cue;
            $positionByCueIndex[$cueIndex] = $pos;
        }

        if ($includeTranslation) {
            try {
                $translations = $this->streamingTranslator->translateBatch(
                    job: $job,
                    cues: $batch,
                    onCueTranslated: function (int $cueIndex, string $translatedText) use (&$indexed, $positionByCueIndex, $onCueUpdated): void {
                        $pos = $positionByCueIndex[$cueIndex] ?? null;
                        if ($pos === null) {
                            return;
                        }

                        $indexed[$pos]['translatedText'] = $translatedText;
                        if ($onCueUpdated !== null) {
                            $onCueUpdated($indexed[$pos]);
                        }
                    },
                    includeRomanization: $needsAiRomanization,
                    onCueRomanized: function (int $cueIndex, string $romanization) use (&$indexed, $positionByCueIndex, $onCueUpdated): void {
                        $pos = $positionByCueIndex[$cueIndex] ?? null;
                        if ($pos === null) {
                            return;
                        }

                        $indexed[$pos]['romanization'] = $romanization;
                        if ($onCueUpdated !== null) {
                            $onCueUpdated($indexed[$pos]);
                        }
                    },
                );

                foreach ($translations as $cueIndex => $translatedText) {
                    $pos = $positionByCueIndex[$cueIndex] ?? null;
                    if ($pos !== null) {
                        $indexed[$pos]['translatedText'] = $translatedText;
                    }
                }
            } catch (SubtitleProcessingException $exception) {
                if (($exception->context['reason'] ?? null) !== 'incomplete_compact_translation') {
                    throw $exception;
                }

                return $this->translationAnalysis->analyzeCueBatch(
                    batch: $batch,
                    allCues: $batch,
                    sourceLanguage: $job->source_language,
                    targetLanguage: $job->target_language,
                    includeTranslation: true,
                    includeRomanization: $job->include_romanization && SubtitleText::hasNonLatinCues($batch),
                    selection: app(FastTranslationModelSelector::class)->select($job),
                    job: $job,
                );
            }
        }

        return new CueEnrichmentResult(array_values($indexed));
    }

    /**
     * Queue Speed 2 flagship refinement on an already-ready Speed 1 track when enabled.
     */
    public function dispatchIfEligible(SubtitleJob $job, SubtitleTrack $track): bool
    {
        if (! config('subtitles.two_speed.enabled', true) || ! $job->isRefinementEnabled()) {
            return false;
        }

        if ($track->quality_tier !== 'fast') {
            return false;
        }

        $selection = SubtitleModel::forJob($job);
        if ($job->initial_ai_provider === null && in_array($selection->provider, ['codex', 'claude'], true)) {
            return false;
        }

        $needsAiRefinement = ($job->include_translation && $job->source_language !== $job->target_language)
            || ($job->include_romanization && SubtitleText::hasNonLatinCues($track->cues));
        if (! $needsAiRefinement) {
            return false;
        }

        $refinementRunId = (string) Str::uuid();

        $job->forceFill([
            'quality_tier' => 'fast',
            'refinement_status' => 'refining',
            'refinement_run_id' => $refinementRunId,
        ])->save();

        $track->forceFill([
            'quality_tier' => 'fast',
            'refinement_status' => 'refining',
        ])->save();

        RefineSubtitleTrackJob::dispatch($job->id, $refinementRunId)
            ->onConnection(SubtitleQueue::batchConnection())
            ->onQueue(SubtitleQueue::batchName())
            ->afterCommit();

        return true;
    }

    /**
     * Run background flagship enrichment over an existing Speed 1 track and swap it in
     * only if no user edit, lyrics correction, or cancellation superseded this run.
     */
    public function refine(int $subtitleJobId, string $refinementRunId): void
    {
        $job = SubtitleJob::query()->with('track')->find($subtitleJobId);
        $track = $job?->track;

        if (! $job instanceof SubtitleJob || ! $track instanceof SubtitleTrack) {
            return;
        }

        $expectedTrackId = $track->public_id;
        if (! $this->isStillActive($subtitleJobId, $refinementRunId, $expectedTrackId)) {
            return;
        }

        try {
            $originalCues = array_values($track->cues);
            if ($originalCues === []) {
                return;
            }

            $batchSize = max(1, (int) config('subtitles.two_speed.refinement_batch_max_cues', 25));
            $includeTranslation = $job->include_translation && $job->source_language !== $job->target_language;
            $selection = SubtitleModel::forJob($job);
            $refinedCues = [];

            foreach (array_chunk($originalCues, $batchSize) as $batch) {
                if (! $this->isStillActive($subtitleJobId, $refinementRunId, $expectedTrackId)) {
                    return;
                }

                $includeRomanization = $job->include_romanization && SubtitleText::hasNonLatinCues($batch);
                $result = $this->translationAnalysis->analyzeCueBatch(
                    batch: $batch,
                    allCues: $originalCues,
                    sourceLanguage: $job->source_language,
                    targetLanguage: $job->target_language,
                    includeTranslation: $includeTranslation,
                    includeRomanization: $includeRomanization,
                    beforeRetry: fn (): bool => $this->isStillActive($subtitleJobId, $refinementRunId, $expectedTrackId),
                    selection: $selection,
                    job: $job,
                );

                // Keep timing boundaries and source text immutable across Speed 1 -> Speed 2 upgrades.
                foreach (array_values($batch) as $pos => $original) {
                    $updated = $result->cues[$pos] ?? $original;
                    $updated['cueId'] = $original['cueId'];
                    $updated['index'] = $original['index'];
                    $updated['startMs'] = $original['startMs'];
                    $updated['endMs'] = $original['endMs'];
                    $updated['sourceText'] = $original['sourceText'];
                    $refinedCues[] = $updated;
                }
            }

            $swapped = DB::transaction(function () use ($subtitleJobId, $refinementRunId, $expectedTrackId, $refinedCues): ?SubtitleJob {
                $lockedJob = SubtitleJob::query()->whereKey($subtitleJobId)->lockForUpdate()->first();
                if (! $lockedJob instanceof SubtitleJob || $lockedJob->status !== 'completed'
                    || $lockedJob->refinement_run_id !== $refinementRunId
                    || $lockedJob->refinement_status !== 'refining') {
                    return null;
                }

                $lockedTrack = SubtitleTrack::query()
                    ->where('subtitle_job_id', $lockedJob->id)
                    ->where('public_id', $expectedTrackId)
                    ->lockForUpdate()
                    ->first();

                if (! $lockedTrack instanceof SubtitleTrack
                    || $lockedTrack->lyricsCorrection()->whereIn('status', ['queued', 'running'])->exists()) {
                    return null;
                }

                $mergedCues = $this->preserveWordCards($lockedTrack->cues, $refinedCues);

                $lockedTrack->update([
                    'cues' => $mergedCues,
                    'quality_tier' => 'refined',
                    'refinement_status' => 'completed',
                ]);

                $lockedJob->update([
                    'quality_tier' => 'refined',
                    'refinement_status' => 'completed',
                    'refinement_run_id' => null,
                ]);

                return $lockedJob;
            }, attempts: 5);

            if ($swapped !== null) {
                app(SubtitleJobEventBus::class)->publish($swapped->public_id);
            }
        } catch (Throwable $exception) {
            if ($exception instanceof SubtitleProcessingException
                && ($exception->isTransient() || ($exception->context['reason'] ?? null) === 'provider_admission')) {
                throw $exception;
            }

            Log::warning('backend.subtitle_refinement_failed', [
                'job_id' => $job->public_id,
                'refinement_run_id' => $refinementRunId,
                'exception' => $exception::class,
            ]);

            $this->markFailed($subtitleJobId, $refinementRunId);
        }
    }

    public function markFailed(int $subtitleJobId, string $refinementRunId): bool
    {
        $publicJobId = DB::transaction(function () use ($subtitleJobId, $refinementRunId): ?string {
            $lockedJob = SubtitleJob::query()->whereKey($subtitleJobId)->lockForUpdate()->first();
            if (! $lockedJob instanceof SubtitleJob || $lockedJob->refinement_run_id !== $refinementRunId) {
                return null;
            }

            $lockedJob->update([
                'refinement_status' => 'failed',
                'refinement_run_id' => null,
            ]);
            if ($lockedJob->track instanceof SubtitleTrack) {
                $lockedJob->track->update(['refinement_status' => 'failed']);
            }

            return $lockedJob->public_id;
        }, attempts: 5);

        if ($publicJobId !== null) {
            app(SubtitleJobEventBus::class)->publish($publicJobId);

            return true;
        }

        return false;
    }

    public function cancelActiveRefinement(SubtitleJob $job, ?SubtitleTrack $track = null): void
    {
        if ($job->refinement_status !== 'refining' && $job->refinement_run_id === null) {
            return;
        }

        $job->forceFill([
            'refinement_status' => 'cancelled',
            'refinement_run_id' => null,
        ])->save();

        $track ??= $job->track;
        if ($track instanceof SubtitleTrack) {
            $track->forceFill(['refinement_status' => 'cancelled'])->save();
        }

        app(SubtitleJobEventBus::class)->publish($job->public_id);
    }

    /**
     * Carry over Word Cards created on Speed 1 tokens when Speed 2 produces matching tokens.
     *
     * @param  array<int, array<string, mixed>>  $existingCues
     * @param  array<int, array<string, mixed>>  $refinedCues
     * @return array<int, array<string, mixed>>
     */
    private function preserveWordCards(array $existingCues, array $refinedCues): array
    {
        $cardsByCueId = [];
        foreach ($existingCues as $cue) {
            $cueId = $cue['cueId'] ?? null;
            if (! is_string($cueId) || ! is_array($cue['tokens'] ?? null)) {
                continue;
            }
            foreach ($cue['tokens'] as $token) {
                if (is_array($token) && isset($token['wordCard']) && is_string($token['text'] ?? null)) {
                    $key = ($token['normalizedText'] ?? '') !== '' ? (string) $token['normalizedText'] : (string) $token['text'];
                    $cardsByCueId[$cueId][$key] = $token['wordCard'];
                }
            }
        }

        if ($cardsByCueId === []) {
            return $refinedCues;
        }

        foreach ($refinedCues as &$cue) {
            $cueId = $cue['cueId'] ?? null;
            if (! is_string($cueId) || ! isset($cardsByCueId[$cueId]) || ! is_array($cue['tokens'] ?? null)) {
                continue;
            }
            foreach ($cue['tokens'] as &$token) {
                if (! is_array($token) || ! is_string($token['text'] ?? null)) {
                    continue;
                }
                $key = ($token['normalizedText'] ?? '') !== '' ? (string) $token['normalizedText'] : (string) $token['text'];
                if (isset($cardsByCueId[$cueId][$key])) {
                    $token['wordCard'] = $cardsByCueId[$cueId][$key];
                }
            }
            unset($token);
        }
        unset($cue);

        return $refinedCues;
    }

    private function isStillActive(int $subtitleJobId, string $refinementRunId, string $expectedTrackId): bool
    {
        $job = SubtitleJob::query()->with('track')->find($subtitleJobId);
        if (! $job instanceof SubtitleJob || $job->status !== 'completed'
            || $job->refinement_run_id !== $refinementRunId
            || $job->refinement_status !== 'refining') {
            return false;
        }

        $track = $job->track;
        if (! $track instanceof SubtitleTrack || $track->public_id !== $expectedTrackId) {
            return false;
        }

        return ! $track->lyricsCorrection()->whereIn('status', ['queued', 'running'])->exists();
    }
}
