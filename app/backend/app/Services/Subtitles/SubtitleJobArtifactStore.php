<?php

namespace App\Services\Subtitles;

use App\Exceptions\SubtitleProcessingException;
use App\Models\SubtitleJob;
use App\Models\SubtitleJobArtifact;
use App\Services\Audio\TemporaryAudioFile;
use App\Services\Transcription\TimestampedTranscript;
use App\Services\Transcription\TimestampedTranscriptSegment;
use App\Services\TranslationAnalysis\CueEnrichmentResult;
use Illuminate\Support\Facades\DB;

class SubtitleJobArtifactStore
{
    public const TRANSCRIPT = 'transcript';

    public const TRANSCRIPT_CHUNK = 'transcript_chunk';

    public const TRANSCRIPTION_PLAN = 'transcription_plan';

    public const ACQUIRED_AUDIO = 'acquired_audio';

    public function putAcquiredAudio(SubtitleJob $job, TemporaryAudioFile $audio): void
    {
        $this->put($job, self::ACQUIRED_AUDIO, get_object_vars($audio));
    }

    public function acquiredAudio(SubtitleJob $job): ?TemporaryAudioFile
    {
        return $this->hasArtifact($job, self::ACQUIRED_AUDIO)
            ? new TemporaryAudioFile(...$this->payload($job, self::ACQUIRED_AUDIO)) : null;
    }

    public function putTranscriptionPlan(SubtitleJob $job, array $plan): void
    {
        $this->put($job, self::TRANSCRIPTION_PLAN, $plan);
    }

    public function transcriptionPlan(SubtitleJob $job): ?array
    {
        return $this->hasArtifact($job, self::TRANSCRIPTION_PLAN)
            ? $this->payload($job, self::TRANSCRIPTION_PLAN) : null;
    }

    public const DRAFT_CUES = 'draft_cues';

    public const ANALYZED_CUES = 'analyzed_cues';

    public const ANALYZED_CUES_STREAM = 'analyzed_cues_stream';

    public const SPEED0_PREVIEW_CUES = 'speed0_preview_cues';

    public const PLAYHEAD_PARTIAL_CUES = 'playhead_partial_cues';

    public const PARTIAL_TRACK = 'partial_track';

    /**
     * @param  array<int, array<string, mixed>>  $cues
     */
    public function putSpeed0PreviewCues(SubtitleJob $job, array $cues): void
    {
        $existing = $this->hasArtifact($job, self::SPEED0_PREVIEW_CUES)
            ? $this->payload($job, self::SPEED0_PREVIEW_CUES)
            : [];

        $this->put($job, self::SPEED0_PREVIEW_CUES, [
            'cues' => array_values($cues),
            'revision' => ((int) ($existing['revision'] ?? 0)) + 1,
        ]);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function speed0PreviewCues(SubtitleJob $job): array
    {
        if (! $this->hasArtifact($job, self::SPEED0_PREVIEW_CUES)) {
            return [];
        }

        $cues = $this->payload($job, self::SPEED0_PREVIEW_CUES)['cues'] ?? null;

        return is_array($cues) ? array_values($cues) : [];
    }

    /**
     * @param  array<int, array<string, mixed>>  $cues
     */
    public function putPlayheadPartialCues(SubtitleJob $job, array $cues): void
    {
        $existing = $this->hasArtifact($job, self::PLAYHEAD_PARTIAL_CUES)
            ? $this->payload($job, self::PLAYHEAD_PARTIAL_CUES)
            : [];

        $this->put($job, self::PLAYHEAD_PARTIAL_CUES, [
            'cues' => array_values($cues),
            'revision' => ((int) ($existing['revision'] ?? 0)) + 1,
        ]);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function playheadPartialCues(SubtitleJob $job): array
    {
        if (! $this->hasArtifact($job, self::PLAYHEAD_PARTIAL_CUES)) {
            return [];
        }

        $cues = $this->payload($job, self::PLAYHEAD_PARTIAL_CUES)['cues'] ?? null;

        return is_array($cues) ? array_values($cues) : [];
    }

    /**
     * @param  array<int, array<string, mixed>>  $cues
     */
    public function putStreamingCueBatchProgress(SubtitleJob $job, int $batchIndex, array $cues): void
    {
        $existing = $this->hasArtifact($job, self::ANALYZED_CUES_STREAM, $batchIndex)
            ? $this->payload($job, self::ANALYZED_CUES_STREAM, $batchIndex)
            : [];

        $this->put($job, self::ANALYZED_CUES_STREAM, [
            'cues' => array_values($cues),
            'revision' => ((int) ($existing['revision'] ?? 0)) + 1,
        ], $batchIndex);
    }

    public function putCreatorCaptions(SubtitleJob $job, ?array $captions): void
    {
        $this->put($job, 'creator_captions', $captions ?? []);
    }

    public function creatorCaptions(SubtitleJob $job): ?array
    {
        return $this->hasArtifact($job, 'creator_captions') ? $this->payload($job, 'creator_captions') : null;
    }

    public function putTranscript(SubtitleJob $job, TimestampedTranscript $transcript): void
    {
        $this->put($job, self::TRANSCRIPT, [
            'language' => $transcript->language,
            'durationSeconds' => $transcript->durationSeconds,
            'webVtt' => $transcript->webVtt,
            'segments' => array_map(
                fn (TimestampedTranscriptSegment $segment): array => [
                    'startSeconds' => $segment->startSeconds,
                    'endSeconds' => $segment->endSeconds,
                    'text' => $segment->text,
                ],
                $transcript->segments,
            ),
        ]);
    }

    public function transcript(SubtitleJob $job): TimestampedTranscript
    {
        $payload = $this->payload($job, self::TRANSCRIPT);
        $segments = $payload['segments'] ?? null;

        if (! is_array($segments)) {
            $this->failMissingArtifact(self::TRANSCRIPT);
        }

        return new TimestampedTranscript(
            language: $this->stringPayloadValue($payload, 'language', self::TRANSCRIPT),
            durationSeconds: is_numeric($payload['durationSeconds'] ?? null)
                ? (float) $payload['durationSeconds']
                : null,
            segments: array_map(
                fn (array $segment): TimestampedTranscriptSegment => new TimestampedTranscriptSegment(
                    startSeconds: (float) $segment['startSeconds'],
                    endSeconds: (float) $segment['endSeconds'],
                    text: (string) $segment['text'],
                ),
                array_values($segments),
            ),
            webVtt: $this->stringPayloadValue($payload, 'webVtt', self::TRANSCRIPT),
        );
    }

    /**
     * Raw per-chunk Scribe payload plus the merge bounds the chunk was cut
     * with. chunkCount is stored on every row so the merge stage can detect
     * a silently missing chunk instead of producing a shorter transcript.
     *
     * @param  array<string, mixed>  $payload
     */
    public function putTranscriptChunk(
        SubtitleJob $job,
        int $chunkIndex,
        int $chunkCount,
        array $payload,
        float $audioStartSeconds,
        float $nominalStartSeconds,
        ?float $nominalEndSeconds,
        ?float $nextAudioStartSeconds = null,
    ): void {
        $this->put($job, self::TRANSCRIPT_CHUNK, [
            'chunkCount' => $chunkCount,
            'nextAudioStartSeconds' => $nextAudioStartSeconds,
            'payload' => $payload,
            'audioStartSeconds' => $audioStartSeconds,
            'nominalStartSeconds' => $nominalStartSeconds,
            'nominalEndSeconds' => $nominalEndSeconds,
        ], $chunkIndex);
    }

    /**
     * Every stored transcript chunk in chunk order, shaped for the chunk
     * merger. Fails loudly when any chunk is missing or malformed.
     *
     * @return array<int, array{payload: array<string, mixed>, audioStartSeconds: float, nominalStartSeconds: float, nominalEndSeconds: float|null}>
     */
    public function transcriptChunks(SubtitleJob $job, bool $contiguousPrefix = false): array
    {
        $artifacts = SubtitleJobArtifact::query()
            ->where('subtitle_job_id', $job->id)
            ->where('artifact_type', self::TRANSCRIPT_CHUNK)
            ->where('run_id', $job->run_id)
            ->orderBy('batch_index')
            ->get();

        if ($artifacts->isEmpty()) {
            if ($contiguousPrefix) {
                return [];
            }
            $this->failMissingArtifact(self::TRANSCRIPT_CHUNK);
        }

        $chunks = [];
        $expectedCount = null;

        foreach ($artifacts as $artifact) {
            if ($artifact->batch_index !== count($chunks)) {
                if ($contiguousPrefix) {
                    break;
                }
                $this->failMissingArtifact(self::TRANSCRIPT_CHUNK);
            }
            $payload = $artifact->payload;
            $chunkPayload = $payload['payload'] ?? null;
            $chunkCount = $payload['chunkCount'] ?? null;

            if (! is_array($chunkPayload) || ! is_int($chunkCount) || $chunkCount < 1
                || ($expectedCount !== null && $chunkCount !== $expectedCount)) {
                $this->failMissingArtifact(self::TRANSCRIPT_CHUNK);
            }

            $expectedCount ??= $chunkCount;
            $nominalEnd = $payload['nominalEndSeconds'] ?? null;

            $chunks[] = [
                'payload' => $chunkPayload,
                'nextAudioStartSeconds' => $payload['nextAudioStartSeconds'] ?? null,
                'audioStartSeconds' => (float) ($payload['audioStartSeconds'] ?? 0.0),
                'nominalStartSeconds' => (float) ($payload['nominalStartSeconds'] ?? 0.0),
                'nominalEndSeconds' => is_numeric($nominalEnd) ? (float) $nominalEnd : null,
            ];
        }

        if (! $contiguousPrefix && count($chunks) !== $expectedCount) {
            $this->failMissingArtifact(self::TRANSCRIPT_CHUNK);
        }

        return $chunks;
    }

    /**
     * Every currently persisted transcript chunk keyed by its chronological chunkIndex,
     * including non-prefix chunks that finished ahead of chunk 0.
     *
     * @return array<int, array{chunkIndex: int, payload: array<string, mixed>, nextAudioStartSeconds: float|null, audioStartSeconds: float, nominalStartSeconds: float, nominalEndSeconds: float|null}>
     */
    public function availableTranscriptChunksByIndex(SubtitleJob $job): array
    {
        $artifacts = SubtitleJobArtifact::query()
            ->where('subtitle_job_id', $job->id)
            ->where('artifact_type', self::TRANSCRIPT_CHUNK)
            ->where('run_id', $job->run_id)
            ->orderBy('batch_index')
            ->get();

        $chunks = [];

        foreach ($artifacts as $artifact) {
            $payload = $artifact->payload;
            $chunkPayload = is_array($payload) ? ($payload['payload'] ?? null) : null;
            if (! is_array($chunkPayload)) {
                continue;
            }

            $chunkIndex = (int) $artifact->batch_index;
            $nominalEnd = $payload['nominalEndSeconds'] ?? null;
            $nextAudioStart = $payload['nextAudioStartSeconds'] ?? null;

            $chunks[$chunkIndex] = [
                'chunkIndex' => $chunkIndex,
                'payload' => $chunkPayload,
                'nextAudioStartSeconds' => is_numeric($nextAudioStart) ? (float) $nextAudioStart : null,
                'audioStartSeconds' => (float) ($payload['audioStartSeconds'] ?? 0.0),
                'nominalStartSeconds' => (float) ($payload['nominalStartSeconds'] ?? 0.0),
                'nominalEndSeconds' => is_numeric($nominalEnd) ? (float) $nominalEnd : null,
            ];
        }

        return $chunks;
    }

    /**
     * @param  array<int, array<string, mixed>>  $cues
     */
    public function putCueCollection(
        SubtitleJob $job,
        string $artifactType,
        array $cues,
    ): void {
        $cues = array_values($cues);

        $this->put($job, $artifactType, [
            'cues' => $cues,
            'batchPlan' => $this->batchPlan($cues, $job, forPlayback: $artifactType === self::DRAFT_CUES),
        ]);
    }

    /** Append closed cues without moving any cue or batch already being analyzed. */
    public function appendDraftCues(SubtitleJob $job, array $cues): array
    {
        return DB::transaction(function () use ($job, $cues): array {
            $current = SubtitleJobLock::current($job->id, $job->run_id);
            if ($current === null || $current->status !== 'running' || $current->hasReadyTrack()) {
                return [];
            }
            $draft = $this->hasArtifact($job, self::DRAFT_CUES) ? $this->payload($job, self::DRAFT_CUES) : [];
            $previous = $draft['cues'] ?? [];
            if (array_slice($cues, 0, count($previous)) !== $previous) {
                throw SubtitleProcessingException::transcriptionFailed(context: ['reason' => 'published_cues_changed']);
            }
            $added = array_slice($cues, count($previous));
            if ($added === []) {
                return [];
            }
            $plan = $draft['batchPlan'] ?? [];
            $firstBatchIndex = count($plan);
            foreach ($this->batchPlan($added, $job, forPlayback: true) as [$start, $end]) {
                $plan[] = [$start + count($previous), $end + count($previous)];
            }
            $this->put($job, self::DRAFT_CUES, [
                'cues' => array_values($cues),
                'batchPlan' => $plan,
                'revision' => $draft === [] ? 1 : ($draft['revision'] ?? 1) + 1,
            ]);

            return range($firstBatchIndex, count($plan) - 1);
        }, attempts: 5);
    }

    public function pendingAnalysisIndexes(SubtitleJob $job): array
    {
        $completed = SubtitleJobArtifact::query()->where('subtitle_job_id', $job->id)
            ->where('run_id', $job->run_id)->where('artifact_type', self::ANALYZED_CUES)
            ->pluck('batch_index')->all();

        return array_values(array_diff(range(0, $this->batchCount($job, self::DRAFT_CUES) - 1), $completed));
    }

    public function analysisIsComplete(SubtitleJob $job): bool
    {
        if (! $this->hasArtifact($job, self::TRANSCRIPT) || ! $this->hasArtifact($job, self::DRAFT_CUES)) {
            return false;
        }
        $indexes = SubtitleJobArtifact::query()->where('subtitle_job_id', $job->id)
            ->where('run_id', $job->run_id)->where('artifact_type', self::ANALYZED_CUES)
            ->orderBy('batch_index')->pluck('batch_index')->all();

        return $indexes === range(0, $this->batchCount($job, self::DRAFT_CUES) - 1);
    }

    public function hasArtifact(SubtitleJob $job, string $artifactType, int $batchIndex = 0): bool
    {
        return SubtitleJobArtifact::query()->where('subtitle_job_id', $job->id)
            ->where('run_id', $job->run_id)->where('artifact_type', $artifactType)
            ->where('batch_index', $batchIndex)->exists();
    }

    public function cueCollection(SubtitleJob $job, string $artifactType): CueEnrichmentResult
    {
        $payload = $this->payload($job, $artifactType);
        $cues = $payload['cues'] ?? null;

        if (! is_array($cues)) {
            $this->failMissingArtifact($artifactType);
        }

        return new CueEnrichmentResult(
            cues: array_values($cues),
        );
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function cueBatch(SubtitleJob $job, string $artifactType, int $batchIndex): array
    {
        return $this->cueBatchWithContext($job, $artifactType, $batchIndex)['batch'];
    }

    /** Read the immutable batch bounds and two neighbouring cues on each side once. */
    public function cueBatchWithContext(SubtitleJob $job, string $artifactType, int $batchIndex): array
    {
        $payload = $this->payload($job, $artifactType);
        $cues = $payload['cues'] ?? null;

        if (! is_array($cues)) {
            $this->failMissingArtifact($artifactType);
        }

        $cues = array_values($cues);
        $bounds = $this->payloadBatchPlan($payload, $artifactType)[$batchIndex] ?? null;

        if ($bounds === null) {
            $this->failMissingArtifact($artifactType);
        }

        [$start, $end] = $bounds;
        $batch = array_slice($cues, $start, $end - $start + 1);

        if ($batch === []) {
            $this->failMissingArtifact($artifactType);
        }

        $contextStart = max(0, $start - 2);

        return [
            'batch' => $batch,
            'context' => array_slice($cues, $contextStart, $end + 3 - $contextStart),
        ];
    }

    public function cueBatchResult(SubtitleJob $job, string $artifactType, int $batchIndex): CueEnrichmentResult
    {
        $payload = $this->payload($job, $artifactType, $batchIndex);
        $cues = $payload['cues'] ?? null;

        if (! is_array($cues)) {
            $this->failMissingArtifact($artifactType);
        }

        return new CueEnrichmentResult(
            cues: array_values($cues),
        );
    }

    public function batchCount(SubtitleJob $job, string $artifactType): int
    {
        $payload = $this->payload($job, $artifactType);
        $cues = $payload['cues'] ?? null;

        if (! is_array($cues)) {
            $this->failMissingArtifact($artifactType);
        }

        return max(1, count($this->payloadBatchPlan($payload, $artifactType)));
    }

    public function cueCount(SubtitleJob $job, string $artifactType): int
    {
        $payload = $this->payload($job, $artifactType);
        $cues = $payload['cues'] ?? null;

        if (! is_array($cues)) {
            $this->failMissingArtifact($artifactType);
        }

        return count($cues);
    }

    public function putCueBatchResult(
        SubtitleJob $job,
        string $artifactType,
        int $batchIndex,
        CueEnrichmentResult $result,
    ): void {
        $this->put($job, $artifactType, [
            'cues' => array_values($result->cues),
        ], $batchIndex);
    }

    public function cueResultFromBatchArtifacts(SubtitleJob $job, string $artifactType): CueEnrichmentResult
    {
        $artifacts = SubtitleJobArtifact::query()
            ->where('subtitle_job_id', $job->id)
            ->where('artifact_type', $artifactType)
            ->where('run_id', $job->run_id)
            ->orderBy('batch_index')
            ->get();

        $expectedCount = $this->batchCount($job, self::DRAFT_CUES);
        if ($artifacts->pluck('batch_index')->all() !== range(0, $expectedCount - 1)) {
            $this->failMissingArtifact($artifactType);
        }

        $cues = [];

        foreach ($artifacts as $artifact) {
            $payload = $artifact->payload;
            $batchCues = $payload['cues'] ?? null;

            if (! is_array($batchCues)) {
                $this->failMissingArtifact($artifactType);
            }

            array_push($cues, ...array_values($batchCues));

        }

        return new CueEnrichmentResult($cues);
    }

    public function deleteForJob(SubtitleJob $job): void
    {
        SubtitleJobArtifact::query()
            ->where('subtitle_job_id', $job->id)
            ->where('run_id', $job->run_id)
            ->delete();
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function put(SubtitleJob $job, string $artifactType, array $payload, int $batchIndex = 0): void
    {
        DB::transaction(function () use ($job, $artifactType, $payload, $batchIndex): void {
            $currentJob = SubtitleJob::query()
                ->with('track')
                ->whereKey($job->id)
                ->lockForUpdate()
                ->first();

            if (
                ! $currentJob instanceof SubtitleJob
                || $currentJob->run_id !== $job->run_id
                || $currentJob->status !== 'running'
                || $currentJob->hasReadyTrack()
            ) {
                return;
            }

            SubtitleJobArtifact::query()->updateOrCreate(
                [
                    'subtitle_job_id' => $currentJob->id,
                    'artifact_type' => $artifactType,
                    'batch_index' => $batchIndex,
                    'run_id' => $currentJob->run_id,
                ],
                ['payload' => $payload],
            );

        }, attempts: 5);
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(SubtitleJob $job, string $artifactType, int $batchIndex = 0): array
    {
        $artifact = SubtitleJobArtifact::query()
            ->where('subtitle_job_id', $job->id)
            ->where('artifact_type', $artifactType)
            ->where('batch_index', $batchIndex)
            ->where('run_id', $job->run_id)
            ->first();

        $payload = $artifact?->payload;

        if (! is_array($payload)) {
            $this->failMissingArtifact($artifactType);
        }

        return $payload;
    }

    /**
     * Group cues into batches by cumulative sourceText length rather than a
     * fixed cue count, while retaining a maximum cue count per request.
     *
     * @param  array<int, array<string, mixed>>  $cues
     * @return array<int, array{0: int, 1: int}> inclusive [start, end] index pairs
     */
    public function batchPlan(array $cues, ?SubtitleJob $job = null, bool $forPlayback = false): array
    {
        $count = count($cues);

        if ($count === 0) {
            return [];
        }

        $plan = [];
        $start = 0;
        $chars = 0;

        foreach ($cues as $index => $cue) {
            $length = mb_strlen(is_string($cue['sourceText'] ?? null) ? $cue['sourceText'] : '');
            $size = $index - $start;
            $isOpening = $start === 0 && ($cues[0]['index'] ?? 0) === 0;
            $charBudget = $this->batchCharBudget($job, $forPlayback, $isOpening);
            $maxCues = $this->maxCuesPerBatch($job, $forPlayback, $isOpening);

            // Close the current batch before adding a cue that would push it
            // past the character budget or the max cue count -- but never emit
            // an empty batch, so a single over-budget cue forms its own batch.
            if ($size > 0 && ($chars + $length > $charBudget || $size >= $maxCues
                || ($forPlayback && $this->exceedsPlaybackBatch($cues[$start], $cue, $size + 1)))) {
                $plan[] = [$start, $index - 1];
                $start = $index;
                $chars = 0;
            }

            $chars += $length;
        }

        $plan[] = [$start, $count - 1];

        return config('subtitles.enrichment.balanced_batches', false)
            ? $this->balancedPlan($cues, $plan, $job, $forPlayback) : $plan;
    }

    private function exceedsPlaybackBatch(array $firstCue, array $lastCue, int $cueCount): bool
    {
        $opening = ($firstCue['index'] ?? -1) === 0;
        if ($opening && $cueCount > max(1, (int) config('subtitles.enrichment.first_batch_max_cues', 2))) {
            return true;
        }
        $seconds = (int) config($opening
            ? 'subtitles.enrichment.first_batch_seconds' : 'subtitles.enrichment.batch_seconds', 0);

        return $seconds > 0 && ($lastCue['endMs'] ?? 0) - ($firstCue['startMs'] ?? 0) > $seconds * 1000;
    }

    /** Balance estimated response work without adding calls or raising input limits. */
    private function balancedPlan(array $cues, array $baseline, ?SubtitleJob $job, bool $forPlayback): array
    {
        if (count($baseline) < 2) {
            return $baseline;
        }

        $lengths = array_map(fn (array $cue): int => mb_strlen(is_string($cue['sourceText'] ?? null) ? $cue['sourceText'] : ''), $cues);
        $weights = array_map(function (array $cue) use ($job): int {
            $text = is_string($cue['sourceText'] ?? null) ? $cue['sourceText'] : '';
            $nonLatin = preg_match_all('/[\p{Han}\p{Hiragana}\p{Katakana}\p{Hangul}\p{Thai}\p{Lao}]/u', $text);
            $words = preg_match_all('/[\p{L}\p{N}]+/u', $text);

            return 32 + mb_strlen($text) + 24 * max($words, (int) ceil($nonLatin / 2))
                + ($job?->include_translation ? mb_strlen($text) : 0)
                + ($job?->include_romanization ? 4 * $nonLatin : 0);
        }, $cues);
        $partition = function (int $budget) use ($weights, $lengths, $cues, $job, $forPlayback): array {
            $result = [];
            $start = $chars = $work = 0;
            foreach ($weights as $index => $weight) {
                $isOpening = $start === 0 && ($cues[0]['index'] ?? 0) === 0;
                if ($index > $start && ($work + $weight > $budget
                    || $chars + $lengths[$index] > $this->batchCharBudget($job, $forPlayback, $isOpening)
                    || $index - $start >= $this->maxCuesPerBatch($job, $forPlayback, $isOpening)
                    || ($forPlayback && $this->exceedsPlaybackBatch($cues[$start], $cues[$index], $index - $start + 1)))) {
                    $result[] = [$start, $index - 1];
                    $start = $index;
                    $chars = $work = 0;
                }
                $chars += $lengths[$index];
                $work += $weight;
            }
            $result[] = [$start, count($weights) - 1];

            return $result;
        };
        $low = max($weights);
        $high = array_sum($weights);
        while ($low < $high) {
            $mid = intdiv($low + $high, 2);
            if (count($partition($mid)) <= count($baseline)) {
                $high = $mid;
            } else {
                $low = $mid + 1;
            }
        }

        return $partition($low);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<int, array{0: int, 1: int}> inclusive [start, end] index pairs
     */
    private function payloadBatchPlan(array $payload, string $artifactType): array
    {
        $plan = $payload['batchPlan'] ?? null;

        if (is_array($plan)) {
            $resolved = [];

            foreach ($plan as $entry) {
                if (is_array($entry) && isset($entry[0], $entry[1])) {
                    $resolved[] = [(int) $entry[0], (int) $entry[1]];
                }
            }

            if ($resolved !== []) {
                return $resolved;
            }
        }

        $this->failMissingArtifact($artifactType);
    }

    private function batchCharBudget(?SubtitleJob $job = null, bool $forPlayback = false, bool $isOpening = false): int
    {
        if ($forPlayback && ! $isOpening && $job?->usesTwoSpeedPipeline()) {
            return max(1, (int) config('subtitles.enrichment.speed1_cue_batch_char_budget', 450));
        }

        return max(1, (int) config('subtitles.enrichment.cue_batch_char_budget', 250));
    }

    private function maxCuesPerBatch(?SubtitleJob $job = null, bool $forPlayback = false, bool $isOpening = false): int
    {
        if ($forPlayback && ! $isOpening && $job?->usesTwoSpeedPipeline()) {
            return max(1, (int) config('subtitles.enrichment.speed1_cue_batch_max_cues', 8));
        }

        return max(1, (int) config('subtitles.enrichment.cue_batch_max_cues', 5));
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function stringPayloadValue(array $payload, string $field, string $artifactType): string
    {
        if (! is_string($payload[$field] ?? null)) {
            $this->failMissingArtifact($artifactType);
        }

        return $payload[$field];
    }

    private function failMissingArtifact(string $artifactType): never
    {
        throw SubtitleProcessingException::enrichmentFailed(
            'Subtitle processing state is incomplete.',
            ['artifact_type' => $artifactType],
        );
    }
}
