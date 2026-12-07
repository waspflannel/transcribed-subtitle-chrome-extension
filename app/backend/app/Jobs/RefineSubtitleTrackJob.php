<?php

namespace App\Jobs;

use App\Services\Subtitles\SubtitleRefinementPipeline;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

class RefineSubtitleTrackJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 2;

    public function __construct(
        public readonly int $subtitleJobId,
        public readonly string $refinementRunId,
    ) {}

    public function timeout(): int
    {
        return max(30, (int) config('subtitles.queue.batch_worker_timeout_seconds', 330));
    }

    public function handle(SubtitleRefinementPipeline $pipeline): void
    {
        $pipeline->refine($this->subtitleJobId, $this->refinementRunId);
    }

    public function failed(Throwable $exception): void
    {
        app(SubtitleRefinementPipeline::class)->markFailed($this->subtitleJobId, $this->refinementRunId);
    }
}
