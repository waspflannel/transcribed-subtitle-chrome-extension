<?php

namespace Tests\Feature;

use App\Ai\Agents\CompactTranslationAgent;
use App\Jobs\AnalyzeSubtitleCueBatch;
use App\Jobs\RefineSubtitleTrackJob;
use App\Jobs\TranscribeSubtitleAudioChunk;
use App\Models\CachedVideoTranscript;
use App\Models\SubtitleJob;
use App\Services\Audio\SubtitleAudioWorkspace;
use App\Services\Audio\TemporaryAudioFile;
use App\Services\Audio\YouTubeAudioSource;
use App\Services\Transcription\CohereLanguageSupport;
use App\Services\Transcription\TimestampedTranscript;
use App\Services\Transcription\TimestampedTranscriptSegment;
use App\Services\Transcription\VideoTranscriptCache;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Mockery;
use Tests\TestCase;

class StreamingHotPathOrchestratorTest extends TestCase
{
    use RefreshDatabase;

    private array $workspaces = [];

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'subtitles.two_speed.enabled' => true,
            'subtitles.two_speed.refinement_enabled' => true,
            'subtitles.two_speed.sidecar_nlp_enabled' => false,
            'subtitles.hot_path.enabled' => true,
            'subtitles.hot_path.max_duration_seconds' => 1800,
            'subtitles.cohere.url' => 'http://127.0.0.1:8787',
            'subtitles.cohere.model' => 'cohere-transcribe-2.0-nano',
            'subtitles.transcription.provider' => 'cohere_local',
            'ai.providers.openai.key' => 'test-openai-key',
        ]);

        Http::fake([
            '127.0.0.1:8787/health' => Http::response([
                'ok' => true,
                'loaded' => true,
                'model' => 'cohere-transcribe-2.0-nano',
                'backend' => 'onnx',
                'device' => 'cpu',
                'languages' => CohereLanguageSupport::CODES,
            ]),
        ]);
    }

    protected function tearDown(): void
    {
        foreach ($this->workspaces as $runId) {
            SubtitleAudioWorkspace::delete($runId);
        }

        parent::tearDown();
    }

    public function test_cohere_hot_path_completes_in_one_worker_without_intermediate_queue_jobs(): void
    {
        Queue::fake([
            TranscribeSubtitleAudioChunk::class,
            AnalyzeSubtitleCueBatch::class,
            RefineSubtitleTrackJob::class,
        ]);

        $audioSource = Mockery::mock(YouTubeAudioSource::class);
        $audioSource->shouldReceive('acquire')
            ->once()
            ->andReturnUsing(function (string $url, string $dir): TemporaryAudioFile {
                File::ensureDirectoryExists($dir, 0700);
                $path = $dir.DIRECTORY_SEPARATOR.'audio.m4a';
                File::put($path, str_repeat('a', 1024));

                return new TemporaryAudioFile(
                    path: $path,
                    directory: $dir,
                    durationSeconds: 18,
                    sizeBytes: 1024,
                    mimeType: 'audio/mp4',
                );
            });
        $this->app->instance(YouTubeAudioSource::class, $audioSource);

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
                'text' => 'Bonjour',
                'language_code' => 'fr',
                'words' => [
                    ['text' => 'Bonjour', 'start' => 0.2, 'end' => 1.0, 'type' => 'word'],
                ],
            ]),
            '127.0.0.1:8787/v1/transcribe-batch' => Http::response([
                'results' => [
                    [
                        'chunk_index' => 1,
                        'payload' => [
                            'text' => 'tout le monde',
                            'language_code' => 'fr',
                            'words' => [
                                ['text' => 'tout', 'start' => 0.0, 'end' => 0.4, 'type' => 'word'],
                                ['text' => 'le', 'start' => 0.5, 'end' => 0.8, 'type' => 'word'],
                                ['text' => 'monde', 'start' => 0.9, 'end' => 1.5, 'type' => 'word'],
                            ],
                        ],
                    ],
                    [
                        'chunk_index' => 2,
                        'payload' => [
                            'text' => 'merci',
                            'language_code' => 'fr',
                            'words' => [
                                ['text' => 'merci', 'start' => 0.2, 'end' => 1.0, 'type' => 'word'],
                            ],
                        ],
                    ],
                ],
            ]),
        ]);

        CompactTranslationAgent::fake([
            "0\tHello everyone thank you\n",
        ]);

        $response = $this->withHeaders([
            'X-Extension-Install-Id' => '11111111-1111-4111-8111-111111111111',
        ])->postJson('/v1/subtitle-jobs', [
            'youtubeVideoId' => 'dQw4w9WgXcQ',
            'youtubeUrl' => 'https://www.youtube.com/watch?v=dQw4w9WgXcQ',
            'sourceLanguage' => 'fra',
            'targetLanguage' => 'eng',
            'transcriptionProvider' => 'cohere_local',
            'transcriptionModel' => 'cohere-transcribe-2.0-nano',
            'aiProvider' => 'openai',
            'includeRomanization' => false,
            'includeTranslation' => true,
        ]);

        $job = SubtitleJob::query()->firstOrFail();
        $this->workspaces[] = $job->run_id;

        $response->assertStatus(200)
            ->assertJsonPath('status', 'completed')
            ->assertJsonPath('qualityTier', 'fast')
            ->assertJsonPath('refinementStatus', 'refining')
            ->assertJsonPath('track.cues.0.translatedText', 'Hello everyone thank you');

        Queue::assertNotPushed(TranscribeSubtitleAudioChunk::class);
        Queue::assertNotPushed(AnalyzeSubtitleCueBatch::class);
        Queue::assertPushed(RefineSubtitleTrackJob::class);

        $recordedUrls = collect(Http::recorded())
            ->map(static fn (array $pair): string => (string) parse_url($pair[0]->url(), PHP_URL_PATH))
            ->filter(static fn (string $path): bool => str_starts_with($path, '/v1/transcribe'))
            ->values()
            ->all();
        $this->assertSame(['/v1/transcribe', '/v1/transcribe-batch'], $recordedUrls);

        $this->assertDatabaseHas('cached_video_transcripts', [
            'youtube_video_id' => 'dQw4w9WgXcQ',
            'requested_source_language' => 'fra',
        ]);
        $cachedEntry = CachedVideoTranscript::query()->where('youtube_video_id', 'dQw4w9WgXcQ')->firstOrFail();
        $this->assertStringContainsString('cohere_local', (string) $cachedEntry->transcription_model);
    }

    public function test_browser_captions_hot_path_and_cached_transcript_reuse_across_target_languages(): void
    {
        Queue::fake([
            TranscribeSubtitleAudioChunk::class,
            AnalyzeSubtitleCueBatch::class,
            RefineSubtitleTrackJob::class,
        ]);

        $audioSource = Mockery::mock(YouTubeAudioSource::class);
        $audioSource->shouldNotReceive('acquire');
        $this->app->instance(YouTubeAudioSource::class, $audioSource);

        CompactTranslationAgent::fake([
            "0\tGood morning\n",
            "0\tBuenos días\n",
        ]);

        $headers = ['X-Extension-Install-Id' => '11111111-1111-4111-8111-111111111111'];

        $this->withHeaders($headers)->postJson('/v1/subtitle-jobs', [
            'youtubeVideoId' => 'M7lc1UVf-VE',
            'youtubeUrl' => 'https://www.youtube.com/watch?v=M7lc1UVf-VE',
            'sourceLanguage' => 'fra',
            'targetLanguage' => 'eng',
            'transcriptionProvider' => 'cohere_local',
            'aiProvider' => 'openai',
            'includeRomanization' => false,
            'includeTranslation' => true,
            'prefetchedCaptions' => [
                'language' => 'fr',
                'isAutoGenerated' => false,
                'webVtt' => "WEBVTT\n\n00:00:01.000 --> 00:00:03.000\nBonjour\n",
            ],
        ])->assertStatus(200)
            ->assertJsonPath('status', 'completed')
            ->assertJsonPath('qualityTier', 'fast')
            ->assertJsonPath('track.cues.0.translatedText', 'Good morning');

        app(VideoTranscriptCache::class)->store(
            youtubeVideoId: 'M7lc1UVf-VE',
            requestedSourceLanguage: 'fra',
            transcript: new TimestampedTranscript(
                language: 'fra',
                durationSeconds: 3.0,
                segments: [new TimestampedTranscriptSegment(1.0, 3.0, 'Bonjour')],
                webVtt: "WEBVTT\n\n00:00:01.000 --> 00:00:03.000\nBonjour\n",
            ),
            audioDurationSeconds: 3,
            ingestionMode: 'upload',
            transcriptionProvider: 'cohere_local',
            transcriptionModel: 'cohere-transcribe-2.0-nano',
        );

        // Decoupled reuse: changing targetLanguage reuses the cached transcript with zero ASR/audio.
        $this->withHeaders($headers)->postJson('/v1/subtitle-jobs', [
            'youtubeVideoId' => 'M7lc1UVf-VE',
            'youtubeUrl' => 'https://www.youtube.com/watch?v=M7lc1UVf-VE',
            'sourceLanguage' => 'fra',
            'targetLanguage' => 'spa',
            'transcriptionProvider' => 'cohere_local',
            'transcriptionModel' => 'cohere-transcribe-2.0-nano',
            'aiProvider' => 'openai',
            'includeRomanization' => false,
            'includeTranslation' => true,
        ])->assertStatus(200)
            ->assertJsonPath('status', 'completed')
            ->assertJsonPath('track.cues.0.translatedText', 'Buenos días');

        Queue::assertNotPushed(TranscribeSubtitleAudioChunk::class);
        Queue::assertNotPushed(AnalyzeSubtitleCueBatch::class);
    }
}
