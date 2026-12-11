<?php

namespace Tests\Unit;

use App\Exceptions\SubtitleProcessingException;
use App\Models\SubtitleJob;
use App\Services\Codex\CodexService;
use App\Services\LocalModelLifecycleService;
use App\Services\Subtitles\ProviderAdmission;
use App\Services\Subtitles\SubtitleQueue;
use App\Services\Text\LocalCueRomanizer;
use App\Services\Text\LocalCueTokenizer;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Tests\TestCase;

class RuntimeWarmupOptimizationTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
    }

    protected function tearDown(): void
    {
        Sleep::$fakeSleepCallbacks = [];
        Sleep::fake(false);

        parent::tearDown();
    }

    public function test_provider_admission_waits_for_freed_loopback_slot_when_blocking_is_enabled(): void
    {
        config([
            'ai.providers.openai_compatible.url' => 'http://127.0.0.1:8788/v1',
            'ai.providers.openai_compatible.models.text.default' => 'Hy-MT3-1.8B',
            'subtitles.providers.local_llm_concurrency' => 1,
            'subtitles.providers.local_block_seconds' => 5,
            'subtitles.providers.allow_block_in_tests' => true,
        ]);

        $store = Cache::store(SubtitleQueue::concurrencyCacheStore())->getStore();
        $heldSlot = $store->lock('subtitle-provider:concurrency:openai_compatible:1', 60);
        $this->assertTrue($heldSlot->acquire());

        Sleep::fake();
        Sleep::whenFakingSleep(function () use ($heldSlot): void {
            $heldSlot->forceRelease();
        });

        $result = app(ProviderAdmission::class)->run('openai_compatible', null, fn (): string => 'admitted-after-wait');

        $this->assertSame('admitted-after-wait', $result);
        Sleep::assertSleptTimes(1);
    }

    public function test_provider_admission_keeps_codex_at_block_zero_and_skips_funnel_for_remote_custom_endpoints(): void
    {
        config([
            'subtitles.providers.codex_concurrency' => 1,
            'subtitles.providers.cohere.max_inflight' => 1,
            'subtitles.cohere.max_inflight' => 1,
            'subtitles.providers.local_block_seconds' => 5,
            'subtitles.providers.allow_block_in_tests' => true,
            'ai.providers.openai_compatible.url' => 'https://api.together.xyz/v1',
            'ai.providers.openai_compatible.models.text.default' => 'meta-llama/Llama-3-70b',
            'ai.providers.openai_compatible.key' => 'remote-secret-key',
        ]);

        $this->mock(CodexService::class)->shouldReceive('requireConnected');
        Sleep::fake();

        $gate = app(ProviderAdmission::class);

        $gate->run('codex', null, function () use ($gate): void {
            try {
                $gate->run('codex', null, fn (): string => 'should-not-admit');
                $this->fail('Expected codex concurrency rejection at block(0).');
            } catch (SubtitleProcessingException $exception) {
                $this->assertSame('rate_limited', $exception->publicCode);
                $this->assertSame('provider_admission', $exception->context['reason'] ?? null);
            }
        });
        Sleep::assertNeverSlept();

        $nestedRemote = $gate->run(
            'openai_compatible',
            null,
            fn (): string => $gate->run('openai_compatible', null, fn (): string => 'remote-parallel-admitted'),
        );
        $this->assertSame('remote-parallel-admitted', $nestedRemote);
        Sleep::assertNeverSlept();

        config(['subtitles.providers.allow_block_in_tests' => false]);
        $gate->run('cohere_local', null, function () use ($gate): void {
            try {
                $gate->run('cohere_local', null, fn (): string => 'should-not-block-by-default-in-tests');
                $this->fail('Expected immediate rejection in unit tests when allow_block_in_tests is false.');
            } catch (SubtitleProcessingException $exception) {
                $this->assertSame('provider_admission', $exception->context['reason'] ?? null);
            }
        });
        Sleep::assertNeverSlept();
    }

    public function test_warm_for_job_warms_cohere_and_loopback_openai_compatible_when_selected(): void
    {
        config([
            'subtitles.cohere.url' => 'http://127.0.0.1:8787',
            'subtitles.cohere.token' => 'cohere-local-token',
            'ai.providers.openai_compatible.url' => 'http://127.0.0.1:8788/v1',
            'ai.providers.openai_compatible.models.text.default' => 'Hy-MT3-1.8B',
            'ai.providers.openai_compatible.key' => null,
        ]);

        Http::fake([
            '127.0.0.1:8787/v1/load' => Http::response(['ok' => true, 'loaded' => true]),
            '127.0.0.1:8788/v1/chat/completions' => Http::response([
                'choices' => [['message' => ['content' => 'ok']]],
            ]),
        ]);

        $job = new SubtitleJob([
            'transcription_provider' => 'cohere_local_nano',
            'transcription_model' => null,
            'ai_provider' => 'openai',
            'ai_model' => 'gpt-6-luna',
            'initial_ai_provider' => 'openai_compatible',
            'initial_ai_model' => null,
        ]);

        $lifecycle = app(LocalModelLifecycleService::class);

        // Default in unit tests is a safe no-op.
        $lifecycle->warmForJob($job);
        Http::assertNothingSent();

        config(['subtitles.two_speed.warm_models_in_tests' => true]);
        $lifecycle->warmForJob($job);

        Http::assertSentCount(2);
        Http::assertSent(fn (Request $request): bool => $request->method() === 'POST'
            && $request->url() === 'http://127.0.0.1:8787/v1/load'
            && $request->hasHeader('Authorization', 'Bearer cohere-local-token')
            && ($request['model'] ?? null) === 'cohere-transcribe-2.0-nano');
        Http::assertSent(fn (Request $request): bool => $request->method() === 'POST'
            && $request->url() === 'http://127.0.0.1:8788/v1/chat/completions'
            && $request->hasHeader('Authorization', 'Bearer local')
            && ($request['model'] ?? null) === 'Hy-MT3-1.8B'
            && ($request['max_tokens'] ?? null) === 1
            && ($request['messages'] ?? null) === [['role' => 'user', 'content' => 'ok']]);
    }

    public function test_warm_for_job_skips_remote_endpoints_and_swallows_timeout_exceptions(): void
    {
        config([
            'subtitles.two_speed.warm_models_in_tests' => true,
            'ai.providers.openai_compatible.url' => 'https://api.together.xyz/v1',
            'ai.providers.openai_compatible.models.text.default' => 'meta-llama/Llama-3-70b',
        ]);

        Http::fake();

        $remoteJob = new SubtitleJob([
            'transcription_provider' => 'gemini_transcribe',
            'ai_provider' => 'openai_compatible',
            'ai_model' => 'meta-llama/Llama-3-70b',
        ]);

        $lifecycle = app(LocalModelLifecycleService::class);
        $lifecycle->warmForJob($remoteJob);
        Http::assertNothingSent();

        config(['ai.providers.openai_compatible.url' => 'http://127.0.0.1:8788/v1']);
        Http::fake(fn () => throw new ConnectionException('Read timed out after 350ms'));

        $localJob = new SubtitleJob([
            'transcription_provider' => 'cohere_local',
            'ai_provider' => 'openai_compatible',
            'ai_model' => 'Hy-MT3-1.8B',
        ]);

        $lifecycle->warmForJob($localJob);
        $this->assertTrue(true);
    }

    public function test_prepare_batch_skips_nlp_sidecar_for_arabic_and_calls_it_for_japanese(): void
    {
        config([
            'subtitles.two_speed.sidecar_nlp_enabled' => true,
            'subtitles.two_speed.sidecar_nlp_in_tests' => true,
            'subtitles.cohere.url' => 'http://127.0.0.1:8787',
        ]);

        Http::fake([
            '127.0.0.1:8787/v1/nlp/prepare' => Http::response([
                'cues' => [[
                    'cueId' => 'cue-0001',
                    'index' => 0,
                    'romanization' => 'kyou wa ii tenki desu ne',
                    'tokens' => [
                        ['index' => 0, 'text' => '今日'],
                        ['index' => 1, 'text' => 'は'],
                        ['index' => 2, 'text' => 'いい'],
                        ['index' => 3, 'text' => '天気'],
                        ['index' => 4, 'text' => 'です'],
                        ['index' => 5, 'text' => 'ね'],
                    ],
                ]],
            ]),
        ]);

        $tokenizer = app(LocalCueTokenizer::class);
        $romanizer = app(LocalCueRomanizer::class);

        $arabicPrepared = $tokenizer->prepareBatch(
            cues: [['cueId' => 'cue-0001', 'index' => 0, 'sourceText' => 'مرحبا بكم جميعا']],
            sourceLanguage: 'ara',
            includeRomanization: true,
        );

        $this->assertSame([], $arabicPrepared);
        $this->assertNull($romanizer->romanize('مرحبا بكم جميعا', 'ara'));
        $this->assertSame(
            ['مرحبا', 'بكم', 'جميعا'],
            array_column($tokenizer->tokenize('مرحبا بكم جميعا', 'ara'), 'text'),
        );
        Http::assertNothingSent();

        $japanesePrepared = $tokenizer->prepareBatch(
            cues: [['cueId' => 'cue-0001', 'index' => 0, 'sourceText' => '今日はいい天気ですね']],
            sourceLanguage: 'jpn',
            includeRomanization: true,
        );

        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request): bool => $request->method() === 'POST'
            && $request->url() === 'http://127.0.0.1:8787/v1/nlp/prepare'
            && ($request['source_language'] ?? null) === 'jpn'
            && ($request['include_romanization'] ?? null) === true);
        $this->assertSame('kyou wa ii tenki desu ne', $japanesePrepared[0]['romanization'] ?? null);
        $this->assertSame(
            ['今日', 'は', 'いい', '天気', 'です', 'ね'],
            array_column($japanesePrepared[0]['tokens'] ?? [], 'text'),
        );
    }
}
