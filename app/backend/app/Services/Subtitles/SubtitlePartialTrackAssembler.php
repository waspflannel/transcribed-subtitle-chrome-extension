<?php

namespace App\Services\Subtitles;

use App\Models\SubtitleJob;
use App\Models\SubtitleJobArtifact;
use Illuminate\Support\Arr;

class SubtitlePartialTrackAssembler
{
    /** Preview fixed source cues immediately, then add validated annotations as batches arrive. */
    public function assemble(SubtitleJob $job): ?array
    {
        return $job->status === 'running' ? $this->build($job) : null;
    }

    private function build(SubtitleJob $job): ?array
    {
        $artifacts = SubtitleJobArtifact::query()
            ->where('subtitle_job_id', $job->id)
            ->where('run_id', $job->run_id)
            ->whereIn('artifact_type', [
                SubtitleJobArtifactStore::DRAFT_CUES,
                SubtitleJobArtifactStore::ANALYZED_CUES,
                SubtitleJobArtifactStore::ANALYZED_CUES_STREAM,
                SubtitleJobArtifactStore::PLAYHEAD_PARTIAL_CUES,
                SubtitleJobArtifactStore::SPEED0_PREVIEW_CUES,
            ])
            ->orderBy('batch_index')
            ->get();

        $draft = $artifacts->firstWhere('artifact_type', SubtitleJobArtifactStore::DRAFT_CUES);
        $playhead = $artifacts->firstWhere('artifact_type', SubtitleJobArtifactStore::PLAYHEAD_PARTIAL_CUES);
        $speed0 = $artifacts->firstWhere('artifact_type', SubtitleJobArtifactStore::SPEED0_PREVIEW_CUES);

        if ($draft === null && $playhead === null && $speed0 === null) {
            return null;
        }

        $includeTokens = (bool) config('subtitles.two_speed.enabled', true);
        $authoritativeCues = [];
        $analyzed = [];
        $authoritativeMaxEndMs = 0;
        $revision = 0;

        if ($draft !== null) {
            foreach ($draft->payload['cues'] ?? [] as $cue) {
                if (! is_array($cue) || ! is_string($cue['cueId'] ?? null)) {
                    continue;
                }
                $authoritativeCues[$cue['cueId']] = Arr::only($cue, ['cueId', 'index', 'startMs', 'endMs', 'sourceText']);
                $authoritativeMaxEndMs = max($authoritativeMaxEndMs, (int) $cue['endMs']);
            }
            $revision += (int) ($draft->payload['revision'] ?? 1);

            foreach ($artifacts->where('artifact_type', SubtitleJobArtifactStore::ANALYZED_CUES_STREAM) as $streamArtifact) {
                foreach ($streamArtifact->payload['cues'] ?? [] as $cue) {
                    $cueId = is_array($cue) ? ($cue['cueId'] ?? null) : null;
                    if (! is_string($cueId) || ! isset($authoritativeCues[$cueId])) {
                        continue;
                    }
                    $authoritativeCues[$cueId] = [
                        ...$authoritativeCues[$cueId],
                        ...$this->extractAnnotationFields($cue, $includeTokens),
                    ];
                }
                $revision += (int) ($streamArtifact->payload['revision'] ?? 1);
            }

            foreach ($artifacts->where('artifact_type', SubtitleJobArtifactStore::ANALYZED_CUES) as $artifact) {
                foreach ($artifact->payload['cues'] ?? [] as $cue) {
                    $cueId = is_array($cue) ? ($cue['cueId'] ?? null) : null;
                    if (! is_string($cueId) || ! isset($authoritativeCues[$cueId])) {
                        continue;
                    }
                    $authoritativeCues[$cueId] = [
                        ...$authoritativeCues[$cueId],
                        ...$this->extractAnnotationFields($cue, $includeTokens),
                    ];
                    $analyzed[$cueId] = true;
                }
                $revision += (int) ($artifact->payload['revision'] ?? 1);
            }
        }

        $readyThroughMs = 0;
        foreach ($authoritativeCues as $cue) {
            if (! isset($analyzed[$cue['cueId']])) {
                break;
            }
            $readyThroughMs = (int) $cue['endMs'];
        }

        $acceptedPlayheadCues = [];
        if ($playhead !== null) {
            $revision += (int) ($playhead->payload['revision'] ?? 1);
            foreach ($playhead->payload['cues'] ?? [] as $cue) {
                $formatted = is_array($cue) ? $this->formatStandaloneCue($cue, $includeTokens) : null;
                if ($formatted !== null && $formatted['startMs'] >= $authoritativeMaxEndMs) {
                    $acceptedPlayheadCues[] = $formatted;
                }
            }
            usort($acceptedPlayheadCues, static fn (array $a, array $b): int => $a['startMs'] <=> $b['startMs'] ?: ($a['endMs'] <=> $b['endMs']));
        }

        $coveredRanges = [];
        if ($authoritativeCues !== [] && $authoritativeMaxEndMs > 0) {
            $coveredRanges[] = [0, $authoritativeMaxEndMs];
        }
        $playheadBoundsByGroup = [];
        foreach ($acceptedPlayheadCues as $pos => $cue) {
            $groupKey = preg_match('/^playhead-(\d+)-/', $cue['cueId'], $match) === 1
                ? 'chunk-'.$match[1]
                : 'cue-'.$pos;
            if (! isset($playheadBoundsByGroup[$groupKey])) {
                $playheadBoundsByGroup[$groupKey] = [$cue['startMs'], $cue['endMs']];
            } else {
                $playheadBoundsByGroup[$groupKey][0] = min($playheadBoundsByGroup[$groupKey][0], $cue['startMs']);
                $playheadBoundsByGroup[$groupKey][1] = max($playheadBoundsByGroup[$groupKey][1], $cue['endMs']);
            }
        }
        foreach ($playheadBoundsByGroup as $range) {
            $coveredRanges[] = $range;
        }

        $acceptedSpeed0Cues = [];
        if ($speed0 !== null) {
            $revision += (int) ($speed0->payload['revision'] ?? 1);
            foreach ($speed0->payload['cues'] ?? [] as $cue) {
                $formatted = is_array($cue) ? $this->formatStandaloneCue($cue, $includeTokens) : null;
                if ($formatted === null) {
                    continue;
                }
                if ($this->overlapsCoveredRange($formatted['startMs'], $formatted['endMs'], $coveredRanges)) {
                    continue;
                }
                $acceptedSpeed0Cues[] = $formatted;
            }
        }

        $mergedExtra = $acceptedPlayheadCues !== [] || $acceptedSpeed0Cues !== [];
        if (! $mergedExtra) {
            $combined = array_values($authoritativeCues);
        } else {
            $combined = [
                ...array_values($authoritativeCues),
                ...$acceptedPlayheadCues,
                ...$acceptedSpeed0Cues,
            ];
            usort($combined, static fn (array $a, array $b): int => ((int) $a['startMs']) <=> ((int) $b['startMs']) ?: (((int) $a['endMs']) <=> ((int) $b['endMs'])));
            foreach ($combined as $position => &$cue) {
                $cue['index'] = $position;
            }
            unset($cue);
        }

        return $combined === [] ? null : [
            'jobId' => $job->public_id,
            'youtubeVideoId' => $job->youtube_video_id,
            'revision' => max(1, $revision),
            'readyThroughMs' => $readyThroughMs,
            'cues' => $combined,
        ];
    }

    /**
     * @param  array<string, mixed>  $cue
     * @return array<string, mixed>
     */
    private function extractAnnotationFields(array $cue, bool $includeTokens): array
    {
        $fields = [];

        if (is_string($cue['translatedText'] ?? null) && $cue['translatedText'] !== '') {
            $fields['translatedText'] = $cue['translatedText'];
        }

        if (is_string($cue['romanization'] ?? null) && $cue['romanization'] !== '') {
            $fields['romanization'] = $cue['romanization'];
        }

        if ($includeTokens && is_array($cue['tokens'] ?? null) && $cue['tokens'] !== []) {
            $fields['tokens'] = array_values($cue['tokens']);
        }

        return $fields;
    }

    /**
     * @param  array<string, mixed>  $cue
     * @return array<string, mixed>|null
     */
    private function formatStandaloneCue(array $cue, bool $includeTokens): ?array
    {
        $cueId = $cue['cueId'] ?? null;
        $sourceText = $cue['sourceText'] ?? null;
        $startMs = $cue['startMs'] ?? null;
        $endMs = $cue['endMs'] ?? null;

        if (! is_string($cueId) || $cueId === '' || ! is_string($sourceText) || trim($sourceText) === '') {
            return null;
        }
        if (! is_numeric($startMs) || ! is_numeric($endMs)) {
            return null;
        }

        $start = (int) $startMs;
        $end = (int) $endMs;
        if ($start < 0 || $end <= $start) {
            return null;
        }

        return [
            'cueId' => $cueId,
            'index' => is_numeric($cue['index'] ?? null) ? max(0, (int) $cue['index']) : 0,
            'startMs' => $start,
            'endMs' => $end,
            'sourceText' => $sourceText,
            ...$this->extractAnnotationFields($cue, $includeTokens),
        ];
    }

    /**
     * @param  list<array{0: int, 1: int}>  $coveredRanges
     */
    private function overlapsCoveredRange(int $startMs, int $endMs, array $coveredRanges): bool
    {
        foreach ($coveredRanges as [$coveredStart, $coveredEnd]) {
            if (! ($endMs <= $coveredStart || $startMs >= $coveredEnd)) {
                return true;
            }
        }

        return false;
    }
}
