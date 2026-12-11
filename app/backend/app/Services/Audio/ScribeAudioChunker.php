<?php

namespace App\Services\Audio;

use App\Exceptions\SubtitleProcessingException;
use App\Services\Transcription\CohereLanguageSupport;
use App\Support\ChildProcessEnvironment;
use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Throwable;

/**
 * Splits source or Scribe-prepared audio into a short opening chunk and bounded later chunks with symmetric
 * overlap so long videos can be transcribed in parallel. Every chunk hears
 * `overlap_seconds` past each nominal boundary on both sides, so a word cut
 * by one chunk edge is heard whole by its neighbour; the merger keeps each
 * word from exactly one chunk by timestamp midpoint.
 */
class ScribeAudioChunker
{
    /**
     * Chunk boundaries for the given duration, or an empty list when the
     * audio is too short to benefit from chunking.
     *
     * @return array<int, array{nominalStart: float, nominalEnd: float, audioStart: float, audioEnd: float}>
     */
    public function plan(int $durationSeconds, ?string $provider = null): array
    {
        $isCohere = CohereLanguageSupport::isCohereProvider($provider);
        $prefix = $isCohere ? 'subtitles.cohere.chunking' : 'subtitles.transcription.chunking';
        $minAudioSeconds = (int) config($prefix.'.min_audio_seconds', 45);
        $targetSeconds = max($isCohere ? 6 : 10, (int) config($prefix.'.target_seconds', 20));
        $overlapSeconds = max(0.0, (float) config($prefix.'.overlap_seconds', 2.0));
        $maxChunks = (int) config($prefix.'.max_chunks', 0);

        if ($minAudioSeconds <= 0 || $durationSeconds < $minAudioSeconds) {
            return [];
        }

        $firstSeconds = max(0, (int) config($prefix.'.first_seconds', 15));
        $firstSeconds = min($firstSeconds, $targetSeconds, $durationSeconds / 2);
        $secondSeconds = $firstSeconds > 0 && ($maxChunks === 0 || $maxChunks > 2)
            ? min(max(0, (int) config($prefix.'.second_seconds', 20)), $targetSeconds, ($durationSeconds - $firstSeconds) / 2)
            : 0;
        $openingCount = (int) ($firstSeconds > 0) + (int) ($secondSeconds > 0);
        $rawChunkCount = $firstSeconds > 0
            ? $openingCount + (int) ceil(($durationSeconds - $firstSeconds - $secondSeconds) / $targetSeconds)
            : (int) ceil($durationSeconds / $targetSeconds);
        $chunkCount = $maxChunks > 0 ? min($maxChunks, $rawChunkCount) : $rawChunkCount;

        if ($chunkCount < 2) {
            return [];
        }

        $chunkLength = $firstSeconds > 0
            ? ($durationSeconds - $firstSeconds - $secondSeconds) / ($chunkCount - $openingCount)
            : (float) $durationSeconds / $chunkCount;
        $plan = [];

        for ($index = 0; $index < $chunkCount; $index++) {
            $nominalStart = $index === 0 ? 0.0 : (float) $plan[$index - 1]['nominalEnd'];
            $length = $index === 0 && $firstSeconds > 0 ? $firstSeconds : $chunkLength;
            if ($index === 1 && $secondSeconds > 0) {
                $length = $secondSeconds;
            }
            $nominalEnd = $index === $chunkCount - 1 ? (float) $durationSeconds : $nominalStart + $length;

            $plan[] = [
                'nominalStart' => $nominalStart,
                'nominalEnd' => $nominalEnd,
                'audioStart' => max(0.0, $nominalStart - $overlapSeconds),
                'audioEnd' => min((float) $durationSeconds, $nominalEnd + $overlapSeconds),
            ];
        }

        return $plan;
    }

    /**
     * Order chunks so the slice covering the viewer's current playhead starts
     * first, followed by forward slices, wrapping to earlier slices last while
     * preserving chronological keys/indices for transcript merging.
     *
     * @template TChunk
     *
     * @param  array<int, TChunk>  $chunks
     * @param  callable(TChunk): float  $startAccessor
     * @param  callable(TChunk): ?float  $endAccessor
     * @return array<int, TChunk>
     */
    public function orderChunksForPlayhead(
        array $chunks,
        ?int $playheadSeconds,
        ?callable $startAccessor = null,
        ?callable $endAccessor = null,
    ): array {
        if ($chunks === [] || $playheadSeconds === null || $playheadSeconds <= 0) {
            return $chunks;
        }

        $startOf = $startAccessor ?? static fn (mixed $chunk): float => (float) ($chunk['nominalStart'] ?? $chunk['nominalStartSeconds'] ?? 0.0);
        $endOf = $endAccessor ?? static fn (mixed $chunk): ?float => isset($chunk['nominalEnd'])
            ? (float) $chunk['nominalEnd']
            : (isset($chunk['nominalEndSeconds']) ? (float) $chunk['nominalEndSeconds'] : null);

        $keys = array_keys($chunks);
        $targetPosition = 0;

        foreach ($keys as $position => $key) {
            $chunk = $chunks[$key];
            $start = $startOf($chunk);
            $end = $endOf($chunk);

            if ($playheadSeconds >= $start && ($end === null || $playheadSeconds < $end)) {
                $targetPosition = $position;
                break;
            }
        }

        if ($targetPosition === 0) {
            return $chunks;
        }

        $ordered = [];
        foreach (array_slice($keys, $targetPosition) as $key) {
            $ordered[$key] = $chunks[$key];
        }
        foreach (array_slice($keys, 0, $targetPosition) as $key) {
            $ordered[$key] = $chunks[$key];
        }

        return $ordered;
    }

    /**
     * Extract one slice inside its transcription job so the opening upload
     * does not wait for later slices. The run owns the shared workspace.
     */
    public function extractChunk(TemporaryAudioFile $audio, int $index, float $startSeconds, float $endSeconds): TemporaryAudioFile
    {
        $duration = $endSeconds - $startSeconds;

        if ($this->shouldStreamCopyM4a($audio)) {
            $m4aChunkPath = $this->chunkPath($audio->directory, $index, true);
            $m4aCommand = [
                $this->ffmpegBinary(),
                '-hide_banner',
                '-nostdin',
                '-y',
                '-ss',
                $this->formatSeconds($startSeconds),
                '-t',
                $this->formatSeconds($duration),
                '-i',
                $audio->path,
                '-vn',
                '-c:a',
                'copy',
                '-avoid_negative_ts',
                'make_zero',
                $m4aChunkPath,
            ];

            if ($this->tryRunFfmpeg($m4aCommand, $duration, $audio->directory)
                && File::isFile($m4aChunkPath)
                && ($m4aSize = File::size($m4aChunkPath)) >= 1) {
                return new TemporaryAudioFile(
                    path: $m4aChunkPath,
                    directory: $audio->directory,
                    durationSeconds: (int) round($duration),
                    sizeBytes: $m4aSize,
                    mimeType: 'audio/mp4',
                );
            }

            File::delete($m4aChunkPath);
        }

        $flacChunkPath = $this->chunkPath($audio->directory, $index, false);
        $flacCommand = [
            $this->ffmpegBinary(),
            '-hide_banner',
            '-nostdin',
            '-y',
            '-ss',
            $this->formatSeconds($startSeconds),
            '-t',
            $this->formatSeconds($duration),
            '-i',
            $audio->path,
            '-vn',
            '-ac',
            '1',
            '-ar',
            '16000',
            '-c:a',
            'flac',
            $flacChunkPath,
        ];
        $this->runFfmpeg($flacCommand, $index, $duration, $audio->directory);

        if (! File::isFile($flacChunkPath) || ($flacSize = File::size($flacChunkPath)) < 1) {
            throw $this->failure('Transcription audio chunk is empty.', [
                'reason' => 'empty_chunk',
                'chunk_index' => $index,
            ]);
        }

        return new TemporaryAudioFile(
            path: $flacChunkPath,
            directory: $audio->directory,
            durationSeconds: (int) round($duration),
            sizeBytes: $flacSize,
            mimeType: 'audio/flac',
        );
    }

    /**
     * Extract multiple bounded audio slices in a single FFmpeg pass, falling
     * back to per-slice extraction for any missing or empty output.
     *
     * @param  list<array{chunkIndex: int, startSeconds?: float, endSeconds?: float, audioStartSeconds?: float, audioEndSeconds?: float}>  $slices
     * @return array<int, TemporaryAudioFile>
     */
    public function extractChunksBatch(TemporaryAudioFile $audio, array $slices): array
    {
        if ($slices === []) {
            return [];
        }

        $streamCopyM4a = $this->shouldStreamCopyM4a($audio);
        $command = [
            $this->ffmpegBinary(),
            '-hide_banner',
            '-nostdin',
            '-y',
            '-i',
            $audio->path,
        ];
        $normalizedSlices = [];
        $totalSeconds = 0.0;

        foreach ($slices as $slice) {
            $chunkIndex = (int) $slice['chunkIndex'];
            $startSeconds = (float) ($slice['startSeconds'] ?? $slice['audioStartSeconds'] ?? 0.0);
            $endSeconds = (float) ($slice['endSeconds'] ?? $slice['audioEndSeconds'] ?? $audio->durationSeconds);
            $duration = $endSeconds - $startSeconds;
            $chunkPath = $this->chunkPath($audio->directory, $chunkIndex, $streamCopyM4a);

            $normalizedSlices[] = [
                'chunkIndex' => $chunkIndex,
                'startSeconds' => $startSeconds,
                'endSeconds' => $endSeconds,
                'duration' => $duration,
                'path' => $chunkPath,
            ];

            if ($duration <= 0) {
                continue;
            }

            $totalSeconds += $duration;
            File::delete($chunkPath);

            if ($streamCopyM4a) {
                array_push(
                    $command,
                    '-ss',
                    $this->formatSeconds($startSeconds),
                    '-t',
                    $this->formatSeconds($duration),
                    '-vn',
                    '-c:a',
                    'copy',
                    '-avoid_negative_ts',
                    'make_zero',
                    $chunkPath,
                );
            } else {
                array_push(
                    $command,
                    '-ss',
                    $this->formatSeconds($startSeconds),
                    '-t',
                    $this->formatSeconds($duration),
                    '-vn',
                    '-ac',
                    '1',
                    '-ar',
                    '16000',
                    '-c:a',
                    'flac',
                    $chunkPath,
                );
            }
        }

        if (count($command) > 6) {
            $this->tryRunFfmpeg($command, max(1.0, $totalSeconds), $audio->directory);
        }

        $results = [];
        foreach ($normalizedSlices as $item) {
            $chunkPath = $item['path'];
            if ($item['duration'] > 0 && File::isFile($chunkPath) && ($sizeBytes = File::size($chunkPath)) >= 1) {
                $results[$item['chunkIndex']] = new TemporaryAudioFile(
                    path: $chunkPath,
                    directory: $audio->directory,
                    durationSeconds: (int) round($item['duration']),
                    sizeBytes: $sizeBytes,
                    mimeType: $streamCopyM4a ? 'audio/mp4' : 'audio/flac',
                );

                continue;
            }

            File::delete($chunkPath);
            $results[$item['chunkIndex']] = $this->extractChunk(
                $audio,
                $item['chunkIndex'],
                $item['startSeconds'],
                $item['endSeconds'],
            );
        }

        return $results;
    }

    private function shouldStreamCopyM4a(TemporaryAudioFile $audio): bool
    {
        return $audio->mimeType === 'audio/mp4'
            && (bool) config('subtitles.audio_preparation.stream_copy_m4a_chunks', true);
    }

    private function chunkPath(string $directory, int $index, bool $streamCopyM4a): string
    {
        return $directory.DIRECTORY_SEPARATOR.sprintf(
            $streamCopyM4a ? 'transcribe-chunk-%03d.m4a' : 'transcribe-chunk-%03d.flac',
            $index,
        );
    }

    /**
     * @param  array<int, string>  $command
     */
    private function tryRunFfmpeg(array $command, float $chunkSeconds, string $workDirectory): bool
    {
        $timeoutSeconds = self::extractionTimeoutSeconds($chunkSeconds);

        try {
            $result = Process::timeout($timeoutSeconds)
                ->env(ChildProcessEnvironment::isolated($workDirectory.DIRECTORY_SEPARATOR.'process-temp'))
                ->run($command);

            return $result->successful();
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * @param  array<int, string>  $command
     */
    private function runFfmpeg(array $command, int $chunkIndex, float $chunkSeconds, string $workDirectory): void
    {
        // ffmpeg runs far faster than 10x real time; scale so long chunks are not cut off.
        $timeoutSeconds = self::extractionTimeoutSeconds($chunkSeconds);

        try {
            $result = Process::timeout($timeoutSeconds)
                ->env(ChildProcessEnvironment::isolated($workDirectory.DIRECTORY_SEPARATOR.'process-temp'))
                ->run($command);
        } catch (Throwable $exception) {
            throw $this->failure('Transcription audio chunking could not run.', [
                'reason' => 'process_exception',
                'chunk_index' => $chunkIndex,
                'exception' => $exception::class,
            ], $exception);
        }

        if ($result->failed()) {
            $this->throwFfmpegFailure($result, $chunkIndex);
        }
    }

    private function throwFfmpegFailure(ProcessResult $result, int $chunkIndex): never
    {
        throw $this->failure('Transcription audio chunking failed.', [
            'reason' => 'ffmpeg_failure',
            'chunk_index' => $chunkIndex,
            'exit_code' => $result->exitCode(),
        ]);
    }

    private function formatSeconds(float $seconds): string
    {
        return number_format($seconds, 3, '.', '');
    }

    private function ffmpegBinary(): string
    {
        $binary = config('subtitles.audio_preparation.ffmpeg_binary', 'ffmpeg');

        if (! is_string($binary) || trim($binary) === '') {
            return 'ffmpeg';
        }

        return trim($binary);
    }

    public static function extractionTimeoutSeconds(float $chunkSeconds): int
    {
        return min(max(1, (int) config('subtitles.audio_preparation.ffmpeg_timeout_seconds', 600)),
            max(60, (int) ceil($chunkSeconds / 10)));
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function failure(string $message, array $context, ?Throwable $previous = null): SubtitleProcessingException
    {
        return SubtitleProcessingException::transcriptionFailed($message, [
            'adapter' => 'scribe-audio-chunker',
            ...$context,
        ], $previous);
    }
}
