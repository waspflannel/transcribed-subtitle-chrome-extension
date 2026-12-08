<?php

namespace App\Jobs;

use App\Exceptions\SubtitleProcessingException;
use App\Services\Audio\TemporaryAudioFile;
use App\Services\Subtitles\SubtitleGenerationPipeline;
use App\Services\Subtitles\SubtitleJobFailureHandler;
use App\Services\Subtitles\SubtitleQueue;
use Illuminate\Bus\Batchable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\SkipIfBatchCancelled;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Queue\SerializesModels;
use LogicException;
use RuntimeException;
use Throwable;

/**
 * Third generation stage (GPU-batched variant for direct-slice Cohere runs):
 * transcribes a bounded group of tail slices in one sidecar /v1/transcribe-batch
 * call, persists every per-chunk artifact, and advances progressive prefix analysis.
 */
class TranscribeSubtitleAudioChunkBatch implements ShouldQueue
{
    use Batchable;
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 0;

    public int $maxExceptions = 3;

    public int $timeout = 720;

    public readonly int $queuedAtMs;

    /**
     * @param  list<array{chunkIndex: int, audioStartSeconds: float, nominalStartSeconds: float, nominalEndSeconds: ?float, nextAudioStartSeconds: ?float, audioEndSeconds: float}>  $slices
     */
    public function __construct(
        public readonly int $subtitleJobId,
        public readonly int $chunkCount,
        public readonly string $runId,
        public readonly TemporaryAudioFile $chunkAudio,
        public readonly array $slices,
        ?int $queuedAtMs = null,
    ) {
        if ($slices === []) {
            throw new LogicException('Cannot create a transcription batch job with zero slices.');
        }

        $this->onConnection(SubtitleQueue::connection());
        $this->timeout = max(720, max(1, (int) config('subtitles.transcription.timeout_seconds', 600)) + 60);
        $retryAfter = (int) config('queue.connections.'.$this->connection.'.retry_after', 0);
        if (config('queue.connections.'.$this->connection.'.driver') !== 'sync'
            && ($this->timeout >= SubtitleQueue::workerTimeoutSeconds(SubtitleQueue::FAMILY_GENERATION)
                || $this->timeout + 30 >= $retryAfter)) {
            throw new LogicException('Transcription batch timeout must stay below the generation worker timeout and leave 30 seconds before queue retry_after.');
        }
        $this->queuedAtMs = $queuedAtMs ?? (int) floor(microtime(true) * 1000);
    }

    /**
     * @return array<int, object>
     */
    public function middleware(): array
    {
        $firstIndex = (int) ($this->slices[0]['chunkIndex'] ?? 0);

        return [
            (new WithoutOverlapping('subtitle-transcription-batch:'.$this->runId.':'.$firstIndex))
                ->releaseAfter(1)->expireAfter($this->timeout + 30),
            new SkipIfBatchCancelled,
        ];
    }

    /**
     * @return array<int, int>
     */
    public function backoff(): array
    {
        return [1, 3];
    }

    public function handle(SubtitleGenerationPipeline $pipeline): void
    {
        try {
            $pipeline->transcribeAudioChunkBatch(
                subtitleJobId: $this->subtitleJobId,
                runId: $this->runId,
                chunkCount: $this->chunkCount,
                chunkAudio: $this->chunkAudio,
                slices: $this->slices,
                queuedAtMs: $this->queuedAtMs,
            );
        } catch (Throwable $exception) {
            if ($this->job !== null && $exception instanceof SubtitleProcessingException
                && ($exception->context['reason'] ?? null) === 'provider_admission') {
                $this->release(max(1, (int) ($exception->context['retry_after_seconds'] ?? 10)));

                return;
            }
            if ($this->job === null || ($exception instanceof SubtitleProcessingException && $exception->isTransient())) {
                throw $exception;
            }
            $this->fail($exception);

            throw $exception;
        }
    }

    public function failed(?Throwable $exception): void
    {
        app(SubtitleJobFailureHandler::class)->failJob(
            $this->subtitleJobId,
            'transcribing',
            $exception ?? new RuntimeException('Subtitle transcription chunk batch job failed.'),
            $this->runId,
            ['chunk_indexes' => array_map(static fn (array $slice): int => (int) $slice['chunkIndex'], $this->slices)],
        );
    }
}
