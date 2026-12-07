<?php

namespace Tests\Feature;

use App\Ai\Agents\CueAnalysisAgent;
use App\Models\SubtitleJob;
use App\Services\Audio\ScribeAudioChunker;
use App\Services\Audio\SubtitleAudioWorkspace;
use App\Services\Audio\TemporaryAudioFile;
use App\Services\InstanceSettings;
use App\Services\Subtitles\SubtitleGenerationPipeline;
use App\Services\Subtitles\SubtitleJobArtifactStore;
use App\Services\Transcription\CohereLanguageSupport;
use App\Services\Transcription\CohereLocalTranscriptionService;
use App\Services\Transcription\TranscriptionProviderResolver;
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
}
