<?php

namespace Tests\Feature;

use App\Ai\Agents\CompactTranslationAgent;
use App\Exceptions\SubtitleProcessingException;
use App\Jobs\AnalyzeSubtitleCueBatch;
use App\Jobs\RefineSubtitleTrackJob;
use App\Jobs\TranscribeSubtitleAudioChunk;
use App\Jobs\TranscribeSubtitleAudioChunkBatch;
use App\Models\CachedVideoTranscript;
use App\Models\SubtitleJob;
use App\Services\Audio\ScribeAudioChunker;
use App\Services\Audio\SubtitleAudioWorkspace;
use App\Services\Audio\TemporaryAudioFile;
use App\Services\Subtitles\SubtitleGenerationPipeline;
use App\Services\Subtitles\SubtitleJobArtifactStore;
use App\Services\Transcription\CohereLanguageSupport;
use App\Services\Transcription\CohereLocalTranscriptionService;
use App\Services\Transcription\TranscriptionProviderResolver;
use Illuminate\Bus\PendingBatch;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class CohereLocalTranscriptionTest extends TestCase
{
    use RefreshDatabase;

    private array $workspaces = [];

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'subtitles.queue.connection' => 'database',
            'subtitles.cohere.url' => 'http://127.0.0.1:8787',
            'subtitles.cohere.model' => 'cohere-transcribe-2.0-nano',
            'subtitles.cohere.fallback_to_elevenlabs' => true,
            'ai.providers.openai.key' => 'test-openai-key',
        ]);
        Http::preventStrayRequests();
    }

    protected function tearDown(): void
    {
        foreach ($this->workspaces as $runId) {
            SubtitleAudioWorkspace::delete($runId);
        }
        parent::tearDown();
    }

    public function test_cohere_language_support_and_safe_slice_chunking(): void
    {
        $this->assertCount(14, CohereLanguageSupport::CODES);
        $this->assertTrue(CohereLanguageSupport::supports('auto'));
        $this->assertTrue(CohereLanguageSupport::supports('jpn'));
        $this->assertFalse(CohereLanguageSupport::supports('pan'));

        // A 1-hour video under Cohere must stay uncapped and <= 28s per slice (safe < 35s CUDA limit).
        $plan = (new ScribeAudioChunker)->plan(3600, 'cohere_local');
        $this->assertGreaterThan(100, count($plan));
        $this->assertSame(6.0, $plan[0]['nominalEnd']);
        foreach ($plan as $slice) {
            $this->assertLessThanOrEqual(35.0, $slice['audioEnd'] - $slice['audioStart']);
        }
    }

    public function test_non_cohere_languages_fall_back_to_elevenlabs_or_reject_422_without_key(): void
    {
        $resolver = app(TranscriptionProviderResolver::class);

        config(['ai.providers.eleven.key' => 'eleven-test-key']);
        $fallback = $resolver->resolveForJob('cohere_local', 'pan');
        $this->assertSame('elevenlabs', $fallback['provider']);
        $this->assertSame('cohere_local', $fallback['fallbackFrom']);

        config(['ai.providers.eleven.key' => '']);
        $this->withExtensionInstall('install_'.str_repeat('a', 32))
            ->postJson('/v1/subtitle-jobs', [
                'youtubeVideoId' => 'dQw4w9WgXcQ',
                'youtubeUrl' => 'https://www.youtube.com/watch?v=dQw4w9WgXcQ',
                'sourceLanguage' => 'pan',
                'targetLanguage' => 'eng',
                'includeRomanization' => false,
                'includeTranslation' => true,
                'transcriptionProvider' => 'cohere_local',
            ])->assertUnprocessable();
    }

    public function test_cohere_local_generates_without_elevenlabs_key_and_reads_direct_slices(): void
    {
        Queue::fake();
        Bus::fake();
        Process::preventStrayProcesses();

        config(['ai.providers.eleven.key' => '']);
        Http::fake([
            '127.0.0.1:8787/health' => Http::response([
                'ok' => true,
                'loaded' => true,
                'model' => 'cohere-transcribe-2.0-nano',
                'backend' => 'onnx',
                'device' => 'cpu',
                'languages' => CohereLanguageSupport::CODES,
            ]),
            '127.0.0.1:8787/v1/transcribe' => Http::response([
                'language_code' => 'jpn',
                'language_probability' => 0.99,
                'words' => [
                    ['text' => 'こんにちは', 'type' => 'word', 'start' => 0.1, 'end' => 0.6],
                    ['text' => '世界。', 'type' => 'word', 'start' => 0.7, 'end' => 1.2],
                ],
            ]),
        ]);

        $installId = 'install_'.str_repeat('b', 32);
        $this->withExtensionInstall($installId)
            ->putJson('/v1/settings', [
                'transcriptionProvider' => 'cohere_local',
                'cohereModel' => 'cohere-transcribe-2.0-nano',
            ])
            ->assertOk()
            ->assertJsonPath('transcriptionProvider', 'cohere_local')
            ->assertJsonPath('cohereLocal.configured', true);

        $response = $this->withExtensionInstall($installId)
            ->postJson('/v1/subtitle-jobs', [
                'youtubeVideoId' => 'dQw4w9WgXcQ',
                'youtubeUrl' => 'https://www.youtube.com/watch?v=dQw4w9WgXcQ',
                'sourceLanguage' => 'jpn',
                'targetLanguage' => 'eng',
                'includeRomanization' => false,
                'includeTranslation' => true,
            ])
            ->assertAccepted()
            ->assertJsonPath('transcriptionProvider', 'cohere_local')
            ->assertJsonPath('transcriptionModel', 'cohere-transcribe-2.0-nano');

        $job = SubtitleJob::query()->where('public_id', $response->json('jobId'))->firstOrFail();
        $this->workspaces[] = $job->run_id;
        $dir = SubtitleAudioWorkspace::directory($job->run_id);
        File::ensureDirectoryExists($dir);
        $source = $dir.'/direct-audio.m4a';
        File::put($source, 'fake-m4a');
        $audio = new TemporaryAudioFile($source, $dir, 30, 8, 'audio/mp4');

        // Transcribe chunk 0 directly from source.m4a without running ffmpeg chunk extraction.
        $pipeline = app(SubtitleGenerationPipeline::class);
        $pipeline->transcribeAudioChunk($job->id, $job->run_id, 0, 2, $audio, 0.0, 0.0, 6.0, nextAudioStartSeconds: 4.5, audioEndSeconds: 7.5);

        Process::assertNothingRan();
        Http::assertSent(fn ($request): bool => str_ends_with($request->url(), '/v1/transcribe')
            && $request['audio_path'] === $source
            && $request['start_seconds'] === 0.0
            && $request['end_seconds'] === 7.5);
        $this->assertTrue(app(SubtitleJobArtifactStore::class)->hasArtifact($job, SubtitleJobArtifactStore::TRANSCRIPT_CHUNK, 0));
    }

    public function test_transcribe_batch_normalizes_ordered_results_and_falls_back_when_not_direct(): void
    {
        $runId = 'run-cohere-batch-test';
        $this->workspaces[] = $runId;
        $dir = SubtitleAudioWorkspace::directory($runId);
        File::ensureDirectoryExists($dir);
        $source = $dir.'/sample.m4a';
        File::put($source, 'fake-m4a');
        $audio = new TemporaryAudioFile($source, $dir, 60, 8, 'audio/mp4');

        // 1. Direct loopback sidecar calls /v1/transcribe-batch and returns results in requested chunk_index order.
        Http::fake([
            '127.0.0.1:8787/v1/transcribe-batch' => Http::response([
                'results' => [
                    [
                        'chunk_index' => 2,
                        'payload' => [
                            'language_code' => 'jpn',
                            'language_probability' => 0.98,
                            'words' => [['text' => '世界', 'type' => 'word', 'start' => 0.2, 'end' => 0.7]],
                        ],
                    ],
                    [
                        'chunk_index' => 1,
                        'payload' => [
                            'language_code' => 'jpn',
                            'language_probability' => 0.99,
                            'words' => [['text' => 'こんにちは', 'type' => 'word', 'start' => 0.1, 'end' => 0.5]],
                        ],
                    ],
                ],
            ]),
        ]);

        $service = app(CohereLocalTranscriptionService::class);
        $results = $service->transcribeBatch($audio, 'jpn', [
            ['chunk_index' => 1, 'start_seconds' => 4.5, 'end_seconds' => 21.0],
            ['chunk_index' => 2, 'start_seconds' => 19.5, 'end_seconds' => 46.0],
        ]);

        $this->assertSame([1, 2], array_keys($results));
        $this->assertSame('こんにちは', $results[1]['words'][0]['text']);
        $this->assertSame('世界', $results[2]['words'][0]['text']);

        Http::assertSent(fn ($request): bool => str_ends_with($request->url(), '/v1/transcribe-batch')
            && $request['audio_path'] === $source
            && $request['language'] === 'jpn'
            && count($request['slices']) === 2);

        // 2. Non-loopback URL (supportsDirectAudioSlices() === false) falls back cleanly to per-slice uploads.
        config(['subtitles.cohere.url' => 'http://asr-sidecar.internal:8787']);
        Http::fake([
            'asr-sidecar.internal:8787/v1/transcribe/upload' => Http::sequence()
                ->push([
                    'language_code' => 'eng',
                    'words' => [['text' => 'first', 'type' => 'word', 'start' => 0.1, 'end' => 0.4]],
                ])
                ->push([
                    'language_code' => 'eng',
                    'words' => [['text' => 'second', 'type' => 'word', 'start' => 0.2, 'end' => 0.5]],
                ]),
        ]);

        $fallbackResults = $service->transcribeBatch($audio, 'eng', [
            ['chunk_index' => 1, 'start_seconds' => 4.5, 'end_seconds' => 21.0],
            ['chunk_index' => 2, 'start_seconds' => 19.5, 'end_seconds' => 46.0],
        ]);

        $this->assertSame('first', $fallbackResults[1]['words'][0]['text']);
        $this->assertSame('second', $fallbackResults[2]['words'][0]['text']);
        Http::assertNotSent(fn ($request): bool => str_ends_with($request->url(), '/v1/transcribe-batch'));
    }

    public function test_transcribe_batch_fails_on_incomplete_slice_results(): void
    {
        $runId = 'run-cohere-batch-incomplete';
        $this->workspaces[] = $runId;
        $dir = SubtitleAudioWorkspace::directory($runId);
        File::ensureDirectoryExists($dir);
        $source = $dir.'/sample.m4a';
        File::put($source, 'fake-m4a');
        $audio = new TemporaryAudioFile($source, $dir, 60, 8, 'audio/mp4');

        Http::fake([
            '127.0.0.1:8787/v1/transcribe-batch' => Http::response([
                'results' => [
                    [
                        'chunk_index' => 1,
                        'payload' => ['language_code' => 'eng', 'words' => []],
                    ],
                ],
            ]),
        ]);

        $this->expectException(SubtitleProcessingException::class);
        app(CohereLocalTranscriptionService::class)->transcribeBatch($audio, 'eng', [
            ['chunk_index' => 1, 'start_seconds' => 4.5, 'end_seconds' => 21.0],
            ['chunk_index' => 2, 'start_seconds' => 19.5, 'end_seconds' => 46.0],
        ]);
    }

    public function test_pipeline_dispatches_opening_chunk_zero_solo_and_batches_tail_chunks(): void
    {
        Queue::fake();
        Bus::fake();
        Process::preventStrayProcesses();

        config([
            'subtitles.hot_path.enabled' => false,
            'subtitles.cohere.batch_size' => 2,
        ]);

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
                    ['text' => 'Opening.', 'type' => 'word', 'start' => 0.2, 'end' => 1.0],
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
                                ['text' => 'Second', 'type' => 'word', 'start' => 2.0, 'end' => 2.5],
                                ['text' => 'part.', 'type' => 'word', 'start' => 2.6, 'end' => 3.1],
                            ],
                        ],
                    ],
                    [
                        'chunk_index' => 2,
                        'payload' => [
                            'language_code' => 'eng',
                            'language_probability' => 0.99,
                            'words' => [
                                ['text' => 'Third', 'type' => 'word', 'start' => 2.0, 'end' => 2.5],
                                ['text' => 'part.', 'type' => 'word', 'start' => 2.6, 'end' => 3.1],
                            ],
                        ],
                    ],
                ],
            ]),
        ]);

        $installId = 'install_'.str_repeat('c', 32);
        $response = $this->withExtensionInstall($installId)
            ->postJson('/v1/subtitle-jobs', [
                'youtubeVideoId' => 'dQw4w9WgXcQ',
                'youtubeUrl' => 'https://www.youtube.com/watch?v=dQw4w9WgXcQ',
                'sourceLanguage' => 'eng',
                'targetLanguage' => 'spa',
                'includeRomanization' => false,
                'includeTranslation' => true,
                'transcriptionProvider' => 'cohere_local',
            ])
            ->assertAccepted();

        $job = SubtitleJob::query()->where('public_id', $response->json('jobId'))->firstOrFail();
        $job->update(['stage' => 'optimizing-audio', 'video_duration_seconds' => 95]);
        $this->workspaces[] = $job->run_id;

        $dir = SubtitleAudioWorkspace::directory($job->run_id);
        File::ensureDirectoryExists($dir);
        $source = $dir.'/audio.m4a';
        File::put($source, 'fake-m4a');
        $audio = new TemporaryAudioFile($source, $dir, 95, 8, 'audio/mp4');

        $pipeline = app(SubtitleGenerationPipeline::class);
        $pipeline->optimizeAudioAndDispatchTranscription($job->id, $job->run_id, $audio);

        // Verify chunk 0 is solo first in the chain, followed by TranscribeSubtitleAudioChunkBatch jobs for tail slices.
        $capturedChain = null;
        Bus::assertBatched(function (PendingBatch $batch) use (&$capturedChain): bool {
            if (! str_starts_with($batch->name, 'subtitle transcription ')) {
                return false;
            }
            $chain = $batch->jobs->first();
            if (! is_array($chain) || $chain === []) {
                return false;
            }
            $capturedChain = $chain;

            return true;
        });

        $this->assertNotNull($capturedChain);
        /** @var TranscribeSubtitleAudioChunk $chunk0Job */
        $chunk0Job = $capturedChain[0];
        $this->assertInstanceOf(TranscribeSubtitleAudioChunk::class, $chunk0Job);
        $this->assertSame(0, $chunk0Job->chunkIndex);
        $this->assertGreaterThanOrEqual(2, count($capturedChain));

        /** @var TranscribeSubtitleAudioChunkBatch $firstTailJob */
        $firstTailJob = $capturedChain[1];
        $this->assertInstanceOf(TranscribeSubtitleAudioChunkBatch::class, $firstTailJob);
        $this->assertSame([1, 2], array_column($firstTailJob->slices, 'chunkIndex'));

        // Execute chunk 0 solo first -> immediately publishes prefix draft cues & dispatches analysis batch.
        $chunk0Job->handle($pipeline);
        $artifacts = app(SubtitleJobArtifactStore::class);
        $this->assertTrue($artifacts->hasArtifact($job, SubtitleJobArtifactStore::TRANSCRIPT_CHUNK, 0));
        $this->assertTrue($artifacts->hasArtifact($job, SubtitleJobArtifactStore::DRAFT_CUES));
        Bus::assertBatched(fn (PendingBatch $batch): bool => str_starts_with($batch->name, 'subtitle analysis ')
            && $batch->jobs->first() instanceof AnalyzeSubtitleCueBatch);

        // Execute first tail batch -> calls /v1/transcribe-batch once and persists chunk 1 & 2 artifacts.
        $firstTailJob->handle($pipeline);
        $this->assertTrue($artifacts->hasArtifact($job, SubtitleJobArtifactStore::TRANSCRIPT_CHUNK, 1));
        $this->assertTrue($artifacts->hasArtifact($job, SubtitleJobArtifactStore::TRANSCRIPT_CHUNK, 2));
        $this->assertSame(3, $job->events()->where('event', 'provider.transcription_chunk_completed')->count());
        Process::assertNothingRan();
    }

    public function test_batched_cohere_pipeline_completes_end_to_end_and_writes_transcript_cache(): void
    {
        Process::preventStrayProcesses();
        Queue::fake([RefineSubtitleTrackJob::class]);

        config([
            'subtitles.queue.connection' => 'sync',
            'subtitles.queue.batch_connection' => 'sync',
            'subtitles.hot_path.enabled' => false,
            'subtitles.two_speed.enabled' => true,
            'subtitles.two_speed.sidecar_nlp_enabled' => false,
            'subtitles.cohere.batch_size' => 8,
        ]);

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

        CompactTranslationAgent::fake([
            "0\tHola mundo.\n",
            "1\tLínea media.\n2\tLínea final.\n",
        ]);

        $job = SubtitleJob::factory()->create([
            'youtube_video_id' => 'cohereBatch1',
            'youtube_url' => 'https://www.youtube.com/watch?v=cohereBatch1',
            'source_language' => 'eng',
            'target_language' => 'spa',
            'transcription_provider' => 'cohere_local',
            'transcription_model' => 'cohere-transcribe-2.0-nano',
            'ai_provider' => 'openai',
            'include_romanization' => false,
            'include_translation' => true,
            'status' => 'running',
            'stage' => 'optimizing-audio',
            'video_duration_seconds' => 18,
        ]);
        $this->workspaces[] = $job->run_id;

        $dir = SubtitleAudioWorkspace::directory($job->run_id);
        File::ensureDirectoryExists($dir);
        $source = $dir.'/audio.m4a';
        File::put($source, 'fake-m4a');
        $audio = new TemporaryAudioFile($source, $dir, 18, 8, 'audio/mp4');

        app(SubtitleGenerationPipeline::class)->optimizeAudioAndDispatchTranscription($job->id, $job->run_id, $audio);

        $job->refresh();
        $this->assertSame('completed', $job->status);
        $this->assertNotNull($job->track);
        $this->assertCount(3, $job->track->cues);
        $this->assertSame('Hello world.', $job->track->cues[0]['sourceText']);
        $this->assertSame('Middle line.', $job->track->cues[1]['sourceText']);
        $this->assertSame('Final line.', $job->track->cues[2]['sourceText']);

        $recordedPaths = collect(Http::recorded())
            ->map(static fn (array $pair): string => (string) parse_url($pair[0]->url(), PHP_URL_PATH))
            ->values()
            ->all();
        $this->assertSame(['/v1/transcribe', '/v1/transcribe-batch'], $recordedPaths);

        $this->assertDatabaseHas('cached_video_transcripts', [
            'youtube_video_id' => 'cohereBatch1',
            'requested_source_language' => 'eng',
        ]);
        $cached = CachedVideoTranscript::query()->where('youtube_video_id', 'cohereBatch1')->firstOrFail();
        $this->assertStringContainsString('cohere_local', (string) $cached->transcription_model);
    }
}
