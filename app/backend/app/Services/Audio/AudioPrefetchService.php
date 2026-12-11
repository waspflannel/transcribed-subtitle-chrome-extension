<?php

namespace App\Services\Audio;

use App\Models\SubtitleJob;
use App\Services\InstanceSettings;
use App\Services\Transcription\CohereLanguageSupport;
use App\Services\Transcription\CohereLocalTranscriptionService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

class AudioPrefetchService
{
    private const META_FILENAME = '.prefetch.json';

    public function isEnabled(): bool
    {
        return (bool) config('subtitles.prefetch.enabled', true);
    }

    public function isLocalAudioEnabled(): bool
    {
        return (bool) config('subtitles.prefetch.local_audio_enabled', true);
    }

    public function isLocalChunk0Enabled(): bool
    {
        return (bool) config('subtitles.prefetch.local_chunk0_enabled', true);
    }

    public function ttlSeconds(): int
    {
        return max(10, (int) config('subtitles.prefetch.ttl_seconds', 600));
    }

    public function maxAudioFiles(): int
    {
        return max(1, (int) config('subtitles.prefetch.max_audio_files', 3));
    }

    public function prefetchRootDirectory(): string
    {
        return rtrim((string) config('subtitles.youtube.temp_directory'), DIRECTORY_SEPARATOR)
            .DIRECTORY_SEPARATOR.'prefetch';
    }

    public function prefetchVideoDirectory(string $youtubeVideoId): string
    {
        return $this->prefetchRootDirectory().DIRECTORY_SEPARATOR.$youtubeVideoId;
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

        $ttlSeconds = $this->ttlSeconds();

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
            Cache::forget($this->runningKey($youtubeVideoId));
        } catch (Throwable) {
            // Best-effort eviction.
        }

        if ($this->isSafeVideoId($youtubeVideoId)) {
            $this->deleteVideoDirectory($this->prefetchVideoDirectory($youtubeVideoId));
        }
    }

    public function needsLocalAudioUpgrade(string $youtubeVideoId, string $sourceLanguage = 'auto'): bool
    {
        if (! $this->isEnabled() || ! $this->isSafeVideoId($youtubeVideoId) || ! $this->isLocalAudioEnabled()) {
            return false;
        }

        $existing = $this->get($youtubeVideoId);
        if ($existing === null || is_array($existing['audio'] ?? null)) {
            return false;
        }

        if ($this->hasRunningSubtitleJob()) {
            return false;
        }

        return $this->isAudioPrefetchProviderConfigured($sourceLanguage);
    }

    public function markQueuedIfLocalEligible(string $youtubeVideoId, string $sourceLanguage = 'auto'): bool
    {
        if (! $this->isEnabled() || ! $this->isSafeVideoId($youtubeVideoId) || ! $this->isLocalAudioEnabled()) {
            return false;
        }

        if ($this->hasRunningSubtitleJob()) {
            return false;
        }

        if (! $this->resolvePrefetchPlan($sourceLanguage)['audioEligible']) {
            return false;
        }

        $this->markRunning($youtubeVideoId);

        return true;
    }

    private function markRunning(string $youtubeVideoId): void
    {
        try {
            Cache::put($this->runningKey($youtubeVideoId), true, now()->addSeconds(180));
        } catch (Throwable) {
            // Best-effort status marker.
        }
    }

    public function clearRunning(string $youtubeVideoId): void
    {
        if (! $this->isSafeVideoId($youtubeVideoId)) {
            return;
        }

        try {
            Cache::forget($this->runningKey($youtubeVideoId));
        } catch (Throwable) {
            // Best-effort cleanup.
        }
    }

    public function isRunning(string $youtubeVideoId): bool
    {
        if (! $this->isEnabled() || ! $this->isSafeVideoId($youtubeVideoId)) {
            return false;
        }

        try {
            return Cache::get($this->runningKey($youtubeVideoId)) === true;
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * @return array{youtubeVideoId: string, status: 'idle'|'running'|'ready', audioReady: bool, chunk0Ready: bool}
     */
    public function status(string $youtubeVideoId): array
    {
        if (! $this->isEnabled() || ! $this->isSafeVideoId($youtubeVideoId)) {
            return [
                'youtubeVideoId' => $youtubeVideoId,
                'status' => 'idle',
                'audioReady' => false,
                'chunk0Ready' => false,
            ];
        }

        $cached = $this->get($youtubeVideoId);
        $audioReady = is_array($cached['audio'] ?? null);
        $chunk0Ready = is_array($cached['chunk0'] ?? null);
        $running = $this->isRunning($youtubeVideoId);

        $status = $running
            ? 'running'
            : (($audioReady || $chunk0Ready) ? 'ready' : 'idle');

        return [
            'youtubeVideoId' => $youtubeVideoId,
            'status' => $status,
            'audioReady' => $audioReady,
            'chunk0Ready' => $chunk0Ready,
        ];
    }

    /**
     * Warm metadata for a YouTube video ahead of clicking Generate.
     * When any configured ASR provider is active and no job is running,
     * speculatively download $0 local M4A audio; when local Cohere ASR is
     * active and healthy, also pre-transcribe chunk 0 ($0 API cost).
     *
     * @return array{youtubeVideoId: string, cached: bool, available: bool, durationSeconds?: int}
     */
    public function prefetch(string $youtubeVideoId, string $youtubeUrl, string $sourceLanguage = 'auto'): array
    {
        if (! $this->isEnabled() || ! $this->isSafeVideoId($youtubeVideoId)) {
            return [
                'youtubeVideoId' => $youtubeVideoId,
                'cached' => false,
                'available' => false,
                'status' => 'idle',
                'audioReady' => false,
                'chunk0Ready' => false,
            ];
        }

        $existing = $this->get($youtubeVideoId);

        if ($existing !== null && (is_array($existing['audio'] ?? null) || ! $this->needsLocalAudioUpgrade($youtubeVideoId, $sourceLanguage))) {
            if (is_array($existing['audio'] ?? null)) {
                $this->touchAudioAccess($youtubeVideoId);
            }

            $duration = $existing['durationSeconds'] ?? null;
            $status = $this->status($youtubeVideoId);

            return [
                'youtubeVideoId' => $youtubeVideoId,
                'cached' => true,
                'available' => true,
                ...(is_int($duration) ? ['durationSeconds' => $duration] : []),
                'status' => $status['status'],
                'audioReady' => $status['audioReady'],
                'chunk0Ready' => $status['chunk0Ready'],
            ];
        }

        try {
            $lock = Cache::lock($this->lockKey($youtubeVideoId), 120);

            if (! $lock->get()) {
                $status = $this->status($youtubeVideoId);

                return [
                    'youtubeVideoId' => $youtubeVideoId,
                    'cached' => false,
                    'available' => false,
                    'status' => $status['status'],
                    'audioReady' => $status['audioReady'],
                    'chunk0Ready' => $status['chunk0Ready'],
                ];
            }

            try {
                $rechecked = $this->get($youtubeVideoId);

                if ($rechecked !== null && is_array($rechecked['audio'] ?? null)) {
                    $this->touchAudioAccess($youtubeVideoId);
                    $this->clearRunning($youtubeVideoId);
                    $duration = $rechecked['durationSeconds'] ?? null;
                    $status = $this->status($youtubeVideoId);

                    return [
                        'youtubeVideoId' => $youtubeVideoId,
                        'cached' => true,
                        'available' => true,
                        ...(is_int($duration) ? ['durationSeconds' => $duration] : []),
                        'status' => $status['status'],
                        'audioReady' => $status['audioReady'],
                        'chunk0Ready' => $status['chunk0Ready'],
                    ];
                }

                if ($rechecked !== null) {
                    $entry = $rechecked;
                    $durationSeconds = is_int($rechecked['durationSeconds'] ?? null)
                        ? $rechecked['durationSeconds']
                        : null;
                } else {
                    [$metadata, $durationSeconds] = app(YouTubeAudioSource::class)->extractValidatedMetadata($youtubeUrl);

                    $entry = [
                        'metadata' => $metadata,
                        'durationSeconds' => $durationSeconds,
                        'fetchedAt' => now()->toISOString(),
                    ];
                    $this->put($youtubeVideoId, $entry);
                }

                $entry = $this->warmLocalArtifacts($youtubeVideoId, $youtubeUrl, $sourceLanguage, $entry);

                $this->clearRunning($youtubeVideoId);
                $status = $this->status($youtubeVideoId);
                $resolvedDuration = is_int($entry['durationSeconds'] ?? null)
                    ? $entry['durationSeconds']
                    : $durationSeconds;

                return [
                    'youtubeVideoId' => $youtubeVideoId,
                    'cached' => true,
                    'available' => true,
                    ...(is_int($resolvedDuration) ? ['durationSeconds' => $resolvedDuration] : []),
                    'status' => $status['status'],
                    'audioReady' => $status['audioReady'],
                    'chunk0Ready' => $status['chunk0Ready'],
                ];
            } finally {
                $this->clearRunning($youtubeVideoId);
                $lock->release();
            }
        } catch (Throwable $exception) {
            $this->clearRunning($youtubeVideoId);
            Log::info('backend.audio_prefetch_skipped', [
                'youtube_video_id' => $youtubeVideoId,
                'exception' => $exception::class,
            ]);

            return [
                'youtubeVideoId' => $youtubeVideoId,
                'cached' => false,
                'available' => false,
                'status' => 'idle',
                'audioReady' => false,
                'chunk0Ready' => false,
            ];
        }
    }

    /**
     * Copy a valid prefetched local audio file into a run's workspace so
     * generation avoids re-downloading. Returns null when missing, expired, or invalid.
     */
    public function copyPrefetchedAudio(string $youtubeVideoId, string $workDirectory): ?TemporaryAudioFile
    {
        if (! $this->isEnabled() || ! $this->isSafeVideoId($youtubeVideoId)) {
            return null;
        }

        $cached = $this->get($youtubeVideoId);
        $audioMeta = is_array($cached['audio'] ?? null) ? $cached['audio'] : null;

        if ($audioMeta === null) {
            return null;
        }

        $sourcePath = $audioMeta['path'] ?? null;
        $durationSeconds = $audioMeta['durationSeconds'] ?? null;
        $mimeType = $audioMeta['mimeType'] ?? null;

        if (! is_string($sourcePath) || $sourcePath === '' || ! is_int($durationSeconds) || $durationSeconds < 1 || ! is_string($mimeType) || $mimeType === '') {
            $this->clearLocalAudioFromCache($youtubeVideoId);

            return null;
        }

        $videoDir = $this->prefetchVideoDirectory($youtubeVideoId);
        $meta = $this->readDirectoryMeta($videoDir);
        if ($meta !== null && $this->currentTimestamp() >= $meta['expiresAt']) {
            $this->deleteVideoDirectory($videoDir);
            $this->clearLocalAudioFromCache($youtubeVideoId);

            return null;
        }

        $realRoot = realpath($this->prefetchRootDirectory());
        $realSource = realpath($sourcePath);

        if (
            $realRoot === false
            || $realSource === false
            || ! File::isFile($realSource)
            || ! Str::startsWith($realSource, $realRoot.DIRECTORY_SEPARATOR)
            || File::size($realSource) < 1
        ) {
            $this->clearLocalAudioFromCache($youtubeVideoId);
            Log::info('backend.audio_prefetch_file_missing', [
                'youtube_video_id' => $youtubeVideoId,
            ]);

            return null;
        }

        $this->touchAudioAccess($youtubeVideoId);
        File::ensureDirectoryExists($workDirectory, 0700);
        $destinationPath = rtrim($workDirectory, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR.basename($realSource);

        try {
            if (File::exists($destinationPath)) {
                File::delete($destinationPath);
            }

            $linkedOrCopied = @link($realSource, $destinationPath) || File::copy($realSource, $destinationPath);
            if (! $linkedOrCopied || ! File::isFile($destinationPath)) {
                File::delete($destinationPath);

                return null;
            }

            $sizeBytes = File::size($destinationPath);
            if ($sizeBytes < 1) {
                File::delete($destinationPath);

                return null;
            }

            return new TemporaryAudioFile(
                path: $destinationPath,
                directory: $workDirectory,
                durationSeconds: $durationSeconds,
                sizeBytes: $sizeBytes,
                mimeType: $mimeType,
            );
        } catch (Throwable) {
            File::delete($destinationPath);

            return null;
        }
    }

    /**
     * Return the prefetched chunk-0 payload when provider, model, auto language,
     * and exact chunk-0 audio bounds match.
     *
     * @return array<string, mixed>|null
     */
    public function matchingPrefetchedChunk0(
        string $youtubeVideoId,
        string $model,
        float $audioStartSeconds,
        ?float $audioEndSeconds,
    ): ?array {
        if (! $this->isEnabled() || ! $this->isSafeVideoId($youtubeVideoId)) {
            return null;
        }

        $cached = $this->get($youtubeVideoId);
        $chunk0 = is_array($cached['chunk0'] ?? null) ? $cached['chunk0'] : null;

        if ($chunk0 === null) {
            return null;
        }

        if (
            ! CohereLanguageSupport::isCohereProvider(is_string($chunk0['provider'] ?? null) ? $chunk0['provider'] : null)
            || ($chunk0['model'] ?? null) !== $model
            || ($chunk0['sourceLanguage'] ?? null) !== 'auto'
            || ! is_array($chunk0['payload'] ?? null)
        ) {
            return null;
        }

        $cachedStart = $chunk0['audioStart'] ?? null;
        if (! is_numeric($cachedStart) || abs((float) $cachedStart - $audioStartSeconds) > 0.0001) {
            return null;
        }

        $cachedEnd = $chunk0['audioEnd'] ?? null;
        if ($audioEndSeconds === null) {
            if ($cachedEnd !== null) {
                return null;
            }
        } elseif (! is_numeric($cachedEnd) || abs((float) $cachedEnd - $audioEndSeconds) > 0.0001) {
            return null;
        }

        return $chunk0['payload'];
    }

    /**
     * Remove expired prefetched audio directories and evict least-recently-used
     * entries above max_audio_files.
     */
    public function pruneAudioCache(?string $preserveVideoId = null): void
    {
        $root = $this->prefetchRootDirectory();
        if (! File::isDirectory($root)) {
            return;
        }

        $now = $this->currentTimestamp();
        $ttlSeconds = $this->ttlSeconds();
        $active = [];

        foreach (File::directories($root) as $dir) {
            $videoId = basename($dir);
            $meta = $this->readDirectoryMeta($dir);
            $mtime = (float) (@filemtime($dir) ?: $now);
            $expiresAt = $meta['expiresAt'] ?? ($mtime + $ttlSeconds);
            $lastAccessedAt = $meta['lastAccessedAt'] ?? $mtime;
            $order = $meta['order'] ?? 0;

            if ($videoId !== $preserveVideoId && $now >= $expiresAt) {
                $this->deleteVideoDirectory($dir);
                if ($this->isSafeVideoId($videoId)) {
                    $this->clearLocalAudioFromCache($videoId);
                }

                continue;
            }

            $active[] = [
                'videoId' => $videoId,
                'dir' => $dir,
                'lastAccessedAt' => $lastAccessedAt,
                'order' => $order,
            ];
        }

        $maxFiles = $this->maxAudioFiles();
        if (count($active) <= $maxFiles) {
            return;
        }

        usort($active, static function (array $a, array $b): int {
            $timeCompare = $a['lastAccessedAt'] <=> $b['lastAccessedAt'];

            return $timeCompare !== 0 ? $timeCompare : ($a['order'] <=> $b['order']);
        });

        $toEvict = count($active) - $maxFiles;
        foreach ($active as $candidate) {
            if ($toEvict <= 0) {
                break;
            }
            if ($candidate['videoId'] === $preserveVideoId) {
                continue;
            }

            $this->deleteVideoDirectory($candidate['dir']);
            if ($this->isSafeVideoId($candidate['videoId'])) {
                $this->clearLocalAudioFromCache($candidate['videoId']);
            }
            $toEvict--;
        }
    }

    /**
     * @param  array<string, mixed>  $entry
     * @return array<string, mixed>
     */
    private function warmLocalArtifacts(
        string $youtubeVideoId,
        string $youtubeUrl,
        string $sourceLanguage,
        array $entry,
    ): array {
        if (! $this->isLocalAudioEnabled()) {
            return $entry;
        }

        if ($this->hasRunningSubtitleJob()) {
            Log::info('backend.audio_prefetch_local_skipped', [
                'youtube_video_id' => $youtubeVideoId,
                'reason' => 'active_job_running',
            ]);

            return $entry;
        }

        $plan = $this->resolvePrefetchPlan($sourceLanguage);
        if (! $plan['audioEligible']) {
            return $entry;
        }

        $cohereConfig = $plan['cohere'];

        $this->markRunning($youtubeVideoId);

        $videoDir = $this->prefetchVideoDirectory($youtubeVideoId);

        try {
            $this->pruneAudioCache($youtubeVideoId);
            $this->deleteVideoDirectory($videoDir);
            File::ensureDirectoryExists($videoDir, 0700);

            $audio = app(YouTubeAudioSource::class)->acquire(
                youtubeUrl: $youtubeUrl,
                workDirectory: $videoDir,
                videoId: $youtubeVideoId,
            );

            $this->writeDirectoryMeta($videoDir, $youtubeVideoId, $audio->path);
            $this->pruneAudioCache($youtubeVideoId);

            $entry['durationSeconds'] = $audio->durationSeconds;
            $entry['audio'] = [
                'path' => $audio->path,
                'directory' => $audio->directory,
                'durationSeconds' => $audio->durationSeconds,
                'sizeBytes' => $audio->sizeBytes,
                'mimeType' => $audio->mimeType,
            ];
            $this->put($youtubeVideoId, $entry);
        } catch (Throwable $exception) {
            $this->deleteVideoDirectory($videoDir);
            Log::info('backend.audio_prefetch_local_failed', [
                'youtube_video_id' => $youtubeVideoId,
                'stage' => 'audio',
                'exception' => $exception::class,
            ]);

            return $entry;
        }

        if ($cohereConfig === null || ! $this->isLocalChunk0Enabled()) {
            return $entry;
        }

        if ($this->hasRunningSubtitleJob()) {
            Log::info('backend.audio_prefetch_local_skipped', [
                'youtube_video_id' => $youtubeVideoId,
                'reason' => 'active_job_running_before_chunk0',
            ]);

            return $entry;
        }

        try {
            /** @var CohereLocalTranscriptionService $cohere */
            $cohere = $cohereConfig['provider'];
            $model = $cohereConfig['model'];

            $chunkPlan = app(ScribeAudioChunker::class)->plan($audio->durationSeconds, $cohere->providerId());
            $chunk0Bounds = $chunkPlan === []
                ? ['audioStart' => 0.0, 'nominalStart' => 0.0, 'nominalEnd' => null, 'audioEnd' => null]
                : $chunkPlan[0];

            $payload = $cohere->transcribeChunk(
                audio: $audio,
                sourceLanguage: 'auto',
                job: null,
                startSeconds: (float) $chunk0Bounds['audioStart'],
                endSeconds: $chunk0Bounds['audioEnd'] !== null ? (float) $chunk0Bounds['audioEnd'] : null,
            );

            $entry['chunk0'] = [
                'provider' => $cohere->providerId(),
                'model' => $model,
                'sourceLanguage' => 'auto',
                'audioStart' => (float) $chunk0Bounds['audioStart'],
                'audioEnd' => $chunk0Bounds['audioEnd'] !== null ? (float) $chunk0Bounds['audioEnd'] : null,
                'nominalStart' => (float) $chunk0Bounds['nominalStart'],
                'nominalEnd' => $chunk0Bounds['nominalEnd'] !== null ? (float) $chunk0Bounds['nominalEnd'] : null,
                'payload' => $payload,
                'transcribedAt' => now()->toISOString(),
            ];
            $this->put($youtubeVideoId, $entry);
        } catch (Throwable $exception) {
            Log::info('backend.audio_prefetch_local_failed', [
                'youtube_video_id' => $youtubeVideoId,
                'stage' => 'chunk0',
                'exception' => $exception::class,
            ]);
        }

        return $entry;
    }

    private function isAudioPrefetchProviderConfigured(string $sourceLanguage): bool
    {
        $settings = app(InstanceSettings::class);
        $settings->apply();
        $activeProvider = $settings->transcriptionProvider();

        if (CohereLanguageSupport::isCohereProvider($activeProvider)) {
            return CohereLanguageSupport::supports($sourceLanguage);
        }

        return $this->isNonCohereProviderConfigured($settings, $activeProvider);
    }

    /**
     * @return array{audioEligible: bool, cohere: array{provider: CohereLocalTranscriptionService, model: string}|null}
     */
    private function resolvePrefetchPlan(string $sourceLanguage): array
    {
        $settings = app(InstanceSettings::class);
        $settings->apply();
        $activeProvider = $settings->transcriptionProvider();

        if (CohereLanguageSupport::isCohereProvider($activeProvider)) {
            $cohere = $this->resolveEligibleCohereConfig($sourceLanguage, $activeProvider);

            return [
                'audioEligible' => $cohere !== null,
                'cohere' => $cohere,
            ];
        }

        return [
            'audioEligible' => $this->isNonCohereProviderConfigured($settings, $activeProvider),
            'cohere' => null,
        ];
    }

    private function isNonCohereProviderConfigured(InstanceSettings $settings, string $provider): bool
    {
        try {
            $settings->requireProviderKey($provider);

            return true;
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * Strictly verify local-only Cohere eligibility ($0 API cost).
     *
     * @return array{provider: CohereLocalTranscriptionService, model: string}|null
     */
    private function resolveEligibleCohereConfig(string $sourceLanguage, string $activeProvider): ?array
    {
        if (! CohereLanguageSupport::supports($sourceLanguage) || ! CohereLanguageSupport::isCohereProvider($activeProvider)) {
            return null;
        }

        $cohere = app(CohereLocalTranscriptionService::class)->forProvider($activeProvider);
        $health = $cohere->healthSummary();

        if (($health['configured'] ?? false) !== true) {
            return null;
        }

        return [
            'provider' => $cohere,
            'model' => $cohere->defaultModel(),
        ];
    }

    private function hasRunningSubtitleJob(): bool
    {
        return SubtitleJob::query()
            ->where('status', 'running')
            ->exists();
    }

    private function clearLocalAudioFromCache(string $youtubeVideoId): void
    {
        $cached = $this->get($youtubeVideoId);
        if ($cached === null || (! array_key_exists('audio', $cached) && ! array_key_exists('chunk0', $cached))) {
            return;
        }

        unset($cached['audio'], $cached['chunk0']);
        $this->put($youtubeVideoId, $cached);
    }

    private function writeDirectoryMeta(string $videoDir, string $youtubeVideoId, string $audioPath): void
    {
        $now = $this->currentTimestamp();
        $meta = [
            'youtubeVideoId' => $youtubeVideoId,
            'audioPath' => $audioPath,
            'createdAt' => $now,
            'lastAccessedAt' => $now,
            'expiresAt' => $now + $this->ttlSeconds(),
            'order' => hrtime(true),
        ];

        try {
            File::put($videoDir.DIRECTORY_SEPARATOR.self::META_FILENAME, json_encode($meta, JSON_THROW_ON_ERROR));
        } catch (Throwable) {
            // Best-effort metadata persistence.
        }
    }

    private function touchAudioAccess(string $youtubeVideoId): void
    {
        $videoDir = $this->prefetchVideoDirectory($youtubeVideoId);
        if (! File::isDirectory($videoDir)) {
            return;
        }

        $meta = $this->readDirectoryMeta($videoDir);
        if ($meta === null) {
            return;
        }

        $meta['lastAccessedAt'] = $this->currentTimestamp();
        $meta['order'] = hrtime(true);

        try {
            File::put($videoDir.DIRECTORY_SEPARATOR.self::META_FILENAME, json_encode($meta, JSON_THROW_ON_ERROR));
        } catch (Throwable) {
            // Best-effort access touch.
        }
    }

    /**
     * @return array{youtubeVideoId?: string, audioPath?: string, createdAt: float, lastAccessedAt: float, expiresAt: float, order: int}|null
     */
    private function readDirectoryMeta(string $videoDir): ?array
    {
        $metaPath = $videoDir.DIRECTORY_SEPARATOR.self::META_FILENAME;
        if (! File::isFile($metaPath)) {
            return null;
        }

        try {
            $decoded = json_decode((string) File::get($metaPath), associative: true, flags: JSON_THROW_ON_ERROR);
            if (! is_array($decoded) || ! is_numeric($decoded['expiresAt'] ?? null) || ! is_numeric($decoded['lastAccessedAt'] ?? null)) {
                return null;
            }

            return [
                'youtubeVideoId' => is_string($decoded['youtubeVideoId'] ?? null) ? $decoded['youtubeVideoId'] : basename($videoDir),
                'audioPath' => is_string($decoded['audioPath'] ?? null) ? $decoded['audioPath'] : '',
                'createdAt' => is_numeric($decoded['createdAt'] ?? null) ? (float) $decoded['createdAt'] : (float) $decoded['lastAccessedAt'],
                'lastAccessedAt' => (float) $decoded['lastAccessedAt'],
                'expiresAt' => (float) $decoded['expiresAt'],
                'order' => is_int($decoded['order'] ?? null) ? $decoded['order'] : 0,
            ];
        } catch (Throwable) {
            return null;
        }
    }

    private function deleteVideoDirectory(string $videoDir): void
    {
        try {
            if (File::isDirectory($videoDir)) {
                File::deleteDirectory($videoDir);
            }
        } catch (Throwable) {
            // Best-effort cleanup.
        }
    }

    private function currentTimestamp(): float
    {
        return (float) now()->format('U.u');
    }

    private function isSafeVideoId(string $youtubeVideoId): bool
    {
        return preg_match('/^[A-Za-z0-9_-]{1,64}$/', $youtubeVideoId) === 1;
    }

    private function cacheKey(string $youtubeVideoId): string
    {
        return 'subtitle-prefetch:'.$youtubeVideoId;
    }

    private function lockKey(string $youtubeVideoId): string
    {
        return 'subtitle-prefetch-lock:'.$youtubeVideoId;
    }

    private function runningKey(string $youtubeVideoId): string
    {
        return 'subtitle-prefetch-running:'.$youtubeVideoId;
    }
}
