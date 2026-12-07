<?php

namespace Tests\Unit;

use App\Jobs\TranscribeSubtitleAudioChunk;
use App\Services\Audio\ScribeAudioChunker;
use App\Services\Audio\TemporaryAudioFile;
use App\Services\Subtitles\SubtitleQueue;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;
use LogicException;
use Tests\TestCase;

class ScribeAudioChunkerTest extends TestCase
{
    public function test_transcription_reservation_covers_serial_extraction_and_provider_work(): void
    {
        config(['subtitles.queue.connection' => 'redis']);
        $audio = new TemporaryAudioFile('unused', 'unused', 36000, 1, 'audio/flac');
        foreach ([[null, 720], [4500, 1110], [6000, 1260]] as [$end, $expected]) {
            $job = new TranscribeSubtitleAudioChunk(1, 0, 1, 'run', $audio, 0, 0, null, audioEndSeconds: $end);
            $this->assertSame($expected, $job->timeout);
            $this->assertGreaterThan($job->timeout, SubtitleQueue::workerTimeoutSeconds(SubtitleQueue::FAMILY_GENERATION));
            $this->assertGreaterThan($job->timeout, $job->middleware()[0]->expiresAfter);
            $this->assertLessThan(config('queue.connections.redis.retry_after'), $job->middleware()[0]->expiresAfter);
        }
        config(['queue.connections.redis.retry_after' => 1260]);
        $this->expectException(LogicException::class);
        new TranscribeSubtitleAudioChunk(1, 0, 1, 'run', $audio, 0, 0, null, audioEndSeconds: 6000);
    }

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'subtitles.transcription.chunking.first_seconds' => 0,
            'subtitles.transcription.chunking.second_seconds' => 0,
            'subtitles.transcription.chunking.min_audio_seconds' => 240,
            'subtitles.transcription.chunking.target_seconds' => 120,
            'subtitles.transcription.chunking.overlap_seconds' => 2.0,
            'subtitles.audio_preparation.ffmpeg_binary' => 'ffmpeg-test',
        ]);
    }

    public function test_short_opening_chunk_stays_small_for_long_audio(): void
    {
        config(['subtitles.transcription.chunking.first_seconds' => 20]);
        $plan = $this->chunker()->plan(3600);
        $this->assertCount(31, $plan);
        $this->assertSame(20.0, $plan[0]['nominalEnd']);
        $this->assertSame(22.0, $plan[0]['audioEnd']);
        $this->assertSame(18.0, $plan[1]['audioStart']);
        $this->assertSame(3600.0, $plan[array_key_last($plan)]['nominalEnd']);
        foreach (array_slice($plan, 1) as $index => $chunk) {
            $this->assertSame($plan[$index]['nominalEnd'], $chunk['nominalStart']);
        }
    }

    public function test_short_videos_get_an_opening_chunk_without_exceeding_configured_limits(): void
    {
        config([
            'subtitles.transcription.chunking.first_seconds' => 20,
            'subtitles.transcription.chunking.min_audio_seconds' => 45,
            'subtitles.transcription.chunking.target_seconds' => 60,
        ]);
        $this->assertSame([], $this->chunker()->plan(44));
        $this->assertCount(2, $this->chunker()->plan(45));
        $this->assertSame(20.0, $this->chunker()->plan(45)[0]['nominalEnd']);
    }

    public function test_twenty_second_target_has_no_chunk_cap_and_keeps_opening_chunks(): void
    {
        config([
            'subtitles.transcription.chunking.first_seconds' => 15,
            'subtitles.transcription.chunking.second_seconds' => 20,
            'subtitles.transcription.chunking.min_audio_seconds' => 45,
            'subtitles.transcription.chunking.target_seconds' => 20,
        ]);
        $plan = $this->chunker()->plan(3600);
        $this->assertCount(181, $plan);
        $this->assertSame(15.0, $plan[0]['nominalEnd']);
        $this->assertSame(35.0, $plan[1]['nominalEnd']);
        $this->assertSame(3600.0, $plan[array_key_last($plan)]['nominalEnd']);
        foreach ($plan as $chunk) {
            $this->assertLessThanOrEqual(20, $chunk['nominalEnd'] - $chunk['nominalStart']);
        }
    }

    public function test_short_audio_is_not_chunked(): void
    {
        $this->assertSame([], $this->chunker()->plan(239));
    }

    public function test_short_second_chunk_extends_the_opening_without_gaps_or_exceeding_upload_limits(): void
    {
        config([
            'subtitles.transcription.chunking.first_seconds' => 15,
            'subtitles.transcription.chunking.second_seconds' => 20,
            'subtitles.transcription.chunking.min_audio_seconds' => 45,
            'subtitles.transcription.chunking.target_seconds' => 60,
        ]);
        foreach ([45, 245, 3600] as $duration) {
            $plan = $this->chunker()->plan($duration);
            $this->assertCount(2 + (int) ceil(($duration - 15 - ($duration === 45 ? 15 : 20)) / 60), $plan);
            $this->assertSame(15.0, $plan[0]['nominalEnd']);
            $this->assertSame($duration === 45 ? 30.0 : 35.0, $plan[1]['nominalEnd']);
            $this->assertSame(13.0, $plan[1]['audioStart']);
            $this->assertSame((float) $duration, $plan[array_key_last($plan)]['nominalEnd']);
            foreach ($plan as $index => $chunk) {
                $this->assertGreaterThan($chunk['nominalStart'], $chunk['nominalEnd']);
                if ($index > 0) {
                    $this->assertSame($plan[$index - 1]['nominalEnd'], $chunk['nominalStart']);
                }
            }
        }
    }

    public function test_plan_splits_audio_evenly_with_symmetric_overlap(): void
    {
        $plan = $this->chunker()->plan(300);

        $this->assertSame([
            ['nominalStart' => 0.0, 'nominalEnd' => 100.0, 'audioStart' => 0.0, 'audioEnd' => 102.0],
            ['nominalStart' => 100.0, 'nominalEnd' => 200.0, 'audioStart' => 98.0, 'audioEnd' => 202.0],
            ['nominalStart' => 200.0, 'nominalEnd' => 300.0, 'audioStart' => 198.0, 'audioEnd' => 300.0],
        ], $plan);
    }

    public function test_plan_keeps_target_chunk_length_for_very_long_audio(): void
    {
        $plan = $this->chunker()->plan(3600);

        $this->assertCount(30, $plan);
        $this->assertSame(120.0, $plan[0]['nominalEnd']);
        $this->assertSame(3600.0, $plan[array_key_last($plan)]['nominalEnd']);
    }

    public function test_split_extracts_one_flac_per_plan_entry(): void
    {
        $directory = storage_path('framework/testing/scribe-audio-chunker/'.(string) Str::uuid());
        File::ensureDirectoryExists($directory);
        $path = $directory.DIRECTORY_SEPARATOR.'scribe-ready.flac';
        File::put($path, 'prepared-flac');

        $audio = new TemporaryAudioFile(
            path: $path,
            directory: $directory,
            durationSeconds: 300,
            sizeBytes: File::size($path),
            mimeType: 'audio/flac',
        );

        Process::preventStrayProcesses();
        Process::fake(function (PendingProcess $process) {
            $command = $process->command;
            $this->assertIsArray($command);
            $this->assertLessThan(array_search('-i', $command, true), array_search('-ss', $command, true));
            File::put($command[array_key_last($command)], 'chunk-flac');

            return Process::result();
        });

        try {
            $chunker = $this->chunker();
            $chunks = [];
            foreach ($chunker->plan(300) as $index => $bounds) {
                $chunks[] = $chunker->extractChunk($audio, $index, $bounds['audioStart'], $bounds['audioEnd']);
            }

            $this->assertCount(3, $chunks);
            $this->assertSame([102, 104, 102], array_column($chunks, 'durationSeconds'));
            $this->assertSame('audio/flac', $chunks[0]->mimeType);

            Process::assertRan(function (PendingProcess $process) use ($path): bool {
                $command = $process->command;

                return is_array($command)
                    && $command[0] === 'ffmpeg-test'
                    && in_array('-ss', $command, true)
                    && in_array('98.000', $command, true)
                    && in_array('-t', $command, true)
                    && in_array('104.000', $command, true)
                    && in_array($path, $command, true);
            });
        } finally {
            File::deleteDirectory($directory);
        }
    }

    public function test_chunk_timeout_scales_with_length_and_secrets_stay_out_of_ffmpeg(): void
    {
        $directory = storage_path('framework/testing/scribe-audio-chunker/'.(string) Str::uuid());
        File::ensureDirectoryExists($directory);
        $path = $directory.DIRECTORY_SEPARATOR.'scribe-ready.flac';
        File::put($path, 'prepared-flac');
        $audio = new TemporaryAudioFile($path, $directory, 36000, File::size($path), 'audio/flac');
        $timeouts = [];
        Process::preventStrayProcesses();
        Process::fake(function (PendingProcess $process) use (&$timeouts, $directory) {
            $timeouts[] = $process->timeout;
            $this->assertFalse($process->environment['APP_KEY'] ?? false);
            $this->assertFalse($process->environment['OPENAI_API_KEY']);
            $this->assertSame($directory.DIRECTORY_SEPARATOR.'process-temp', $process->environment['TMPDIR']);
            File::put($process->command[array_key_last($process->command)], 'chunk-flac');

            return Process::result();
        });

        try {
            $this->chunker()->extractChunk($audio, 0, 0.0, 30.0);
            $this->chunker()->extractChunk($audio, 1, 30.0, 4530.0);
            config(['subtitles.audio_preparation.ffmpeg_timeout_seconds' => 300]);
            $this->chunker()->extractChunk($audio, 2, 4530.0, 10530.0);

            $this->assertSame([60, 450, 300], $timeouts);
        } finally {
            File::deleteDirectory($directory);
        }
    }

    private function chunker(): ScribeAudioChunker
    {
        return new ScribeAudioChunker;
    }

    public function test_raw_m4a_source_chunks_use_stream_copy_when_enabled(): void
    {
        config(['subtitles.audio_preparation.stream_copy_m4a_chunks' => true]);
        $directory = storage_path('framework/testing/scribe-audio-chunker/'.(string) Str::uuid());
        File::ensureDirectoryExists($directory);
        $path = $directory.DIRECTORY_SEPARATOR.'source.m4a';
        File::put($path, 'raw-source');
        $audio = new TemporaryAudioFile($path, $directory, 300, File::size($path), 'audio/mp4');
        Process::preventStrayProcesses();
        Process::fake(function (PendingProcess $process) use ($path) {
            $command = $process->command;
            $this->assertSame($path, $command[array_search('-i', $command, true) + 1]);
            $this->assertLessThan(array_search('-i', $command, true), array_search('-ss', $command, true));
            $this->assertSame('copy', $command[array_search('-c:a', $command, true) + 1]);
            $this->assertSame('make_zero', $command[array_search('-avoid_negative_ts', $command, true) + 1]);
            File::put($command[array_key_last($command)], 'chunk-m4a');

            return Process::result();
        });

        try {
            $chunks = [];
            foreach ($this->chunker()->plan(300) as $index => $bounds) {
                $chunks[] = $this->chunker()->extractChunk($audio, $index, $bounds['audioStart'], $bounds['audioEnd']);
            }

            $this->assertCount(3, $chunks);
            $this->assertSame([102, 104, 102], array_column($chunks, 'durationSeconds'));
            $this->assertSame('audio/mp4', $chunks[0]->mimeType);
            $this->assertFileDoesNotExist($directory.DIRECTORY_SEPARATOR.'scribe-ready.flac');
            Process::assertRanTimes(fn (): bool => true, 3);
        } finally {
            File::deleteDirectory($directory);
        }
    }

    public function test_raw_source_chunks_are_normalized_directly_to_mono_16khz_flac(): void
    {
        config(['subtitles.audio_preparation.stream_copy_m4a_chunks' => false]);
        $directory = storage_path('framework/testing/scribe-audio-chunker/'.(string) Str::uuid());
        File::ensureDirectoryExists($directory);
        $path = $directory.DIRECTORY_SEPARATOR.'source.m4a';
        File::put($path, 'raw-source');
        $audio = new TemporaryAudioFile($path, $directory, 300, File::size($path), 'audio/mp4');
        Process::preventStrayProcesses();
        Process::fake(function (PendingProcess $process) use ($path) {
            $command = $process->command;
            $this->assertSame($path, $command[array_search('-i', $command, true) + 1]);
            $this->assertLessThan(array_search('-i', $command, true), array_search('-ss', $command, true));
            $this->assertSame('1', $command[array_search('-ac', $command, true) + 1]);
            $this->assertSame('16000', $command[array_search('-ar', $command, true) + 1]);
            $this->assertSame('flac', $command[array_search('-c:a', $command, true) + 1]);
            File::put($command[array_key_last($command)], 'chunk-flac');

            return Process::result();
        });

        try {
            $chunks = [];
            foreach ($this->chunker()->plan(300) as $index => $bounds) {
                $chunks[] = $this->chunker()->extractChunk($audio, $index, $bounds['audioStart'], $bounds['audioEnd']);
            }

            $this->assertCount(3, $chunks);
            $this->assertSame([102, 104, 102], array_column($chunks, 'durationSeconds'));
            $this->assertFileDoesNotExist($directory.DIRECTORY_SEPARATOR.'scribe-ready.flac');
            Process::assertRanTimes(fn (): bool => true, 3);
        } finally {
            File::deleteDirectory($directory);
        }
    }
}
