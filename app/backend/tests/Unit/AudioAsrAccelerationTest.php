<?php

namespace Tests\Unit;

use App\Exceptions\SubtitleProcessingException;
use App\Services\Audio\AudioPrefetchService;
use App\Services\Audio\ScribeAudioChunker;
use App\Services\Audio\TemporaryAudioFile;
use App\Services\Audio\YouTubeAudioSource;
use App\Services\Transcription\CohereLanguageSupport;
use App\Services\Transcription\GeminiTranscribeService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;
use Mockery;
use Tests\TestCase;

class AudioAsrAccelerationTest extends TestCase
{
    use RefreshDatabase;

    private string $tempDir;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tempDir = storage_path('framework/testing/audio-asr-accel/'.(string) Str::uuid());
        File::ensureDirectoryExists($this->tempDir);

        config([
            'subtitles.youtube.temp_directory' => $this->tempDir,
            'subtitles.prefetch.enabled' => true,
            'subtitles.prefetch.local_audio_enabled' => true,
            'subtitles.prefetch.local_chunk0_enabled' => true,
            'subtitles.cohere.url' => 'http://127.0.0.1:8787',
            'subtitles.cohere.model' => 'cohere-transcribe-2.0-nano',
            'subtitles.audio_preparation.ffmpeg_binary' => 'ffmpeg-test',
        ]);

        Http::preventStrayRequests();
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->tempDir);

        parent::tearDown();
    }

    public function test_universal_audio_prefetch_warms_m4a_for_gemini_without_chunk0_and_warms_both_for_cohere(): void
    {
        $prefetch = app(AudioPrefetchService::class);

        // 1. Unconfigured gemini_transcribe skips local audio download.
        config([
            'subtitles.transcription.provider' => 'gemini_transcribe',
            'ai.providers.gemini_transcribe.key' => '',
            'ai.providers.gemini.key' => '',
        ]);

        $unconfiguredSource = Mockery::mock(YouTubeAudioSource::class);
        $unconfiguredSource->shouldReceive('extractValidatedMetadata')
            ->once()
            ->andReturn([['duration' => 45, 'ext' => 'm4a', 'vcodec' => 'none'], 45]);
        $unconfiguredSource->shouldNotReceive('acquire');
        $this->app->instance(YouTubeAudioSource::class, $unconfiguredSource);

        $unconfiguredResult = $prefetch->prefetch('gemUnconf01', 'https://www.youtube.com/watch?v=gemUnconf01');
        $this->assertFalse($unconfiguredResult['audioReady']);
        $this->assertFalse($unconfiguredResult['chunk0Ready']);
        $this->assertFalse($prefetch->needsLocalAudioUpgrade('gemUnconf01'));
        $this->assertFalse($prefetch->markQueuedIfLocalEligible('gemUnconf01'));

        // 2. Configured gemini_transcribe upgrades metadata-only entry with $0 local M4A audio, NEVER chunk0.
        config([
            'ai.providers.gemini_transcribe.key' => 'test-gemini-key',
        ]);

        $this->assertTrue($prefetch->needsLocalAudioUpgrade('gemUnconf01'));
        $this->assertTrue($prefetch->markQueuedIfLocalEligible('gemUnconf01'));

        $geminiSource = Mockery::mock(YouTubeAudioSource::class);
        $geminiSource->shouldNotReceive('extractValidatedMetadata');
        $geminiSource->shouldReceive('acquire')
            ->once()
            ->andReturnUsing(function (string $url, string $workDir): TemporaryAudioFile {
                File::ensureDirectoryExists($workDir);
                $path = $workDir.DIRECTORY_SEPARATOR.'direct-audio.m4a';
                File::put($path, 'gemini-prefetched-m4a');

                return new TemporaryAudioFile($path, $workDir, 45, strlen('gemini-prefetched-m4a'), 'audio/mp4');
            });
        $this->app->instance(YouTubeAudioSource::class, $geminiSource);

        $geminiResult = $prefetch->prefetch('gemUnconf01', 'https://www.youtube.com/watch?v=gemUnconf01');
        $this->assertTrue($geminiResult['audioReady']);
        $this->assertFalse($geminiResult['chunk0Ready']);

        $geminiCached = $prefetch->get('gemUnconf01');
        $this->assertIsArray($geminiCached['audio'] ?? null);
        $this->assertArrayNotHasKey('chunk0', $geminiCached ?? []);
        Http::assertNothingSent();

        // 3. Local Cohere prefetches BOTH local M4A audio and chunk0.
        config([
            'subtitles.transcription.provider' => 'cohere_local',
        ]);

        $cohereSource = Mockery::mock(YouTubeAudioSource::class);
        $cohereSource->shouldReceive('extractValidatedMetadata')
            ->once()
            ->andReturn([['duration' => 30, 'ext' => 'm4a', 'vcodec' => 'none'], 30]);
        $cohereSource->shouldReceive('acquire')
            ->once()
            ->andReturnUsing(function (string $url, string $workDir): TemporaryAudioFile {
                File::ensureDirectoryExists($workDir);
                $path = $workDir.DIRECTORY_SEPARATOR.'direct-audio.m4a';
                File::put($path, 'cohere-prefetched-m4a');

                return new TemporaryAudioFile($path, $workDir, 30, strlen('cohere-prefetched-m4a'), 'audio/mp4');
            });
        $this->app->instance(YouTubeAudioSource::class, $cohereSource);

        Http::fake([
            '127.0.0.1:8787/health' => Http::response([
                'ok' => true,
                'loaded' => true,
                'model' => 'cohere-transcribe-2.0-nano',
                'languages' => CohereLanguageSupport::CODES,
            ]),
            '127.0.0.1:8787/v1/transcribe' => Http::response([
                'language_code' => 'eng',
                'language_probability' => 0.99,
                'words' => [
                    ['text' => 'Local', 'type' => 'word', 'start' => 0.1, 'end' => 0.4],
                    ['text' => 'chunk.', 'type' => 'word', 'start' => 0.5, 'end' => 0.9],
                ],
            ]),
        ]);

        $cohereResult = $prefetch->prefetch('cohVideo001', 'https://www.youtube.com/watch?v=cohVideo001');
        $this->assertTrue($cohereResult['audioReady']);
        $this->assertTrue($cohereResult['chunk0Ready']);
    }

    public function test_copy_prefetched_audio_uses_hardlink_and_preserves_prefetch_file_when_workspace_deleted(): void
    {
        $prefetch = app(AudioPrefetchService::class);
        $videoId = 'hardlnk0001';
        $videoDir = $prefetch->prefetchVideoDirectory($videoId);
        File::ensureDirectoryExists($videoDir);

        $sourcePath = $videoDir.DIRECTORY_SEPARATOR.'direct-audio.m4a';
        $payload = str_repeat('m4a-frame-', 128);
        File::put($sourcePath, $payload);

        $prefetch->put($videoId, [
            'durationSeconds' => 60,
            'audio' => [
                'path' => $sourcePath,
                'directory' => $videoDir,
                'durationSeconds' => 60,
                'sizeBytes' => strlen($payload),
                'mimeType' => 'audio/mp4',
            ],
        ]);

        $workDir = $this->tempDir.DIRECTORY_SEPARATOR.'job-run-1';
        $copied = $prefetch->copyPrefetchedAudio($videoId, $workDir);

        $this->assertNotNull($copied);
        $this->assertFileExists($copied->path);
        $this->assertSame('audio/mp4', $copied->mimeType);
        $this->assertSame(60, $copied->durationSeconds);
        $this->assertSame($payload, File::get($copied->path));

        $sourceStat = @stat($sourcePath);
        $destStat = @stat($copied->path);
        if (is_array($sourceStat) && is_array($destStat) && ($sourceStat['nlink'] ?? 0) > 1) {
            $this->assertGreaterThanOrEqual(2, $sourceStat['nlink']);
            if (($sourceStat['ino'] ?? 0) !== 0) {
                $this->assertSame($sourceStat['ino'], $destStat['ino']);
            }
        }

        // Deleting the run workspace unlinks only the workspace entry without destroying the cached source file.
        File::deleteDirectory($workDir);
        $this->assertFileExists($sourcePath);
        $this->assertSame($payload, File::get($sourcePath));
    }

    public function test_youtube_audio_source_acquire_slice_uses_http_range_stream_copy_and_returns_null_on_failure(): void
    {
        config(['subtitles.youtube.direct_download' => true]);

        $workDir = $this->tempDir.DIRECTORY_SEPARATOR.'slice-run';
        $signedUrl = 'https://rr1---sn-test.googlevideo.com/videoplayback?sig=super-secret-token';

        Process::preventStrayProcesses();
        Process::fake(function (PendingProcess $process) use ($signedUrl) {
            if (in_array('--dump-single-json', $process->command, true)) {
                return Process::result(json_encode([
                    'id' => 'dQw4w9WgXcQ',
                    'duration' => 180,
                    'availability' => 'public',
                    'is_live' => false,
                    'ext' => 'm4a',
                    'vcodec' => 'none',
                    'url' => $signedUrl,
                    'http_headers' => ['User-Agent' => 'TestAgent/1.0'],
                ]));
            }

            $command = $process->command;
            $this->assertSame(15, $process->timeout);
            $ssIndex = array_search('-ss', $command, true);
            $tIndex = array_search('-t', $command, true);
            $iIndex = array_search('-i', $command, true);
            $this->assertNotFalse($ssIndex);
            $this->assertNotFalse($tIndex);
            $this->assertNotFalse($iIndex);
            $this->assertLessThan($iIndex, $ssIndex);
            $this->assertLessThan($iIndex, $tIndex);
            $this->assertSame('110.000', $command[$ssIndex + 1]);
            $this->assertSame('17.000', $command[$tIndex + 1]);
            $this->assertSame('copy', $command[array_search('-c:a', $command, true) + 1]);

            File::put($command[array_key_last($command)], 'range-slice-m4a');

            return Process::result();
        });

        $slice = (new YouTubeAudioSource)->acquireSlice(
            youtubeUrl: 'https://www.youtube.com/watch?v=dQw4w9WgXcQ',
            workDirectory: $workDir,
            startSeconds: 110.0,
            durationSeconds: 17.0,
            videoId: 'dQw4w9WgXcQ',
        );

        $this->assertNotNull($slice);
        $this->assertSame('audio/mp4', $slice->mimeType);
        $this->assertSame(17, $slice->durationSeconds);
        $this->assertFileExists($slice->path);

        // Failure case returns null cleanly, deletes partial file, and never logs signed URLs.
        Log::spy();
        $failDir = $this->tempDir.DIRECTORY_SEPARATOR.'slice-fail';
        Process::fake(function (PendingProcess $process) use ($signedUrl) {
            if (! in_array('--dump-single-json', $process->command, true)) {
                File::put($process->command[array_key_last($process->command)], 'partial-bytes');

                return Process::result(errorOutput: 'HTTP 403 for '.$signedUrl, exitCode: 1);
            }

            return Process::result(json_encode([
                'id' => 'dQw4w9WgXcQ',
                'duration' => 180,
                'availability' => 'public',
                'is_live' => false,
                'ext' => 'm4a',
                'vcodec' => 'none',
                'url' => $signedUrl,
            ]));
        });

        $failedSlice = (new YouTubeAudioSource)->acquireSlice(
            youtubeUrl: 'https://www.youtube.com/watch?v=dQw4w9WgXcQ',
            workDirectory: $failDir,
            startSeconds: 20.0,
            durationSeconds: 15.0,
            videoId: 'dQw4w9WgXcQ',
        );

        $this->assertNull($failedSlice);
        $this->assertSame([], File::files($failDir));
        Log::shouldNotHaveReceived('info', fn (string $msg, array $ctx): bool => str_contains(json_encode($ctx) ?: '', 'super-secret-token'));
    }

    public function test_scribe_audio_chunker_defaults_to_stream_copy_and_falls_back_to_flac_on_empty_tail_slice(): void
    {
        $this->assertTrue((bool) config('subtitles.audio_preparation.stream_copy_m4a_chunks'));

        $workDir = $this->tempDir.DIRECTORY_SEPARATOR.'chunker-fallback';
        File::ensureDirectoryExists($workDir);
        $sourcePath = $workDir.DIRECTORY_SEPARATOR.'source.m4a';
        File::put($sourcePath, 'raw-m4a');

        $audio = new TemporaryAudioFile($sourcePath, $workDir, 120, File::size($sourcePath), 'audio/mp4');

        $attempts = 0;
        Process::preventStrayProcesses();
        Process::fake(function (PendingProcess $process) use (&$attempts) {
            $attempts++;
            $command = $process->command;
            $output = $command[array_key_last($command)];
            $codec = $command[array_search('-c:a', $command, true) + 1];

            if ($codec === 'copy') {
                // Simulate 0-byte sub-keyframe tail output on -c:a copy.
                File::put($output, '');

                return Process::result();
            }

            $this->assertSame('flac', $codec);
            File::put($output, 'fallback-flac-bytes');

            return Process::result();
        });

        $chunk = (new ScribeAudioChunker)->extractChunk($audio, 5, 118.5, 120.0);

        $this->assertSame(2, $attempts);
        $this->assertSame('audio/flac', $chunk->mimeType);
        $this->assertStringEndsWith('transcribe-chunk-005.flac', $chunk->path);
        $this->assertFileDoesNotExist($workDir.DIRECTORY_SEPARATOR.'transcribe-chunk-005.m4a');
    }

    public function test_scribe_audio_chunker_extract_chunks_batch_runs_single_ffmpeg_pass_and_recovers_missing_slice(): void
    {
        $workDir = $this->tempDir.DIRECTORY_SEPARATOR.'chunker-batch';
        File::ensureDirectoryExists($workDir);
        $sourcePath = $workDir.DIRECTORY_SEPARATOR.'source.m4a';
        File::put($sourcePath, 'raw-m4a');

        $audio = new TemporaryAudioFile($sourcePath, $workDir, 90, File::size($sourcePath), 'audio/mp4');
        $slices = [
            ['chunkIndex' => 1, 'startSeconds' => 13.0, 'endSeconds' => 37.0],
            ['chunkIndex' => 2, 'startSeconds' => 33.0, 'endSeconds' => 57.0],
            ['chunkIndex' => 3, 'startSeconds' => 53.0, 'endSeconds' => 90.0],
        ];

        // 1. Happy path: 1 single FFmpeg invocation produces all 3 M4A slices.
        Process::preventStrayProcesses();
        Process::fake(function (PendingProcess $process) use ($sourcePath) {
            $command = $process->command;
            $inputOccurrences = array_keys($command, '-i', true);
            $this->assertCount(1, $inputOccurrences);
            $this->assertSame($sourcePath, $command[$inputOccurrences[0] + 1]);

            foreach ($command as $arg) {
                if (is_string($arg) && str_contains($arg, 'transcribe-chunk-')) {
                    File::put($arg, 'batch-m4a-slice');
                }
            }

            return Process::result();
        });

        $chunker = new ScribeAudioChunker;
        $extracted = $chunker->extractChunksBatch($audio, $slices);

        Process::assertRanTimes(fn (): bool => true, 1);
        $this->assertSame([1, 2, 3], array_keys($extracted));
        $this->assertSame('audio/mp4', $extracted[1]->mimeType);
        $this->assertSame(24, $extracted[1]->durationSeconds);
        $this->assertSame(37, $extracted[3]->durationSeconds);

        // 2. Partial missing/empty tail slice falls back to extractChunk() for only that slice.
        foreach ($extracted as $file) {
            File::delete($file->path);
        }

        $calls = 0;
        Process::fake(function (PendingProcess $process) use (&$calls) {
            $calls++;
            $command = $process->command;

            if ($calls === 1) {
                foreach ($command as $arg) {
                    if (! is_string($arg) || ! str_contains($arg, 'transcribe-chunk-')) {
                        continue;
                    }
                    if (str_ends_with($arg, '003.m4a')) {
                        File::put($arg, '');
                    } else {
                        File::put($arg, 'batch-m4a-ok');
                    }
                }

                return Process::result();
            }

            // Fallback call for chunk 3: copy fails, then flac succeeds.
            $output = $command[array_key_last($command)];
            $codec = $command[array_search('-c:a', $command, true) + 1];
            if ($codec === 'copy') {
                return Process::result(exitCode: 1);
            }
            File::put($output, 'recovered-flac');

            return Process::result();
        });

        $recovered = $chunker->extractChunksBatch($audio, $slices);
        $this->assertSame('audio/mp4', $recovered[1]->mimeType);
        $this->assertSame('audio/mp4', $recovered[2]->mimeType);
        $this->assertSame('audio/flac', $recovered[3]->mimeType);
    }

    public function test_gemini_transcribe_chunks_pool_sends_concurrent_m4a_requests_and_classifies_errors(): void
    {
        config([
            'ai.providers.gemini_transcribe.key' => 'test-gemini-key',
            'ai.providers.gemini_transcribe.url' => 'https://generativelanguage.googleapis.com',
            'ai.providers.gemini_transcribe.models.transcription.default' => 'gemini-transcribe-1',
        ]);

        $workDir = $this->tempDir.DIRECTORY_SEPARATOR.'gemini-pool';
        File::ensureDirectoryExists($workDir);

        $slices = [];
        foreach ([1 => 'slice-one', 2 => 'slice-two'] as $idx => $content) {
            $path = $workDir.DIRECTORY_SEPARATOR."chunk-{$idx}.m4a";
            File::put($path, $content);
            $slices[] = [
                'chunkIndex' => $idx,
                'audio' => new TemporaryAudioFile($path, $workDir, 20, strlen($content), 'audio/mp4'),
            ];
        }

        Http::fake(function (Request $request) {
            $encoded = $request->data()['input'][0]['data'] ?? '';
            $word = $encoded === base64_encode('slice-one') ? 'First' : 'Second';

            return Http::response([
                'steps' => [[
                    'content' => [[
                        'annotations' => [[
                            'type' => 'word_info',
                            'text' => $word,
                            'start_offset' => '0.200s',
                            'end_offset' => '0.800s',
                        ]],
                    ]],
                ]],
                'metadata' => ['language_code' => 'en'],
            ], 200);
        });

        $service = app(GeminiTranscribeService::class);
        $payloads = $service->transcribeChunksPool($slices, 'eng');

        $this->assertSame([1, 2], array_keys($payloads));
        $this->assertSame('First', $payloads[1]['words'][0]['text']);
        $this->assertSame('Second', $payloads[2]['words'][0]['text']);
        Http::assertSentCount(2);
        Http::assertSent(fn (Request $request): bool => ($request->data()['input'][0]['mime_type'] ?? null) === 'audio/mp4'
            && ($request->data()['generation_config']['transcription_config']['language_codes'] ?? null) === ['en']);

        // Rate-limit (429) classification in pool
        Http::swap(new Factory);
        Http::fake([
            'https://generativelanguage.googleapis.com/v1beta/interactions' => Http::response(['error' => 'rate limit'], 429),
        ]);

        try {
            $service->transcribeChunksPool($slices, 'auto');
            $this->fail('Expected rate_limited exception.');
        } catch (SubtitleProcessingException $exception) {
            $this->assertTrue($exception->isTransient());
            $this->assertSame(429, $exception->context['status'] ?? null);
        }
    }
}
