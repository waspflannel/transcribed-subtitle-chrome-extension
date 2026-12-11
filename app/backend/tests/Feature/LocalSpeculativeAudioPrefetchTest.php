<?php

namespace Tests\Feature;

use App\Ai\Agents\CompactTranslationAgent;
use App\Jobs\MergeSubtitleTranscript;
use App\Jobs\RefineSubtitleTrackJob;
use App\Jobs\TranscribeSubtitleAudioChunk;
use App\Jobs\TranscribeSubtitleAudioChunkBatch;
use App\Models\SubtitleJob;
use App\Services\Audio\AudioPrefetchService;
use App\Services\Audio\SubtitleAudioWorkspace;
use App\Services\Audio\TemporaryAudioFile;
use App\Services\Audio\YouTubeAudioSource;
use App\Services\Subtitles\SubtitleGenerationPipeline;
use App\Services\Subtitles\SubtitleJobArtifactStore;
use App\Services\Transcription\CohereLanguageSupport;
use App\Services\Transcription\TimestampedTranscript;
use App\Services\Transcription\TimestampedTranscriptSegment;
use App\Services\Transcription\VideoTranscriptCache;
use Illuminate\Bus\PendingBatch;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Mockery;
use Tests\TestCase;

class LocalSpeculativeAudioPrefetchTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<string> */
    private array $workspaces = [];

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'subtitles.prefetch.enabled' => true,
            'subtitles.prefetch.local_audio_enabled' => true,
            'subtitles.prefetch.local_chunk0_enabled' => true,
            'subtitles.prefetch.max_audio_files' => 3,
            'subtitles.prefetch.ttl_seconds' => 600,
            'subtitles.cohere.url' => 'http://127.0.0.1:8787',
            'subtitles.cohere.model' => 'cohere-transcribe-2.0-nano',
            'subtitles.cohere.batch_size' => 8,
            'subtitles.hot_path.enabled' => false,
            'subtitles.two_speed.enabled' => true,
            'subtitles.two_speed.sidecar_nlp_enabled' => false,
            'ai.providers.openai.key' => 'test-openai-key',
        ]);

        Http::preventStrayRequests();
    }

    protected function tearDown(): void
    {
        foreach ($this->workspaces as $runId) {
            SubtitleAudioWorkspace::delete($runId);
        }

        $prefetchRoot = app(AudioPrefetchService::class)->prefetchRootDirectory();
        if (File::isDirectory($prefetchRoot)) {
            File::deleteDirectory($prefetchRoot);
        }

        parent::tearDown();
    }

    public function test_cohere_local_prefetch_warms_audio_and_chunk0_and_generation_reuses_both(): void
    {
        Process::preventStrayProcesses();
        Queue::fake([RefineSubtitleTrackJob::class]);

        config([
            'subtitles.transcription.provider' => 'cohere_local',
            'subtitles.queue.connection' => 'sync',
            'subtitles.queue.batch_connection' => 'sync',
        ]);

        $videoId = 'dQw4w9WgXcQ';
        $videoUrl = 'https://www.youtube.com/watch?v='.$videoId;

        $audioSource = Mockery::mock(YouTubeAudioSource::class);
        $audioSource->shouldReceive('extractValidatedMetadata')
            ->once()
            ->with($videoUrl)
            ->andReturn([['duration' => 18, 'ext' => 'm4a', 'vcodec' => 'none'], 18]);
        $audioSource->shouldReceive('acquire')
            ->once()
            ->withArgs(function (string $url, string $workDir, ?string $id) use ($videoId, $videoUrl): bool {
                return $url === $videoUrl
                    && $id === $videoId
                    && str_contains($workDir, DIRECTORY_SEPARATOR.'prefetch'.DIRECTORY_SEPARATOR.$videoId);
            })
            ->andReturnUsing(function (string $url, string $workDir): TemporaryAudioFile {
                File::ensureDirectoryExists($workDir);
                $path = $workDir.DIRECTORY_SEPARATOR.'direct-audio.m4a';
                File::put($path, 'prefetched-m4a-bytes');

                return new TemporaryAudioFile($path, $workDir, 18, strlen('prefetched-m4a-bytes'), 'audio/mp4');
            });
        $this->app->instance(YouTubeAudioSource::class, $audioSource);

        Http::fake([
            '127.0.0.1:8787/health' => Http::response([
                'ok' => true,
                'loaded' => true,
                'model' => 'cohere-transcribe-2.0-nano',
                'backend' => 'torch',
                'device' => 'cuda',
                'languages' => CohereLanguageSupport::CODES,
            ]),
            '127.0.0.1:8787/v1/transcribe' => Http::response([
                'language_code' => 'eng',
                'language_probability' => 0.99,
                'words' => [
                    ['text' => 'Hello', 'type' => 'word', 'start' => 0.2, 'end' => 0.7],
                    ['text' => 'world.', 'type' => 'word', 'start' => 0.8, 'end' => 1.3],
                ],
            ]),
            '127.0.0.1:8787/v1/transcribe-batch' => Http::response([
                'results' => [
                    [
                        'chunk_index' => 1,
                        'payload' => [
                            'language_code' => 'eng',
                            'language_probability' => 0.99,
                            'words' => [
                                ['text' => 'Middle', 'type' => 'word', 'start' => 2.5, 'end' => 3.0],
                                ['text' => 'line.', 'type' => 'word', 'start' => 3.1, 'end' => 3.6],
                            ],
                        ],
                    ],
                    [
                        'chunk_index' => 2,
                        'payload' => [
                            'language_code' => 'eng',
                            'language_probability' => 0.99,
                            'words' => [
                                ['text' => 'Final', 'type' => 'word', 'start' => 2.5, 'end' => 3.0],
                                ['text' => 'line.', 'type' => 'word', 'start' => 3.1, 'end' => 3.6],
                            ],
                        ],
                    ],
                ],
            ]),
        ]);

        // 1. Trigger prefetch via HTTP endpoint -> downloads audio once and transcribes chunk 0 only.
        $this->withExtensionInstall('11111111-1111-4111-8111-111111111111')
            ->postJson('/v1/prefetch', ['youtubeVideoId' => $videoId])
            ->assertOk()
            ->assertExactJson([
                'youtubeVideoId' => $videoId,
                'cached' => true,
                'available' => true,
                'durationSeconds' => 18,
                'status' => 'ready',
                'audioReady' => true,
                'chunk0Ready' => true,
            ]);

        $prefetchService = app(AudioPrefetchService::class);
        $cached = $prefetchService->get($videoId);
        $this->assertNotNull($cached);
        $this->assertTrue(File::isFile((string) ($cached['audio']['path'] ?? '')));
        $this->assertSame('cohere_local', $cached['chunk0']['provider'] ?? null);
        $this->assertSame('cohere-transcribe-2.0-nano', $cached['chunk0']['model'] ?? null);
        $this->assertSame('auto', $cached['chunk0']['sourceLanguage'] ?? null);
        $this->assertSame(0.0, $cached['chunk0']['audioStart'] ?? null);
        $this->assertSame(7.5, $cached['chunk0']['audioEnd'] ?? null);

        $prefetchPaths = collect(Http::recorded())
            ->map(static fn (array $pair): string => (string) parse_url($pair[0]->url(), PHP_URL_PATH))
            ->values()
            ->all();
        $this->assertSame(['/health', '/v1/transcribe'], $prefetchPaths);

        // 2. Start real cohere_local generation with source_language = auto.
        // Reuses prefetched audio (acquire() not called again) and prefetched chunk 0 (only /v1/transcribe-batch runs).
        CompactTranslationAgent::fake([
            "0\tHola mundo.\n",
            "1\tLínea media.\n2\tLínea final.\n",
        ]);

        $job = SubtitleJob::factory()->create([
            'youtube_video_id' => $videoId,
            'youtube_url' => $videoUrl,
            'source_language' => 'auto',
            'target_language' => 'spa',
            'transcription_provider' => 'cohere_local',
            'transcription_model' => 'cohere-transcribe-2.0-nano',
            'ai_provider' => 'openai',
            'include_romanization' => false,
            'include_translation' => true,
            'status' => 'running',
            'stage' => 'preparing',
        ]);
        $this->workspaces[] = $job->run_id;

        app(SubtitleGenerationPipeline::class)->acquireAudioAndContinue($job->id, $job->run_id);

        $job->refresh();
        $this->assertSame('completed', $job->status);
        $this->assertNotNull($job->track);
        $this->assertCount(3, $job->track->cues);
        $this->assertSame('Hello world.', $job->track->cues[0]['sourceText']);
        $this->assertSame('Middle line.', $job->track->cues[1]['sourceText']);
        $this->assertSame('Final line.', $job->track->cues[2]['sourceText']);
        $this->assertTrue($job->events()->where('event', 'delivery.first_cue_available')->exists());

        // Total HTTP calls across prefetch + generation: /health + 1 /v1/transcribe (from prefetch) + 1 /v1/transcribe-batch (tail chunks 1..2).
        $allPaths = collect(Http::recorded())
            ->map(static fn (array $pair): string => (string) parse_url($pair[0]->url(), PHP_URL_PATH))
            ->values()
            ->all();
        $this->assertSame(['/health', '/v1/transcribe', '/v1/transcribe-batch'], $allPaths);
        Process::assertNothingRan();
    }

    public function test_prefetched_chunk0_seeds_prefix_and_dispatches_only_tail_chunks_in_gpu_batch(): void
    {
        Bus::fake();
        Queue::fake();
        Process::preventStrayProcesses();

        config([
            'subtitles.transcription.provider' => 'cohere_local',
            'subtitles.queue.connection' => 'database',
            'subtitles.queue.batch_connection' => 'database',
        ]);

        $videoId = 'aBcDeFgHiJk';
        $videoUrl = 'https://www.youtube.com/watch?v='.$videoId;

        $audioSource = Mockery::mock(YouTubeAudioSource::class);
        $audioSource->shouldReceive('extractValidatedMetadata')
            ->once()
            ->andReturn([['duration' => 95, 'ext' => 'm4a', 'vcodec' => 'none'], 95]);
        $audioSource->shouldReceive('acquire')
            ->once()
            ->andReturnUsing(function (string $url, string $workDir): TemporaryAudioFile {
                File::ensureDirectoryExists($workDir);
                $path = $workDir.DIRECTORY_SEPARATOR.'direct-audio.m4a';
                File::put($path, 'prefetched-long-m4a');

                return new TemporaryAudioFile($path, $workDir, 95, strlen('prefetched-long-m4a'), 'audio/mp4');
            });
        $this->app->instance(YouTubeAudioSource::class, $audioSource);

        Http::fake([
            '127.0.0.1:8787/health' => Http::response([
                'ok' => true,
                'loaded' => true,
                'model' => 'cohere-transcribe-2.0-nano',
                'backend' => 'torch',
                'device' => 'cuda',
                'languages' => CohereLanguageSupport::CODES,
            ]),
            '127.0.0.1:8787/v1/transcribe' => Http::response([
                'language_code' => 'eng',
                'language_probability' => 0.99,
                'words' => [
                    ['text' => 'Opening', 'type' => 'word', 'start' => 0.2, 'end' => 0.7],
                    ['text' => 'sentence.', 'type' => 'word', 'start' => 0.8, 'end' => 1.4],
                ],
            ]),
        ]);

        app(AudioPrefetchService::class)->prefetch($videoId, $videoUrl);

        $job = SubtitleJob::factory()->create([
            'youtube_video_id' => $videoId,
            'youtube_url' => $videoUrl,
            'source_language' => 'auto',
            'target_language' => 'spa',
            'transcription_provider' => 'cohere_local',
            'transcription_model' => 'cohere-transcribe-2.0-nano',
            'ai_provider' => 'openai',
            'include_romanization' => false,
            'include_translation' => true,
            'status' => 'running',
            'stage' => 'preparing',
        ]);
        $this->workspaces[] = $job->run_id;

        app(SubtitleGenerationPipeline::class)->acquireAudioAndContinue($job->id, $job->run_id);

        $artifacts = app(SubtitleJobArtifactStore::class);
        $this->assertTrue($artifacts->hasArtifact($job, SubtitleJobArtifactStore::TRANSCRIPT_CHUNK, 0));
        $this->assertTrue($artifacts->hasArtifact($job, SubtitleJobArtifactStore::DRAFT_CUES));
        $this->assertTrue($job->events()->where('event', 'delivery.first_cue_available')->exists());

        // Analysis batch 0 was dispatched immediately from seeded chunk 0.
        Bus::assertBatched(fn (PendingBatch $batch): bool => str_starts_with($batch->name, 'subtitle analysis '));

        // Transcription batch skips chunk 0 and dispatches ONLY chunks 1..N in GPU batch.
        $capturedChain = null;
        Bus::assertBatched(function (PendingBatch $batch) use (&$capturedChain): bool {
            if (! str_starts_with($batch->name, 'subtitle transcription ')) {
                return false;
            }
            $capturedChain = $batch->jobs->first();

            return is_array($capturedChain);
        });

        $this->assertNotNull($capturedChain);
        $this->assertInstanceOf(TranscribeSubtitleAudioChunkBatch::class, $capturedChain[0]);
        $dispatchedIndices = array_column($capturedChain[0]->slices, 'chunkIndex');
        $this->assertNotContains(0, $dispatchedIndices);
        $this->assertSame(1, $dispatchedIndices[0]);
    }

    public function test_short_single_chunk_video_with_prefetched_chunk0_dispatches_merge_directly(): void
    {
        Bus::fake();
        Process::preventStrayProcesses();

        config([
            'subtitles.transcription.provider' => 'cohere_local',
            'subtitles.queue.connection' => 'database',
            'subtitles.queue.batch_connection' => 'database',
        ]);

        $videoId = 'shortVid001';
        $videoUrl = 'https://www.youtube.com/watch?v='.$videoId;

        $audioSource = Mockery::mock(YouTubeAudioSource::class);
        $audioSource->shouldReceive('extractValidatedMetadata')
            ->once()
            ->andReturn([['duration' => 8, 'ext' => 'm4a', 'vcodec' => 'none'], 8]);
        $audioSource->shouldReceive('acquire')
            ->once()
            ->andReturnUsing(function (string $url, string $workDir): TemporaryAudioFile {
                File::ensureDirectoryExists($workDir);
                $path = $workDir.DIRECTORY_SEPARATOR.'direct-audio.m4a';
                File::put($path, 'short-m4a-bytes');

                return new TemporaryAudioFile($path, $workDir, 8, strlen('short-m4a-bytes'), 'audio/mp4');
            });
        $this->app->instance(YouTubeAudioSource::class, $audioSource);

        Http::fake([
            '127.0.0.1:8787/health' => Http::response([
                'ok' => true,
                'loaded' => true,
                'model' => 'cohere-transcribe-2.0-nano',
                'backend' => 'torch',
                'device' => 'cuda',
                'languages' => CohereLanguageSupport::CODES,
            ]),
            '127.0.0.1:8787/v1/transcribe' => Http::response([
                'language_code' => 'eng',
                'language_probability' => 0.99,
                'words' => [
                    ['text' => 'Short', 'type' => 'word', 'start' => 0.1, 'end' => 0.5],
                    ['text' => 'clip.', 'type' => 'word', 'start' => 0.6, 'end' => 1.0],
                ],
            ]),
        ]);

        app(AudioPrefetchService::class)->prefetch($videoId, $videoUrl);

        $job = SubtitleJob::factory()->create([
            'youtube_video_id' => $videoId,
            'youtube_url' => $videoUrl,
            'source_language' => 'auto',
            'target_language' => 'spa',
            'transcription_provider' => 'cohere_local',
            'transcription_model' => 'cohere-transcribe-2.0-nano',
            'ai_provider' => 'openai',
            'include_romanization' => false,
            'include_translation' => true,
            'status' => 'running',
            'stage' => 'preparing',
        ]);
        $this->workspaces[] = $job->run_id;

        app(SubtitleGenerationPipeline::class)->acquireAudioAndContinue($job->id, $job->run_id);

        $this->assertTrue(app(SubtitleJobArtifactStore::class)->hasArtifact($job, SubtitleJobArtifactStore::TRANSCRIPT_CHUNK, 0));
        Bus::assertNothingBatched();
        Bus::assertDispatched(MergeSubtitleTranscript::class, fn (MergeSubtitleTranscript $merge): bool => $merge->subtitleJobId === $job->id
            && $merge->runId === $job->run_id);
    }

    public function test_cloud_providers_prefetch_free_local_audio_when_configured_and_skip_paid_chunk0(): void
    {
        // Unconfigured cloud providers keep prefetch strictly metadata-only.
        config([
            'ai.providers.eleven.key' => '',
            'ai.providers.whisper_compatible.key' => '',
        ]);

        foreach (['elevenlabs', 'whisper_compatible'] as $provider) {
            config(['subtitles.transcription.provider' => $provider]);

            $videoId = $provider === 'elevenlabs' ? 'elevenUnk01' : 'whisprUnk01';
            $videoUrl = 'https://www.youtube.com/watch?v='.$videoId;

            $audioSource = Mockery::mock(YouTubeAudioSource::class);
            $audioSource->shouldReceive('extractValidatedMetadata')
                ->once()
                ->with($videoUrl)
                ->andReturn([['duration' => 120, 'ext' => 'm4a', 'vcodec' => 'none'], 120]);
            $audioSource->shouldNotReceive('acquire');
            $this->app->instance(YouTubeAudioSource::class, $audioSource);

            $result = app(AudioPrefetchService::class)->prefetch($videoId, $videoUrl);

            $this->assertTrue($result['cached']);
            $this->assertSame(120, $result['durationSeconds']);

            $cached = app(AudioPrefetchService::class)->get($videoId);
            $this->assertNotNull($cached);
            $this->assertArrayNotHasKey('audio', $cached);
            $this->assertArrayNotHasKey('chunk0', $cached);
        }

        // Configured cloud providers warm $0 local M4A audio while strictly skipping paid chunk0 ASR.
        config([
            'ai.providers.eleven.key' => 'test-elevenlabs-key',
            'ai.providers.whisper_compatible.key' => 'test-whisper-key',
        ]);

        foreach (['elevenlabs', 'whisper_compatible'] as $provider) {
            config(['subtitles.transcription.provider' => $provider]);

            $videoId = $provider === 'elevenlabs' ? 'elevenVid01' : 'whisprVid01';
            $videoUrl = 'https://www.youtube.com/watch?v='.$videoId;

            $audioSource = Mockery::mock(YouTubeAudioSource::class);
            $audioSource->shouldReceive('extractValidatedMetadata')
                ->once()
                ->with($videoUrl)
                ->andReturn([['duration' => 120, 'ext' => 'm4a', 'vcodec' => 'none'], 120]);
            $audioSource->shouldReceive('acquire')
                ->once()
                ->andReturnUsing(function (string $url, string $workDir): TemporaryAudioFile {
                    File::ensureDirectoryExists($workDir);
                    $path = $workDir.DIRECTORY_SEPARATOR.'direct-audio.m4a';
                    File::put($path, 'cloud-prefetched-m4a');

                    return new TemporaryAudioFile($path, $workDir, 120, strlen('cloud-prefetched-m4a'), 'audio/mp4');
                });
            $this->app->instance(YouTubeAudioSource::class, $audioSource);

            $result = app(AudioPrefetchService::class)->prefetch($videoId, $videoUrl);

            $this->assertTrue($result['cached']);
            $this->assertTrue($result['audioReady']);
            $this->assertFalse($result['chunk0Ready']);
            $this->assertSame(120, $result['durationSeconds']);

            $cached = app(AudioPrefetchService::class)->get($videoId);
            $this->assertNotNull($cached);
            $this->assertIsArray($cached['audio'] ?? null);
            $this->assertArrayNotHasKey('chunk0', $cached);
        }

        // Zero HTTP requests (not even /health, zero ElevenLabs/Whisper/LLM calls).
        Http::assertNothingSent();
    }

    public function test_unhealthy_cohere_sidecar_or_unsupported_language_stays_metadata_only(): void
    {
        config(['subtitles.transcription.provider' => 'cohere_local']);

        // Case 1: Cohere sidecar reports ok=false (unhealthy/unconfigured).
        Http::fake([
            '127.0.0.1:8787/health' => Http::response([
                'ok' => false,
                'loaded' => false,
            ], 503),
        ]);

        $audioSource = Mockery::mock(YouTubeAudioSource::class);
        $audioSource->shouldReceive('extractValidatedMetadata')
            ->twice()
            ->andReturn([['duration' => 60, 'ext' => 'm4a', 'vcodec' => 'none'], 60]);
        $audioSource->shouldNotReceive('acquire');
        $this->app->instance(YouTubeAudioSource::class, $audioSource);

        $prefetch = app(AudioPrefetchService::class);
        $prefetch->prefetch('unhealthy01', 'https://www.youtube.com/watch?v=unhealthy01');
        $cachedUnhealthy = $prefetch->get('unhealthy01');
        $this->assertArrayNotHasKey('audio', $cachedUnhealthy ?? []);
        $this->assertArrayNotHasKey('chunk0', $cachedUnhealthy ?? []);

        // Case 2: Unsupported language ('pan') skips local download/ASR before even probing health.
        $prefetch->prefetch('unsupLang01', 'https://www.youtube.com/watch?v=unsupLang01', 'pan');
        $cachedUnsupported = $prefetch->get('unsupLang01');
        $this->assertArrayNotHasKey('audio', $cachedUnsupported ?? []);
        $this->assertArrayNotHasKey('chunk0', $cachedUnsupported ?? []);

        Http::assertNotSent(fn ($request): bool => str_contains($request->url(), '/v1/transcribe'));
    }

    public function test_active_running_subtitle_job_causes_local_prefetch_to_yield(): void
    {
        config(['subtitles.transcription.provider' => 'cohere_local']);

        SubtitleJob::factory()->create([
            'status' => 'running',
            'stage' => 'transcribing',
        ]);

        $videoId = 'yieldVid001';
        $videoUrl = 'https://www.youtube.com/watch?v='.$videoId;

        $audioSource = Mockery::mock(YouTubeAudioSource::class);
        $audioSource->shouldReceive('extractValidatedMetadata')
            ->once()
            ->with($videoUrl)
            ->andReturn([['duration' => 90, 'ext' => 'm4a', 'vcodec' => 'none'], 90]);
        $audioSource->shouldNotReceive('acquire');
        $this->app->instance(YouTubeAudioSource::class, $audioSource);

        $result = app(AudioPrefetchService::class)->prefetch($videoId, $videoUrl);

        $this->assertTrue($result['cached']);
        $cached = app(AudioPrefetchService::class)->get($videoId);
        $this->assertArrayNotHasKey('audio', $cached ?? []);
        $this->assertArrayNotHasKey('chunk0', $cached ?? []);
        Http::assertNothingSent();
    }

    public function test_bounded_lru_eviction_and_ttl_pruning_clean_up_old_prefetched_audio_directories(): void
    {
        config([
            'subtitles.transcription.provider' => 'cohere_local',
            'subtitles.prefetch.max_audio_files' => 2,
            'subtitles.prefetch.local_chunk0_enabled' => false,
            'subtitles.prefetch.ttl_seconds' => 600,
        ]);

        Http::fake([
            '127.0.0.1:8787/health' => Http::response([
                'ok' => true,
                'loaded' => true,
                'model' => 'cohere-transcribe-2.0-nano',
                'languages' => CohereLanguageSupport::CODES,
            ]),
        ]);

        $audioSource = Mockery::mock(YouTubeAudioSource::class);
        $audioSource->shouldReceive('extractValidatedMetadata')
            ->times(3)
            ->andReturn([['duration' => 30, 'ext' => 'm4a', 'vcodec' => 'none'], 30]);
        $audioSource->shouldReceive('acquire')
            ->times(3)
            ->andReturnUsing(function (string $url, string $workDir): TemporaryAudioFile {
                File::ensureDirectoryExists($workDir);
                $path = $workDir.DIRECTORY_SEPARATOR.'direct-audio.m4a';
                File::put($path, 'm4a-content');

                return new TemporaryAudioFile($path, $workDir, 30, strlen('m4a-content'), 'audio/mp4');
            });
        $this->app->instance(YouTubeAudioSource::class, $audioSource);

        $prefetch = app(AudioPrefetchService::class);

        $prefetch->prefetch('lruVideo001', 'https://www.youtube.com/watch?v=lruVideo001');
        $this->travel(5)->seconds();
        $prefetch->prefetch('lruVideo002', 'https://www.youtube.com/watch?v=lruVideo002');
        $this->travel(5)->seconds();

        // Touch lruVideo001 so lruVideo002 becomes the least-recently-used entry.
        $prefetch->prefetch('lruVideo001', 'https://www.youtube.com/watch?v=lruVideo001');
        $this->travel(5)->seconds();

        // Prefetching a 3rd video with max_audio_files=2 must evict lruVideo002, keeping 001 and 003.
        $prefetch->prefetch('lruVideo003', 'https://www.youtube.com/watch?v=lruVideo003');

        $this->assertTrue(File::isDirectory($prefetch->prefetchVideoDirectory('lruVideo001')));
        $this->assertFalse(File::isDirectory($prefetch->prefetchVideoDirectory('lruVideo002')));
        $this->assertTrue(File::isDirectory($prefetch->prefetchVideoDirectory('lruVideo003')));
        $this->assertArrayNotHasKey('audio', $prefetch->get('lruVideo002') ?? []);

        // Advancing past TTL prunes remaining expired directories.
        $this->travel(605)->seconds();
        $prefetch->pruneAudioCache();

        $this->assertFalse(File::isDirectory($prefetch->prefetchVideoDirectory('lruVideo001')));
        $this->assertFalse(File::isDirectory($prefetch->prefetchVideoDirectory('lruVideo003')));
    }

    public function test_missing_or_deleted_prefetched_audio_falls_back_cleanly_to_normal_download(): void
    {
        Bus::fake();
        Queue::fake();
        Process::preventStrayProcesses();

        config([
            'subtitles.transcription.provider' => 'cohere_local',
            'subtitles.queue.connection' => 'database',
            'subtitles.queue.batch_connection' => 'database',
        ]);

        $videoId = 'missingVid1';
        $videoUrl = 'https://www.youtube.com/watch?v='.$videoId;

        $acquireCalls = 0;
        $audioSource = Mockery::mock(YouTubeAudioSource::class);
        $audioSource->shouldReceive('extractValidatedMetadata')
            ->once()
            ->andReturn([['duration' => 30, 'ext' => 'm4a', 'vcodec' => 'none'], 30]);
        $audioSource->shouldReceive('acquire')
            ->twice()
            ->andReturnUsing(function (string $url, string $workDir) use (&$acquireCalls): TemporaryAudioFile {
                $acquireCalls++;
                File::ensureDirectoryExists($workDir);
                $path = $workDir.DIRECTORY_SEPARATOR.'direct-audio.m4a';
                File::put($path, 'fresh-m4a-'.$acquireCalls);

                return new TemporaryAudioFile($path, $workDir, 30, strlen('fresh-m4a-'.$acquireCalls), 'audio/mp4');
            });
        $this->app->instance(YouTubeAudioSource::class, $audioSource);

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
                'words' => [['text' => 'Prefetched.', 'type' => 'word', 'start' => 0.2, 'end' => 0.8]],
            ]),
        ]);

        $prefetch = app(AudioPrefetchService::class);
        $prefetch->prefetch($videoId, $videoUrl);

        // Simulate OS / LRU cleanup removing the prefetched audio file before generation begins.
        $prefetchedPath = (string) ($prefetch->get($videoId)['audio']['path'] ?? '');
        $this->assertTrue(File::isFile($prefetchedPath));
        File::delete($prefetchedPath);

        $job = SubtitleJob::factory()->create([
            'youtube_video_id' => $videoId,
            'youtube_url' => $videoUrl,
            'source_language' => 'auto',
            'target_language' => 'spa',
            'transcription_provider' => 'cohere_local',
            'transcription_model' => 'cohere-transcribe-2.0-nano',
            'ai_provider' => 'openai',
            'include_romanization' => false,
            'include_translation' => true,
            'status' => 'running',
            'stage' => 'preparing',
        ]);
        $this->workspaces[] = $job->run_id;

        app(SubtitleGenerationPipeline::class)->acquireAudioAndContinue($job->id, $job->run_id);

        $job->refresh();
        $this->assertSame('running', $job->status);
        $this->assertSame('transcribing', $job->stage);
        $this->assertSame(2, $acquireCalls);

        // Because the prefetched file was missing, chunk 0 was NOT seeded and is dispatched normally first.
        $this->assertFalse(app(SubtitleJobArtifactStore::class)->hasArtifact($job, SubtitleJobArtifactStore::TRANSCRIPT_CHUNK, 0));
        Bus::assertBatched(function (PendingBatch $batch): bool {
            if (! str_starts_with($batch->name, 'subtitle transcription ')) {
                return false;
            }
            $chain = $batch->jobs->first();

            return is_array($chain)
                && ($chain[0] ?? null) instanceof TranscribeSubtitleAudioChunk
                && $chain[0]->chunkIndex === 0;
        });
    }

    public function test_explicit_source_language_reuses_prefetched_audio_without_reusing_auto_chunk0(): void
    {
        Bus::fake();
        Process::preventStrayProcesses();

        config([
            'subtitles.transcription.provider' => 'cohere_local',
            'subtitles.queue.connection' => 'database',
            'subtitles.queue.batch_connection' => 'database',
        ]);

        $videoId = 'explicitLng';
        $videoUrl = 'https://www.youtube.com/watch?v='.$videoId;

        $audioSource = Mockery::mock(YouTubeAudioSource::class);
        $audioSource->shouldReceive('extractValidatedMetadata')
            ->once()
            ->andReturn([['duration' => 30, 'ext' => 'm4a', 'vcodec' => 'none'], 30]);
        $audioSource->shouldReceive('acquire')
            ->once()
            ->andReturnUsing(function (string $url, string $workDir): TemporaryAudioFile {
                File::ensureDirectoryExists($workDir);
                $path = $workDir.DIRECTORY_SEPARATOR.'direct-audio.m4a';
                File::put($path, 'prefetched-audio');

                return new TemporaryAudioFile($path, $workDir, 30, strlen('prefetched-audio'), 'audio/mp4');
            });
        $this->app->instance(YouTubeAudioSource::class, $audioSource);

        Http::fake([
            '127.0.0.1:8787/health' => Http::response([
                'ok' => true,
                'loaded' => true,
                'model' => 'cohere-transcribe-2.0-nano',
                'languages' => CohereLanguageSupport::CODES,
            ]),
            '127.0.0.1:8787/v1/transcribe' => Http::response([
                'language_code' => 'jpn',
                'language_probability' => 0.99,
                'words' => [['text' => 'こんにちは', 'type' => 'word', 'start' => 0.2, 'end' => 0.8]],
            ]),
        ]);

        app(AudioPrefetchService::class)->prefetch($videoId, $videoUrl);

        $job = SubtitleJob::factory()->create([
            'youtube_video_id' => $videoId,
            'youtube_url' => $videoUrl,
            'source_language' => 'jpn',
            'target_language' => 'eng',
            'transcription_provider' => 'cohere_local',
            'transcription_model' => 'cohere-transcribe-2.0-nano',
            'ai_provider' => 'openai',
            'include_romanization' => false,
            'include_translation' => true,
            'status' => 'running',
            'stage' => 'preparing',
        ]);
        $this->workspaces[] = $job->run_id;

        app(SubtitleGenerationPipeline::class)->acquireAudioAndContinue($job->id, $job->run_id);

        // Audio was reused (acquire() was only called once during prefetch), but auto chunk-0 was NOT seeded.
        $this->assertFalse(app(SubtitleJobArtifactStore::class)->hasArtifact($job, SubtitleJobArtifactStore::TRANSCRIPT_CHUNK, 0));
        Bus::assertBatched(function (PendingBatch $batch): bool {
            if (! str_starts_with($batch->name, 'subtitle transcription ')) {
                return false;
            }
            $chain = $batch->jobs->first();

            return is_array($chain)
                && ($chain[0] ?? null) instanceof TranscribeSubtitleAudioChunk
                && $chain[0]->chunkIndex === 0;
        });
    }

    public function test_prefetch_status_endpoint_tracks_idle_running_and_ready(): void
    {
        $videoId = 'stat1234567';
        $videoUrl = 'https://www.youtube.com/watch?v='.$videoId;

        config([
            'subtitles.transcription.provider' => 'cohere_local',
        ]);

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
                'words' => [['text' => 'Ready', 'type' => 'word', 'start' => 0.1, 'end' => 0.5]],
            ]),
        ]);

        // Idle before anything is prefetched.
        $this->withExtensionInstall('11111111-1111-4111-8111-111111111111')
            ->getJson('/v1/prefetch/'.$videoId)
            ->assertOk()
            ->assertExactJson([
                'youtubeVideoId' => $videoId,
                'status' => 'idle',
                'audioReady' => false,
                'chunk0Ready' => false,
            ]);

        // Running while queued/in-flight for eligible local Cohere.
        $service = app(AudioPrefetchService::class);
        $this->assertTrue($service->markQueuedIfLocalEligible($videoId));

        $this->withExtensionInstall('11111111-1111-4111-8111-111111111111')
            ->getJson('/v1/prefetch/'.$videoId)
            ->assertOk()
            ->assertExactJson([
                'youtubeVideoId' => $videoId,
                'status' => 'running',
                'audioReady' => false,
                'chunk0Ready' => false,
            ]);

        // Ready once prefetch finishes warming audio + chunk 0.
        $audioSource = Mockery::mock(YouTubeAudioSource::class);
        $audioSource->shouldReceive('extractValidatedMetadata')
            ->once()
            ->andReturn([['duration' => 15], 15]);
        $audioSource->shouldReceive('acquire')
            ->once()
            ->andReturnUsing(function (string $url, string $workDir): TemporaryAudioFile {
                File::ensureDirectoryExists($workDir);
                $path = $workDir.DIRECTORY_SEPARATOR.'direct-audio.m4a';
                File::put($path, 'prefetched-audio');

                return new TemporaryAudioFile($path, $workDir, 15, strlen('prefetched-audio'), 'audio/mp4');
            });
        $this->app->instance(YouTubeAudioSource::class, $audioSource);

        $service->prefetch($videoId, $videoUrl);

        $this->withExtensionInstall('11111111-1111-4111-8111-111111111111')
            ->getJson('/v1/prefetch/'.$videoId)
            ->assertOk()
            ->assertExactJson([
                'youtubeVideoId' => $videoId,
                'status' => 'ready',
                'audioReady' => true,
                'chunk0Ready' => true,
            ]);
    }

    public function test_switching_from_unconfigured_provider_to_cohere_local_upgrades_metadata_prefetch(): void
    {
        config([
            'queue.default' => 'sync',
            'subtitles.queue.connection' => 'sync',
            'subtitles.transcription.provider' => 'elevenlabs',
            'ai.providers.eleven.key' => '',
        ]);

        $videoId = 'upgrade1234';
        $videoUrl = 'https://www.youtube.com/watch?v='.$videoId;

        $audioSource = Mockery::mock(YouTubeAudioSource::class);
        $audioSource->shouldReceive('extractValidatedMetadata')
            ->once()
            ->andReturn([['duration' => 15], 15]);
        $audioSource->shouldReceive('acquire')
            ->once()
            ->andReturnUsing(function (string $url, string $workDir): TemporaryAudioFile {
                File::ensureDirectoryExists($workDir);
                $path = $workDir.DIRECTORY_SEPARATOR.'direct-audio.m4a';
                File::put($path, 'upgraded-audio');

                return new TemporaryAudioFile($path, $workDir, 15, strlen('upgraded-audio'), 'audio/mp4');
            });
        $this->app->instance(YouTubeAudioSource::class, $audioSource);

        // First prefetch under ElevenLabs caches metadata only.
        $this->withExtensionInstall('11111111-1111-4111-8111-111111111111')
            ->postJson('/v1/prefetch', ['youtubeVideoId' => $videoId])
            ->assertOk()
            ->assertJson([
                'youtubeVideoId' => $videoId,
                'cached' => true,
                'status' => 'idle',
                'audioReady' => false,
                'chunk0Ready' => false,
            ]);

        // Switching back to Cohere Local upgrades the cached metadata entry to audio + chunk 0.
        config(['subtitles.transcription.provider' => 'cohere_local']);
        Http::fake([
            '127.0.0.1:8787/health' => Http::response([
                'ok' => true,
                'loaded' => true,
                'model' => 'cohere-transcribe-2.0-nano',
            ]),
            '127.0.0.1:8787/v1/transcribe' => Http::response([
                'language_code' => 'eng',
                'language_probability' => 0.99,
                'words' => [['text' => 'Upgraded', 'type' => 'word', 'start' => 0.1, 'end' => 0.5]],
            ]),
        ]);

        $this->withExtensionInstall('11111111-1111-4111-8111-111111111111')
            ->postJson('/v1/prefetch', ['youtubeVideoId' => $videoId])
            ->assertOk()
            ->assertJson([
                'youtubeVideoId' => $videoId,
                'cached' => true,
                'status' => 'ready',
                'audioReady' => true,
                'chunk0Ready' => true,
            ]);
    }

    public function test_audio_cache_status_and_clear_endpoints_manage_cached_transcripts_and_prefetch(): void
    {
        config([
            'subtitles.transcription.provider' => 'cohere_local',
            'subtitles.cohere.model' => 'cohere-transcribe-2.0-nano',
            'ai.providers.cohere_local.models.transcription.default' => 'cohere-transcribe-2.0-nano',
        ]);

        $videoId = 'cacheVid123';

        $this->withExtensionInstall('11111111-1111-4111-8111-111111111111')
            ->getJson('/v1/audio-cache/'.$videoId.'?sourceLanguage=auto')
            ->assertOk()
            ->assertExactJson([
                'youtubeVideoId' => $videoId,
                'cached' => false,
                'cachedCount' => 0,
            ]);

        app(VideoTranscriptCache::class)->store(
            youtubeVideoId: $videoId,
            requestedSourceLanguage: 'auto',
            transcript: new TimestampedTranscript(
                language: 'eng',
                durationSeconds: 15.0,
                segments: [new TimestampedTranscriptSegment(0.0, 2.0, 'Hello world')],
                webVtt: "WEBVTT\n\n00:00:00.000 --> 00:00:02.000\nHello world\n",
            ),
            audioDurationSeconds: 15,
            ingestionMode: 'upload',
            transcriptionProvider: 'cohere_local',
            transcriptionModel: 'cohere-transcribe-2.0-nano',
        );
        app(AudioPrefetchService::class)->put($videoId, [
            'durationSeconds' => 15,
            'audio' => ['path' => 'dummy.m4a'],
        ]);

        $this->withExtensionInstall('11111111-1111-4111-8111-111111111111')
            ->getJson('/v1/audio-cache/'.$videoId.'?sourceLanguage=auto')
            ->assertOk()
            ->assertExactJson([
                'youtubeVideoId' => $videoId,
                'cached' => true,
                'cachedCount' => 1,
            ]);

        // Different transcription provider does not match the cached nano transcript.
        config(['subtitles.transcription.provider' => 'elevenlabs']);
        $this->withExtensionInstall('11111111-1111-4111-8111-111111111111')
            ->getJson('/v1/audio-cache/'.$videoId.'?sourceLanguage=auto')
            ->assertOk()
            ->assertExactJson([
                'youtubeVideoId' => $videoId,
                'cached' => false,
                'cachedCount' => 1,
            ]);

        // Clearing removes both cached transcripts and prefetch artifacts.
        $this->withExtensionInstall('11111111-1111-4111-8111-111111111111')
            ->deleteJson('/v1/audio-cache/'.$videoId)
            ->assertOk()
            ->assertExactJson([
                'youtubeVideoId' => $videoId,
                'cached' => false,
                'cachedCount' => 0,
                'clearedCount' => 1,
            ]);

        $this->assertNull(app(AudioPrefetchService::class)->get($videoId));
    }
}
