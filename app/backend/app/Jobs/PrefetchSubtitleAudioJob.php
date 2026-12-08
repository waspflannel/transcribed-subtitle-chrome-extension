<?php

namespace App\Jobs;

use App\Services\Audio\AudioPrefetchService;
use App\Services\Subtitles\SubtitleQueue;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class PrefetchSubtitleAudioJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 180;

    public function __construct(
        public readonly string $youtubeVideoId,
        public readonly string $youtubeUrl,
    ) {
        $this->onConnection(SubtitleQueue::connection());
        $this->onQueue(SubtitleQueue::generationName());
    }

    public function handle(AudioPrefetchService $prefetch): void
    {
        $prefetch->prefetch($this->youtubeVideoId, $this->youtubeUrl);
    }

    public function failed(): void
    {
        app(AudioPrefetchService::class)->clearRunning($this->youtubeVideoId);
    }
}
