<?php

namespace Tests\Feature;

use App\Ai\Agents\CompactTranslationAgent;
use App\Ai\Agents\CueAnalysisAgent;
use App\Jobs\AcquireSubtitleAudio;
use App\Jobs\RefineSubtitleTrackJob;
use App\Models\SubtitleJob;
use App\Models\SubtitleTrack;
use App\Services\Codex\CodexService;
use App\Services\Subtitles\SubtitleCueBatchProcessor;
use App\Services\Subtitles\SubtitleGenerationPipeline;
use App\Services\Subtitles\SubtitleJobArtifactStore;
use App\Services\Subtitles\SubtitleRefinementPipeline;
use App\Services\Transcription\TimestampedTranscript;
use App\Services\Transcription\TimestampedTranscriptSegment;
use App\Services\TranslationAnalysis\LocalFastTranslationService;
use App\Services\TranslationAnalysis\StreamingCompactTranslationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Laravel\Ai\Prompts\AgentPrompt;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class LocalFastTranslationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'subtitles.two_speed.enabled' => true,
            'subtitles.two_speed.refinement_enabled' => true,
            'subtitles.two_speed.sidecar_nlp_enabled' => false,
            'subtitles.two_speed.local_translator.enabled' => true,
            'subtitles.two_speed.local_translator.url' => 'http://127.0.0.1:8788/v1',
            'subtitles.two_speed.local_translator.model' => 'Qwen3-1.7B-Q4_K_M',
            'subtitles.two_speed.local_translator.timeout_seconds' => 30,
            'subtitles.two_speed.local_translator.max_inflight' => 2,
            'subtitles.two_speed.local_translator.disable_thinking' => true,
            'ai.providers.openai.key' => 'test-openai-key',
        ]);
    }

    public function test_speed_1_uses_local_fast_translator_parses_arabic_romanization_and_strips_think_blocks(): void
    {
        config(['ai.providers.openai.key' => null]);

        Http::fake([
            '127.0.0.1:8788/health' => Http::response([
                'ok' => true,
                'loaded' => true,
                'model' => 'Qwen3-1.7B-Q4_K_M',
            ]),
            '127.0.0.1:8788/v1/chat/completions' => Http::response([
                'choices' => [[
                    'message' => [
                        'role' => 'assistant',
                        'content' => "<think>\nTranslating Arabic lines concisely.\n0\tshould be ignored\n</think>\n0\tThe days are sad when you're gone\tḥazīn il-wagt fī ghiyābik\n1\tWelcome back\tahlan bik\n",
                    ],
                ]],
            ]),
        ]);

        CompactTranslationAgent::fake();

        $job = SubtitleJob::factory()->create([
            'ai_provider' => 'openai',
            'ai_model' => 'gpt-6.2-sol',
            'source_language' => 'auto',
            'detected_source_language' => 'ara',
            'target_language' => 'eng',
            'status' => 'running',
            'stage' => 'tokenizing',
            'include_romanization' => true,
            'include_translation' => true,
        ]);

        $result = app(SubtitleRefinementPipeline::class)->buildFastCues($job, [
            [
                'cueId' => 'cue-0001',
                'index' => 0,
                'startMs' => 0,
                'endMs' => 2500,
                'sourceText' => 'حزين الوقت في غيابك',
                'translatedText' => '',
                'tokens' => [],
            ],
            [
                'cueId' => 'cue-0002',
                'index' => 1,
                'startMs' => 2500,
                'endMs' => 4000,
                'sourceText' => 'أهلاً بك',
                'translatedText' => '',
                'tokens' => [],
            ],
        ]);

        CompactTranslationAgent::assertNeverPrompted();

        Http::assertSent(function (Request $request): bool {
            if ($request->url() !== 'http://127.0.0.1:8788/v1/chat/completions') {
                return false;
            }

            return $request['model'] === 'Qwen3-1.7B-Q4_K_M'
                && $request['temperature'] === 0
                && $request['stream'] === false
                && ($request['chat_template_kwargs']['enable_thinking'] ?? null) === false;
        });

        $this->assertSame("The days are sad when you're gone", $result->cues[0]['translatedText']);
        $this->assertSame('ḥazīn il-wagt fī ghiyābik', $result->cues[0]['romanization']);
        $this->assertSame('Welcome back', $result->cues[1]['translatedText']);
        $this->assertSame('ahlan bik', $result->cues[1]['romanization']);
    }

    public function test_speed_2_refinement_still_uses_saved_flagship_provider_and_model(): void
    {
        Queue::fake([RefineSubtitleTrackJob::class]);

        Http::fake([
            '127.0.0.1:8788/health' => Http::response([
                'ok' => true,
                'loaded' => true,
                'model' => 'Qwen3-1.7B-Q4_K_M',
            ]),
            '127.0.0.1:8788/v1/chat/completions' => Http::response([
                'choices' => [[
                    'message' => [
                        'role' => 'assistant',
                        'content' => "0\tHello everyone locally\n",
                    ],
                ]],
            ]),
        ]);

        CompactTranslationAgent::fake();

        $job = SubtitleJob::factory()->create([
            'ai_provider' => 'openai',
            'ai_model' => 'gpt-6.2-sol',
            'source_language' => 'fra',
            'detected_source_language' => 'fra',
            'target_language' => 'eng',
            'status' => 'running',
            'stage' => 'tokenizing',
            'include_romanization' => false,
            'include_translation' => true,
            'transcript_source' => 'browser_captions',
        ]);

        $transcript = new TimestampedTranscript(
            language: 'fra',
            durationSeconds: 4.0,
            segments: [
                new TimestampedTranscriptSegment(0.5, 3.5, 'Bonjour tout le monde'),
            ],
            webVtt: "WEBVTT\n\n00:00:00.500 --> 00:00:03.500\nBonjour tout le monde\n",
        );

        $artifacts = app(SubtitleJobArtifactStore::class);
        $artifacts->putTranscript($job, $transcript);
        $artifacts->putCueCollection($job, SubtitleJobArtifactStore::DRAFT_CUES, [[
            'cueId' => 'cue-0001',
            'index' => 0,
            'startMs' => 500,
            'endMs' => 3500,
            'sourceText' => 'Bonjour tout le monde',
            'translatedText' => '',
            'tokens' => [],
        ]]);

        app(SubtitleCueBatchProcessor::class)->analyzeCueBatch($job->id, 0, $job->run_id);
        app(SubtitleGenerationPipeline::class)->prepareCuesAfterCompletedAnalysisBatches($job->id, $job->run_id);

        CompactTranslationAgent::assertNeverPrompted();

        $job->refresh();
        $track = $job->track()->firstOrFail();
        $this->assertSame('fast', $track->quality_tier);
        $this->assertSame('Hello everyone locally', $track->cues[0]['translatedText']);

        CueAnalysisAgent::fake([[
            'cues' => [[
                'cueId' => 'cue-0001',
                'index' => 0,
                'translatedText' => 'Hello everyone refined by flagship',
                'romanization' => null,
                'tokens' => [
                    ['index' => 0, 'text' => 'Bonjour'],
                    ['index' => 1, 'text' => 'tout'],
                    ['index' => 2, 'text' => 'le'],
                    ['index' => 3, 'text' => 'monde'],
                ],
            ]],
        ]]);

        app()->call([
            new RefineSubtitleTrackJob($job->id, (string) $job->refinement_run_id),
            'handle',
        ]);

        CueAnalysisAgent::assertPrompted(function (AgentPrompt $prompt): bool {
            return $prompt->provider->name() === 'openai'
                && $prompt->model === 'gpt-6.2-sol';
        });

        Http::assertSentCount(2);

        $track->refresh();
        $this->assertSame('refined', $track->quality_tier);
        $this->assertSame('Hello everyone refined by flagship', $track->cues[0]['translatedText']);
    }

    public function test_non_loopback_url_is_rejected_and_falls_back_to_cloud(): void
    {
        config([
            'subtitles.two_speed.local_translator.url' => 'https://translator.example.com/v1',
        ]);

        Http::fake();
        CompactTranslationAgent::fake([
            "0\tHello from cloud fallback\n",
        ]);

        $job = SubtitleJob::factory()->create([
            'ai_provider' => 'openai',
            'ai_model' => 'gpt-6.2-sol',
            'source_language' => 'fra',
            'target_language' => 'eng',
            'status' => 'running',
            'stage' => 'tokenizing',
            'include_translation' => true,
            'include_romanization' => false,
        ]);

        $this->assertFalse(app(LocalFastTranslationService::class)->isAvailable());

        $translations = app(StreamingCompactTranslationService::class)->translateBatch($job, [[
            'cueId' => 'cue-0001',
            'index' => 0,
            'startMs' => 0,
            'endMs' => 2000,
            'sourceText' => 'Bonjour',
        ]]);

        Http::assertNothingSent();
        $this->assertSame([0 => 'Hello from cloud fallback'], $translations);
    }

    public function test_connection_failure_falls_back_cleanly_to_cloud_and_trips_circuit(): void
    {
        $completionAttempts = 0;

        Http::fake([
            '127.0.0.1:8788/health' => Http::response(['ok' => true, 'loaded' => true]),
            '127.0.0.1:8788/v1/chat/completions' => function () use (&$completionAttempts): never {
                $completionAttempts++;
                throw new ConnectionException('Connection refused');
            },
        ]);

        CompactTranslationAgent::fake([
            "0\tCloud fallback after connection error\n",
            "0\tCloud fallback with open circuit\n",
        ]);

        $job = SubtitleJob::factory()->create([
            'ai_provider' => 'openai',
            'ai_model' => 'gpt-6.2-sol',
            'source_language' => 'fra',
            'target_language' => 'eng',
            'status' => 'running',
            'stage' => 'tokenizing',
            'include_translation' => true,
            'include_romanization' => false,
        ]);

        $cues = [[
            'cueId' => 'cue-0001',
            'index' => 0,
            'startMs' => 0,
            'endMs' => 2000,
            'sourceText' => 'Bonjour',
        ]];

        $service = app(StreamingCompactTranslationService::class);
        $this->assertSame([0 => 'Cloud fallback after connection error'], $service->translateBatch($job, $cues));
        $this->assertTrue(app(LocalFastTranslationService::class)->isCircuitOpen());
        $this->assertSame(1, $completionAttempts);

        // Second call bypasses local server completely while circuit is open.
        $this->assertSame([0 => 'Cloud fallback with open circuit'], $service->translateBatch($job, $cues));
        $this->assertSame(1, $completionAttempts);
        Http::assertSentCount(1);
    }

    public function test_http_500_falls_back_cleanly_to_cloud(): void
    {
        Http::fake([
            '127.0.0.1:8788/health' => Http::response(['ok' => true, 'loaded' => true]),
            '127.0.0.1:8788/v1/chat/completions' => Http::response(['error' => 'OOM'], 500),
        ]);

        CompactTranslationAgent::fake([
            "0\tCloud fallback after 500\n",
        ]);

        $job = SubtitleJob::factory()->create([
            'ai_provider' => 'openai',
            'ai_model' => 'gpt-6.2-sol',
            'source_language' => 'fra',
            'target_language' => 'eng',
            'status' => 'running',
            'stage' => 'tokenizing',
            'include_translation' => true,
            'include_romanization' => false,
        ]);

        $translations = app(StreamingCompactTranslationService::class)->translateBatch($job, [[
            'cueId' => 'cue-0001',
            'index' => 0,
            'startMs' => 0,
            'endMs' => 2000,
            'sourceText' => 'Bonjour',
        ]]);

        $this->assertSame([0 => 'Cloud fallback after 500'], $translations);
        $this->assertTrue(app(LocalFastTranslationService::class)->isCircuitOpen());
    }

    public function test_incomplete_local_lines_fall_back_cleanly_to_cloud_without_partial_callbacks(): void
    {
        Http::fake([
            '127.0.0.1:8788/health' => Http::response(['ok' => true, 'loaded' => true]),
            '127.0.0.1:8788/v1/chat/completions' => Http::response([
                'choices' => [[
                    'message' => [
                        'role' => 'assistant',
                        'content' => "0\tPartial local line only\n",
                    ],
                ]],
            ]),
        ]);

        CompactTranslationAgent::fake([
            "0\tCloud line one\n1\tCloud line two\n",
        ]);

        $job = SubtitleJob::factory()->create([
            'ai_provider' => 'openai',
            'ai_model' => 'gpt-6.2-sol',
            'source_language' => 'fra',
            'target_language' => 'eng',
            'status' => 'running',
            'stage' => 'tokenizing',
            'include_translation' => true,
            'include_romanization' => false,
        ]);

        $callbackEvents = [];
        $translations = app(StreamingCompactTranslationService::class)->translateBatch(
            job: $job,
            cues: [
                ['cueId' => 'cue-0001', 'index' => 0, 'startMs' => 0, 'endMs' => 1000, 'sourceText' => 'Bonjour'],
                ['cueId' => 'cue-0002', 'index' => 1, 'startMs' => 1000, 'endMs' => 2000, 'sourceText' => 'Bonsoir'],
            ],
            onCueTranslated: function (int $index, string $text) use (&$callbackEvents): void {
                $callbackEvents[] = [$index, $text];
            },
        );

        $this->assertSame([0 => 'Cloud line one', 1 => 'Cloud line two'], $translations);
        $this->assertSame([[0, 'Cloud line one'], [1, 'Cloud line two']], $callbackEvents);
        $this->assertTrue(app(LocalFastTranslationService::class)->isCircuitOpen());
    }

    public function test_cli_providers_skip_local_fast_translator(): void
    {
        Http::fake();

        $codexJob = SubtitleJob::factory()->create([
            'ai_provider' => 'codex',
            'ai_model' => 'gpt-5-codex',
            'source_language' => 'fra',
            'target_language' => 'eng',
            'status' => 'running',
            'stage' => 'tokenizing',
            'include_translation' => true,
        ]);

        $result = app(StreamingCompactTranslationService::class)->translateBatch($codexJob, [[
            'cueId' => 'cue-0001',
            'index' => 0,
            'startMs' => 0,
            'endMs' => 1000,
            'sourceText' => 'Bonjour',
        ]]);

        $this->assertSame([], $result);
        Http::assertNothingSent();
    }

    public function test_settings_endpoint_reports_local_fast_translator_when_disabled(): void
    {
        config([
            'subtitles.two_speed.local_translator.enabled' => false,
            'subtitles.two_speed.local_translator.url' => 'http://127.0.0.1:8788/v1',
            'subtitles.two_speed.local_translator.model' => 'Qwen3-1.7B-Q4_K_M',
        ]);

        Http::fake([
            '127.0.0.1:8787/health' => Http::response(['ok' => false, 'loaded' => false], 503),
        ]);

        $this->withExtensionInstall('install_local_fast_settings_disabled')
            ->getJson('/v1/settings')
            ->assertOk()
            ->assertJsonPath('localFastTranslator', [
                'enabled' => false,
                'available' => false,
                'configured' => false,
                'loaded' => false,
                'model' => 'Qwen3-1.7B-Q4_K_M',
                'url' => 'http://127.0.0.1:8788/v1',
            ]);

        Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), '127.0.0.1:8788'));
    }

    public function test_settings_endpoint_reports_local_fast_translator_when_enabled_and_healthy(): void
    {
        config([
            'subtitles.two_speed.local_translator.enabled' => true,
            'subtitles.two_speed.local_translator.url' => 'http://127.0.0.1:8788/v1',
            'subtitles.two_speed.local_translator.model' => 'Qwen3-1.7B-Q4_K_M',
        ]);

        Http::fake([
            '127.0.0.1:8787/health' => Http::response(['ok' => false, 'loaded' => false], 503),
            '127.0.0.1:8788/health' => Http::response([
                'ok' => true,
                'loaded' => true,
                'model' => 'Qwen3-14B-Q4_K_M',
            ]),
        ]);

        $this->withExtensionInstall('install_local_fast_settings_enabled')
            ->getJson('/v1/settings')
            ->assertOk()
            ->assertJsonPath('localFastTranslator', [
                'enabled' => true,
                'available' => true,
                'configured' => true,
                'loaded' => true,
                'model' => 'Qwen3-14B-Q4_K_M',
                'url' => 'http://127.0.0.1:8788/v1',
            ]);
    }

    #[TestWith(['openai', 'gpt-6-luna'])]
    #[TestWith(['cerebras', 'gpt-oss-120b'])]
    public function test_explicit_cloud_initial_provider_skips_local_fast_translator(string $initialProvider, string $initialModel): void
    {
        config([
            'ai.providers.openai.key' => 'test-openai-key',
            'ai.providers.cerebras.key' => 'test-cerebras-key',
        ]);

        Http::fake([
            '127.0.0.1:8788/health' => Http::response([
                'ok' => true,
                'loaded' => true,
                'model' => 'Qwen3-14B-Q4_K_M',
            ]),
            '127.0.0.1:8788/v1/chat/completions' => Http::response([
                'choices' => [[
                    'message' => [
                        'role' => 'assistant',
                        'content' => "0\tShould not use local\n",
                    ],
                ]],
            ]),
        ]);

        CompactTranslationAgent::fake([
            "0\tExplicit cloud Speed 1 translation\n",
        ]);

        $job = SubtitleJob::factory()->create([
            'ai_provider' => 'openai',
            'ai_model' => 'gpt-6.2-sol',
            'initial_ai_provider' => $initialProvider,
            'initial_ai_model' => $initialModel,
            'source_language' => 'fra',
            'target_language' => 'eng',
            'status' => 'running',
            'stage' => 'tokenizing',
            'include_translation' => true,
            'include_romanization' => false,
        ]);

        $translations = app(StreamingCompactTranslationService::class)->translateBatch($job, [[
            'cueId' => 'cue-0001',
            'index' => 0,
            'startMs' => 0,
            'endMs' => 2000,
            'sourceText' => 'Bonjour',
        ]]);

        $this->assertSame([0 => 'Explicit cloud Speed 1 translation'], $translations);
        Http::assertNothingSent();

        CompactTranslationAgent::assertPrompted(function (AgentPrompt $prompt) use ($initialProvider, $initialModel): bool {
            return $prompt->provider->name() === $initialProvider
                && $prompt->model === $initialModel;
        });
    }

    public function test_create_job_with_local_initial_provider_and_openai_refinement_persists_selection_and_queues_refinement(): void
    {
        Queue::fake();
        config([
            'ai.providers.eleven.key' => 'test-eleven-key',
            'ai.providers.openai.key' => 'test-openai-key',
        ]);

        Http::fake([
            '127.0.0.1:8788/health' => Http::response([
                'ok' => true,
                'loaded' => true,
                'model' => 'Qwen3-1.7B-Q4_K_M',
            ]),
        ]);

        $response = $this->withExtensionInstall('install_local_openai_refinement')
            ->postJson('/v1/subtitle-jobs', $this->subtitleJobPayload([
                'aiProvider' => 'openai',
                'initialAiProvider' => LocalFastTranslationService::PROVIDER_ID,
                'refinementEnabled' => true,
            ]))
            ->assertAccepted();

        $job = SubtitleJob::query()->where('public_id', $response->json('jobId'))->firstOrFail();

        $this->assertSame(LocalFastTranslationService::PROVIDER_ID, $job->initial_ai_provider);
        $this->assertSame('Qwen3-1.7B-Q4_K_M', $job->initial_ai_model);
        $this->assertTrue($job->refinement_enabled);
        $this->assertSame('openai', $job->ai_provider);
        Queue::assertPushed(AcquireSubtitleAudio::class, 1);

        $track = SubtitleTrack::factory()->create([
            'subtitle_job_id' => $job->id,
            'youtube_video_id' => $job->youtube_video_id,
            'source_language' => 'fra',
            'detected_source_language' => 'fra',
            'target_language' => 'eng',
            'quality_tier' => 'fast',
            'refinement_status' => 'none',
        ]);

        $dispatched = app(SubtitleRefinementPipeline::class)->dispatchIfEligible($job, $track);

        $this->assertTrue($dispatched);
        $job->refresh();
        $this->assertSame('refining', $job->refinement_status);
        $this->assertNotNull($job->refinement_run_id);

        Queue::assertPushed(RefineSubtitleTrackJob::class, function (RefineSubtitleTrackJob $queued) use ($job): bool {
            return $queued->subtitleJobId === $job->id
                && $queued->refinementRunId === $job->refinement_run_id;
        });
    }

    public function test_create_job_with_local_initial_provider_and_codex_refinement_persists_selection_and_queues_refinement(): void
    {
        Queue::fake();
        config([
            'ai.providers.eleven.key' => 'test-eleven-key',
        ]);

        $codex = $this->mock(CodexService::class);
        $codex->shouldReceive('validateSelection')->with('gpt-5-codex', false)->once();
        $codex->shouldReceive('requireConnected')->once();

        Http::fake([
            '127.0.0.1:8788/health' => Http::response([
                'ok' => true,
                'loaded' => true,
                'model' => 'Qwen3-1.7B-Q4_K_M',
            ]),
        ]);

        $response = $this->withExtensionInstall('install_local_codex_refinement')
            ->postJson('/v1/subtitle-jobs', $this->subtitleJobPayload([
                'aiProvider' => 'codex',
                'aiModel' => 'gpt-5-codex',
                'initialAiProvider' => LocalFastTranslationService::PROVIDER_ID,
                'refinementEnabled' => true,
            ]))
            ->assertAccepted();

        $job = SubtitleJob::query()->where('public_id', $response->json('jobId'))->firstOrFail();

        $this->assertSame(LocalFastTranslationService::PROVIDER_ID, $job->initial_ai_provider);
        $this->assertSame('Qwen3-1.7B-Q4_K_M', $job->initial_ai_model);
        $this->assertTrue($job->refinement_enabled);
        $this->assertSame('codex', $job->ai_provider);
        $this->assertSame('gpt-5-codex', $job->ai_model);
        Queue::assertPushed(AcquireSubtitleAudio::class, 1);

        $track = SubtitleTrack::factory()->create([
            'subtitle_job_id' => $job->id,
            'youtube_video_id' => $job->youtube_video_id,
            'source_language' => 'fra',
            'detected_source_language' => 'fra',
            'target_language' => 'eng',
            'quality_tier' => 'fast',
            'refinement_status' => 'none',
        ]);

        $dispatched = app(SubtitleRefinementPipeline::class)->dispatchIfEligible($job, $track);

        $this->assertTrue($dispatched);
        $job->refresh();
        $this->assertSame('refining', $job->refinement_status);
        $this->assertNotNull($job->refinement_run_id);

        Queue::assertPushed(RefineSubtitleTrackJob::class, function (RefineSubtitleTrackJob $queued) use ($job): bool {
            return $queued->subtitleJobId === $job->id
                && $queued->refinementRunId === $job->refinement_run_id;
        });
    }

    public function test_create_job_with_local_initial_provider_and_refinement_disabled_succeeds_without_openai_key_and_skips_refinement(): void
    {
        Queue::fake();
        config([
            'ai.providers.eleven.key' => 'test-eleven-key',
            'ai.providers.openai.key' => null,
        ]);

        Http::fake([
            '127.0.0.1:8788/health' => Http::response([
                'ok' => true,
                'loaded' => true,
                'model' => 'Qwen3-1.7B-Q4_K_M',
            ]),
        ]);

        $response = $this->withExtensionInstall('install_local_no_refinement')
            ->postJson('/v1/subtitle-jobs', $this->subtitleJobPayload([
                'aiProvider' => 'openai',
                'initialAiProvider' => LocalFastTranslationService::PROVIDER_ID,
                'refinementEnabled' => false,
            ]))
            ->assertAccepted();

        $job = SubtitleJob::query()->where('public_id', $response->json('jobId'))->firstOrFail();

        $this->assertSame(LocalFastTranslationService::PROVIDER_ID, $job->initial_ai_provider);
        $this->assertSame('Qwen3-1.7B-Q4_K_M', $job->initial_ai_model);
        $this->assertFalse($job->refinement_enabled);
        $this->assertFalse($job->isRefinementEnabled());
        Queue::assertPushed(AcquireSubtitleAudio::class, 1);

        $track = SubtitleTrack::factory()->create([
            'subtitle_job_id' => $job->id,
            'youtube_video_id' => $job->youtube_video_id,
            'source_language' => 'fra',
            'detected_source_language' => 'fra',
            'target_language' => 'eng',
            'quality_tier' => 'fast',
            'refinement_status' => 'none',
        ]);

        $dispatched = app(SubtitleRefinementPipeline::class)->dispatchIfEligible($job, $track);

        $this->assertFalse($dispatched);
        Queue::assertNotPushed(RefineSubtitleTrackJob::class);
    }

    public function test_create_job_with_local_initial_provider_returns_503_when_health_check_fails(): void
    {
        Queue::fake();
        config([
            'ai.providers.eleven.key' => 'test-eleven-key',
            'ai.providers.openai.key' => 'test-openai-key',
        ]);

        Http::fake([
            '127.0.0.1:8788/health' => Http::response([
                'ok' => false,
                'loaded' => false,
            ], 503),
        ]);

        $this->withExtensionInstall('install_local_unhealthy')
            ->postJson('/v1/subtitle-jobs', $this->subtitleJobPayload([
                'aiProvider' => 'openai',
                'initialAiProvider' => LocalFastTranslationService::PROVIDER_ID,
                'refinementEnabled' => true,
            ]))
            ->assertStatus(503)
            ->assertJsonPath('error.code', 'provider_unavailable');

        $this->assertDatabaseCount('subtitle_jobs', 0);
        Queue::assertNothingPushed();
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function subtitleJobPayload(array $overrides = []): array
    {
        return [
            'youtubeVideoId' => 'dQw4w9WgXcQ',
            'youtubeUrl' => 'https://www.youtube.com/watch?v=dQw4w9WgXcQ',
            'sourceLanguage' => 'fra',
            'targetLanguage' => 'eng',
            'includeRomanization' => false,
            'includeTranslation' => true,
            ...$overrides,
        ];
    }
}
