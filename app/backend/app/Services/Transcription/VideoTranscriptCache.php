<?php

namespace App\Services\Transcription;

use App\Exceptions\SubtitleProcessingException;
use App\Models\CachedVideoTranscript;
use App\Support\SubtitleProcessingVersion;
use Laravel\Ai\Enums\Lab;

/**
 * Caches transcripts per video so re-generating the same YouTube video skips
 * acquire, optimize, and transcribe entirely. Keyed by
 * (youtube_video_id, requested_source_language, transcription model, and
 * processing version). Ingestion mode also distinguishes entries.
 *
 * `subtitles.transcript_cache.ttl_days` <= 0 disables both reads and writes.
 */
class VideoTranscriptCache
{
    public function find(
        string $youtubeVideoId,
        string $requestedSourceLanguage,
        string $ingestionMode = 'upload',
        string $transcriptionProvider = 'elevenlabs',
        ?string $transcriptionModel = null,
    ): ?CachedVideoTranscript {
        if ($this->ttlDays() <= 0) {
            return null;
        }

        $entry = CachedVideoTranscript::query()
            ->where('youtube_video_id', $youtubeVideoId)
            ->where('requested_source_language', $requestedSourceLanguage)
            ->where('transcription_model', $this->transcriptionModel($ingestionMode, $transcriptionProvider, $transcriptionModel))
            ->where('expires_at', '>', now())
            ->first();

        return $entry;
    }

    public function store(
        string $youtubeVideoId,
        string $requestedSourceLanguage,
        TimestampedTranscript $transcript,
        int $audioDurationSeconds,
        string $ingestionMode = 'upload',
        string $transcriptionProvider = 'elevenlabs',
        ?string $transcriptionModel = null,
    ): void {
        if ($this->ttlDays() <= 0) {
            return;
        }

        // One INSERT ... ON CONFLICT statement: two jobs caching the same video
        // at once cannot hit the unique key. Upsert skips model casts.
        CachedVideoTranscript::query()->upsert(
            [
                'youtube_video_id' => $youtubeVideoId,
                'requested_source_language' => $requestedSourceLanguage,
                'transcription_model' => $this->transcriptionModel($ingestionMode, $transcriptionProvider, $transcriptionModel),
                'audio_duration_seconds' => $audioDurationSeconds,
                'payload' => json_encode([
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
                ], JSON_THROW_ON_ERROR),
                'expires_at' => now()->addDays($this->ttlDays()),
            ],
            ['youtube_video_id', 'requested_source_language', 'transcription_model'],
            ['audio_duration_seconds', 'payload', 'expires_at'],
        );
    }

    public function transcript(CachedVideoTranscript $entry): TimestampedTranscript
    {
        $payload = $entry->payload;
        $segments = $payload['segments'] ?? null;

        if (! is_array($segments) || ! is_string($payload['language'] ?? null) || ! is_string($payload['webVtt'] ?? null)) {
            throw SubtitleProcessingException::transcriptionFailed('Cached transcript payload is unusable.', [
                'reason' => 'invalid_cached_transcript',
                'cached_video_transcript_id' => $entry->id,
            ]);
        }

        return new TimestampedTranscript(
            language: $payload['language'],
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
            webVtt: $payload['webVtt'],
        );
    }

    /**
     * Report whether a usable cached transcript exists for the given video and
     * active transcription configuration, plus the total non-expired row count.
     *
     * @return array{cached: bool, cachedCount: int}
     */
    public function statusForVideo(
        string $youtubeVideoId,
        string $ingestionMode = 'upload',
        string $transcriptionProvider = 'elevenlabs',
        ?string $transcriptionModel = null,
        ?string $requestedSourceLanguage = null,
    ): array {
        if ($this->ttlDays() <= 0 || $youtubeVideoId === '') {
            return ['cached' => false, 'cachedCount' => 0];
        }

        $now = now();
        $cachedCount = CachedVideoTranscript::query()
            ->where('youtube_video_id', $youtubeVideoId)
            ->where('expires_at', '>', $now)
            ->count();

        if ($cachedCount === 0) {
            return ['cached' => false, 'cachedCount' => 0];
        }

        $query = CachedVideoTranscript::query()
            ->where('youtube_video_id', $youtubeVideoId)
            ->where('transcription_model', $this->transcriptionModel($ingestionMode, $transcriptionProvider, $transcriptionModel))
            ->where('expires_at', '>', $now);

        if ($requestedSourceLanguage !== null && $requestedSourceLanguage !== '') {
            $query->where('requested_source_language', $requestedSourceLanguage);
        }

        return [
            'cached' => $query->exists(),
            'cachedCount' => $cachedCount,
        ];
    }

    public function forgetForVideo(string $youtubeVideoId): int
    {
        if ($youtubeVideoId === '') {
            return 0;
        }

        return CachedVideoTranscript::query()
            ->where('youtube_video_id', $youtubeVideoId)
            ->delete();
    }

    private function transcriptionModel(
        string $ingestionMode,
        string $transcriptionProvider = 'elevenlabs',
        ?string $transcriptionModel = null,
    ): string {
        $resolvedModel = trim((string) ($transcriptionModel ?: match ($transcriptionProvider) {
            'cohere_local' => config('ai.providers.cohere_local.models.transcription.default') ?: config('subtitles.cohere.model', 'cohere-transcribe-2.0'),
            'cohere_local_nano' => config('ai.providers.cohere_local_nano.models.transcription.default', 'cohere-transcribe-2.0-nano'),
            'whisper_compatible' => config('ai.providers.whisper_compatible.models.transcription.default', 'whisper-1'),
            'gemini_transcribe' => config('ai.providers.gemini_transcribe.models.transcription.default', 'gemini-transcribe-1'),
            default => config('ai.providers.'.Lab::ElevenLabs->value.'.models.transcription.default'),
        }));

        if ($transcriptionProvider === 'whisper_compatible') {
            $baseUrl = trim((string) config('ai.providers.whisper_compatible.url', ''));
            if ($baseUrl !== '') {
                $resolvedModel .= '@'.$baseUrl;
            }
        }

        $model = SubtitleProcessingVersion::transcriptCacheModel($resolvedModel, $transcriptionProvider);

        return $ingestionMode === 'upload' ? $model : $model.':'.$ingestionMode;
    }

    private function ttlDays(): int
    {
        return (int) config('subtitles.transcript_cache.ttl_days', 30);
    }
}
