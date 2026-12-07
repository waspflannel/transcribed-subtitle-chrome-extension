<?php

namespace App\Jobs;

use App\Services\Audio\AudioPrefetchService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class PrefetchSubtitleAudioJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 30;

    public function __construct(
        public readonly string $youtubeVideoId,
        public readonly string $youtubeUrl,
    ) {}

    public function handle(AudioPrefetchService $prefetch): void
    {
        $prefetch->prefetch($this->youtubeVideoId, $this->youtubeUrl);
    }
}
