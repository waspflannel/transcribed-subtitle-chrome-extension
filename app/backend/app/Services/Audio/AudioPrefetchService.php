<?php

namespace App\Services\Audio;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

class AudioPrefetchService
{
    public function isEnabled(): bool
    {
        return (bool) config('subtitles.prefetch.enabled', true);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function get(string $youtubeVideoId): ?array
    {
        if (! $this->isEnabled() || $youtubeVideoId === '') {
            return null;
        }

        try {
            $value = Cache::get($this->cacheKey($youtubeVideoId));

            return is_array($value) ? $value : null;
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function put(string $youtubeVideoId, array $data): void
    {
        if (! $this->isEnabled() || $youtubeVideoId === '') {
            return;
        }

        $ttlSeconds = max(10, (int) config('subtitles.prefetch.ttl_seconds', 600));

        try {
            Cache::put($this->cacheKey($youtubeVideoId), $data, now()->addSeconds($ttlSeconds));
        } catch (Throwable) {
            // Prefetch is best-effort and must never fail generation.
        }
    }

    public function forget(string $youtubeVideoId): void
    {
        if ($youtubeVideoId === '') {
            return;
        }

        try {
            Cache::forget($this->cacheKey($youtubeVideoId));
        } catch (Throwable) {
            // Best-effort eviction.
        }
    }

    /**
     * Warm metadata for a YouTube video ahead of clicking Generate.
     *
     * @return array{youtubeVideoId: string, cached: bool, available: bool, durationSeconds?: int}
     */
    public function prefetch(string $youtubeVideoId, string $youtubeUrl): array
    {
        if (! $this->isEnabled()) {
            return [
                'youtubeVideoId' => $youtubeVideoId,
                'cached' => false,
                'available' => false,
            ];
        }

        $existing = $this->get($youtubeVideoId);

        if ($existing !== null) {
            $duration = $existing['durationSeconds'] ?? null;

            return [
                'youtubeVideoId' => $youtubeVideoId,
                'cached' => true,
                'available' => true,
                ...(is_int($duration) ? ['durationSeconds' => $duration] : []),
            ];
        }

        try {
            $lock = Cache::lock($this->lockKey($youtubeVideoId), 30);

            if (! $lock->get()) {
                return [
                    'youtubeVideoId' => $youtubeVideoId,
                    'cached' => false,
                    'available' => false,
                ];
            }

            try {
                $rechecked = $this->get($youtubeVideoId);

                if ($rechecked !== null) {
                    $duration = $rechecked['durationSeconds'] ?? null;

                    return [
                        'youtubeVideoId' => $youtubeVideoId,
                        'cached' => true,
                        'available' => true,
                        ...(is_int($duration) ? ['durationSeconds' => $duration] : []),
                    ];
                }

                [$metadata, $durationSeconds] = app(YouTubeAudioSource::class)->extractValidatedMetadata($youtubeUrl);

                $this->put($youtubeVideoId, [
                    'metadata' => $metadata,
                    'durationSeconds' => $durationSeconds,
                    'fetchedAt' => now()->toISOString(),
                ]);

                return [
                    'youtubeVideoId' => $youtubeVideoId,
                    'cached' => true,
                    'available' => true,
                    'durationSeconds' => $durationSeconds,
                ];
            } finally {
                $lock->release();
            }
        } catch (Throwable $exception) {
            Log::info('backend.audio_prefetch_skipped', [
                'youtube_video_id' => $youtubeVideoId,
                'exception' => $exception::class,
            ]);

            return [
                'youtubeVideoId' => $youtubeVideoId,
                'cached' => false,
                'available' => false,
            ];
        }
    }

    private function cacheKey(string $youtubeVideoId): string
    {
        return 'subtitle-prefetch:'.$youtubeVideoId;
    }

    private function lockKey(string $youtubeVideoId): string
    {
        return 'subtitle-prefetch-lock:'.$youtubeVideoId;
    }
}
