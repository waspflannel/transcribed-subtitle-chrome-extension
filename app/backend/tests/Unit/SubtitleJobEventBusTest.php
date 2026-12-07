<?php

namespace Tests\Unit;

use App\Services\Subtitles\SubtitleJobEventBus;
use Illuminate\Support\Facades\Config;
use Tests\TestCase;

class SubtitleJobEventBusTest extends TestCase
{
    public function test_stream_updates_emits_initial_terminal_payload_without_sleeping(): void
    {
        Config::set('subtitles.streaming.sse_redis_pubsub', false);
        $bus = new SubtitleJobEventBus;

        $events = iterator_to_array($bus->streamUpdates('job-1', static fn (): array => [
            'jobId' => 'job-1',
            'status' => 'completed',
        ]));

        $this->assertCount(1, $events);
        $this->assertSame('completed', json_decode($events[0], true, flags: JSON_THROW_ON_ERROR)['status']);
    }

    public function test_stream_updates_deduplicates_identical_snapshots_and_stops_on_terminal(): void
    {
        Config::set('subtitles.streaming.sse_redis_pubsub', false);
        $bus = new SubtitleJobEventBus;
        $calls = 0;

        $events = iterator_to_array($bus->streamUpdates('job-2', static function () use (&$calls): array {
            $calls++;

            return match ($calls) {
                1 => ['jobId' => 'job-2', 'status' => 'running', 'progressPercent' => 10],
                2 => ['jobId' => 'job-2', 'status' => 'running', 'progressPercent' => 10],
                default => ['jobId' => 'job-2', 'status' => 'completed', 'progressPercent' => 100],
            };
        }, maxSeconds: 5));

        $this->assertCount(2, $events);
        $this->assertSame(10, json_decode($events[0], true, flags: JSON_THROW_ON_ERROR)['progressPercent']);
        $this->assertSame(100, json_decode($events[1], true, flags: JSON_THROW_ON_ERROR)['progressPercent']);
    }
}
