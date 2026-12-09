<?php

namespace Tests\Feature;

use App\Models\SubtitleJob;
use App\Services\LocalModelLifecycleService;
use App\Services\Subtitles\SubtitleJobService;
use App\Services\Transcription\CohereLanguageSupport;
use App\Services\TranslationAnalysis\LocalFastTranslationService;
use App\Support\ProviderEndpointUrl;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class LocalModelLifecycleTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'subtitles.cohere.url' => 'http://127.0.0.1:8787',
            'subtitles.cohere.model' => 'cohere-transcribe-2.0-nano',
            'subtitles.two_speed.local_translator.enabled' => true,
            'subtitles.two_speed.local_translator.url' => 'http://127.0.0.1:8788/v1',
            'subtitles.two_speed.local_translator.model' => 'Qwen3-14B-Q4_K_M',
        ]);

        Cache::forget(LocalModelLifecycleService::DEFERRED_COHERE_KEY);
        Cache::forget(LocalModelLifecycleService::DEFERRED_LOCAL_FAST_KEY);
        Http::preventStrayRequests();
    }

    public function test_standby_health_reports_available_configured_and_not_loaded(): void
    {
        Http::fake([
            '127.0.0.1:8787/health' => Http::response([
                'ok' => true,
                'loaded' => false,
                'model' => 'cohere-transcribe-2.0-nano',
                'backend' => 'torch',
                'device' => 'cuda',
                'languages' => CohereLanguageSupport::CODES,
            ]),
            '127.0.0.1:8788/health' => Http::response([
                'ok' => true,
                'loaded' => false,
                'model' => 'Qwen3-14B-Q4_K_M',
                'gpu_layers' => 0,
                'cpu_layers' => 0,
            ]),
        ]);

        $this->assertTrue(app(LocalFastTranslationService::class)->isAvailable());

        $this->withExtensionInstall('install_standby_health_test')
            ->getJson('/v1/settings')
            ->assertOk()
            ->assertJsonPath('cohereLocal.available', true)
            ->assertJsonPath('cohereLocal.configured', true)
            ->assertJsonPath('cohereLocal.loaded', false)
            ->assertJsonPath('localFastTranslator.available', true)
            ->assertJsonPath('localFastTranslator.configured', true)
            ->assertJsonPath('localFastTranslator.loaded', false)
            ->assertJsonPath('localFastTranslator.gpuLayers', 0)
            ->assertJsonPath('localFastTranslator.cpuLayers', 0);
    }

    public function test_unselecting_qwen_unloads_local_fast_translator(): void
    {
        $qwenLoaded = true;

        Http::fake([
            '127.0.0.1:8787/health' => Http::response([
                'ok' => true,
                'loaded' => false,
                'model' => 'cohere-transcribe-2.0-nano',
            ]),
            '127.0.0.1:8788/health' => function () use (&$qwenLoaded) {
                return Http::response([
                    'ok' => true,
                    'loaded' => $qwenLoaded,
                    'model' => 'Qwen3-14B-Q4_K_M',
                    'gpu_layers' => $qwenLoaded ? 40 : 0,
                    'cpu_layers' => 0,
                ]);
            },
            '127.0.0.1:8788/v1/unload' => function () use (&$qwenLoaded) {
                $qwenLoaded = false;

                return Http::response(['ok' => true, 'loaded' => false]);
            },
        ]);

        $this->withExtensionInstall('install_unload_qwen_test')
            ->postJson('/v1/local-models/sync', [
                'cohereSelected' => true,
                'cohereModel' => 'cohere-transcribe-2.0-nano',
                'localFastTranslatorSelected' => false,
            ])
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('actions', ['unloaded_local_fast_translator'])
            ->assertJsonPath('settings.localFastTranslator.loaded', false)
            ->assertJsonPath('settings.localFastTranslator.configured', true);

        Http::assertSent(fn (Request $request): bool => $request->method() === 'POST'
            && $request->url() === 'http://127.0.0.1:8788/v1/unload');
        Http::assertNotSent(fn (Request $request): bool => str_ends_with($request->url(), '/v1/load'));
    }

    public function test_unselecting_cohere_unloads_cohere(): void
    {
        $cohereLoaded = true;

        Http::fake([
            '127.0.0.1:8787/health' => function () use (&$cohereLoaded) {
                return Http::response([
                    'ok' => true,
                    'loaded' => $cohereLoaded,
                    'model' => 'cohere-transcribe-2.0-nano',
                ]);
            },
            '127.0.0.1:8787/v1/unload' => function () use (&$cohereLoaded) {
                $cohereLoaded = false;

                return Http::response(['ok' => true, 'loaded' => false]);
            },
            '127.0.0.1:8788/health' => Http::response([
                'ok' => true,
                'loaded' => false,
                'model' => 'Qwen3-14B-Q4_K_M',
                'gpu_layers' => 0,
                'cpu_layers' => 0,
            ]),
        ]);

        $this->withExtensionInstall('install_unload_cohere_test')
            ->postJson('/v1/local-models/sync', [
                'cohereSelected' => false,
                'localFastTranslatorSelected' => true,
            ])
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('actions', ['unloaded_cohere'])
            ->assertJsonPath('settings.cohereLocal.loaded', false)
            ->assertJsonPath('settings.cohereLocal.configured', true);

        Http::assertSent(fn (Request $request): bool => $request->method() === 'POST'
            && $request->url() === 'http://127.0.0.1:8787/v1/unload');
        Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), '8788/v1/'));
    }

    public function test_unselecting_cohere_reloads_qwen_when_qwen_selected_and_has_cpu_spillover(): void
    {
        $cohereLoaded = true;
        $qwenGpuLayers = 32;
        $qwenCpuLayers = 8;
        $events = [];

        Http::fake([
            '127.0.0.1:8787/health' => function () use (&$cohereLoaded) {
                return Http::response([
                    'ok' => true,
                    'loaded' => $cohereLoaded,
                    'model' => 'cohere-transcribe-2.0-nano',
                ]);
            },
            '127.0.0.1:8787/v1/unload' => function () use (&$cohereLoaded, &$events) {
                $cohereLoaded = false;
                $events[] = 'cohere_unload';

                return Http::response(['ok' => true, 'loaded' => false]);
            },
            '127.0.0.1:8788/health' => function () use (&$qwenGpuLayers, &$qwenCpuLayers) {
                return Http::response([
                    'ok' => true,
                    'loaded' => true,
                    'model' => 'Qwen3-14B-Q4_K_M',
                    'gpu_layers' => $qwenGpuLayers,
                    'cpu_layers' => $qwenCpuLayers,
                ]);
            },
            '127.0.0.1:8788/v1/unload' => function () use (&$events) {
                $events[] = 'qwen_unload';

                return Http::response(['ok' => true, 'loaded' => false]);
            },
            '127.0.0.1:8788/v1/load' => function () use (&$qwenGpuLayers, &$qwenCpuLayers, &$events) {
                $qwenGpuLayers = 40;
                $qwenCpuLayers = 0;
                $events[] = 'qwen_load';

                return Http::response(['ok' => true, 'loaded' => true, 'gpu_layers' => 40, 'cpu_layers' => 0]);
            },
        ]);

        $this->withExtensionInstall('install_qwen_vram_replan_test')
            ->postJson('/v1/local-models/sync', [
                'cohereSelected' => false,
                'localFastTranslatorSelected' => true,
            ])
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('actions', ['unloaded_cohere', 'reloaded_local_fast_translator_for_vram'])
            ->assertJsonPath('settings.localFastTranslator.gpuLayers', 40)
            ->assertJsonPath('settings.localFastTranslator.cpuLayers', 0);

        $this->assertSame(['cohere_unload', 'qwen_unload', 'qwen_load'], $events);
    }

    public function test_switching_cohere_model_unloads_mismatched_loaded_model(): void
    {
        $cohereLoaded = true;

        Http::fake([
            '127.0.0.1:8787/health' => function () use (&$cohereLoaded) {
                return Http::response([
                    'ok' => true,
                    'loaded' => $cohereLoaded,
                    'model' => 'cohere-transcribe-2.0-nano',
                ]);
            },
            '127.0.0.1:8787/v1/unload' => function () use (&$cohereLoaded) {
                $cohereLoaded = false;

                return Http::response(['ok' => true, 'loaded' => false]);
            },
            '127.0.0.1:8788/health' => Http::response([
                'ok' => true,
                'loaded' => false,
                'model' => 'Qwen3-14B-Q4_K_M',
            ]),
        ]);

        $this->withExtensionInstall('install_cohere_model_switch_test')
            ->postJson('/v1/local-models/sync', [
                'cohereSelected' => true,
                'cohereModel' => 'cohere-transcribe-2.0',
                'localFastTranslatorSelected' => true,
            ])
            ->assertOk()
            ->assertJsonPath('actions', ['unloaded_cohere_for_model_switch'])
            ->assertJsonPath('settings.cohereLocal.loaded', false);
    }

    public function test_active_job_defers_unload_until_job_finishes(): void
    {
        $cohereLoaded = true;
        $qwenLoaded = true;

        $job = SubtitleJob::factory()->create([
            'status' => 'running',
            'stage' => 'transcribing',
            'transcription_provider' => 'cohere_local',
            'initial_ai_provider' => LocalFastTranslationService::PROVIDER_ID,
            'ai_provider' => 'openai',
        ]);

        Http::fake([
            '127.0.0.1:8787/health' => function () use (&$cohereLoaded) {
                return Http::response([
                    'ok' => true,
                    'loaded' => $cohereLoaded,
                    'model' => 'cohere-transcribe-2.0-nano',
                ]);
            },
            '127.0.0.1:8787/v1/unload' => function () use (&$cohereLoaded) {
                $cohereLoaded = false;

                return Http::response(['ok' => true, 'loaded' => false]);
            },
            '127.0.0.1:8788/health' => function () use (&$qwenLoaded) {
                return Http::response([
                    'ok' => true,
                    'loaded' => $qwenLoaded,
                    'model' => 'Qwen3-14B-Q4_K_M',
                    'gpu_layers' => $qwenLoaded ? 40 : 0,
                    'cpu_layers' => 0,
                ]);
            },
            '127.0.0.1:8788/v1/unload' => function () use (&$qwenLoaded) {
                $qwenLoaded = false;

                return Http::response(['ok' => true, 'loaded' => false]);
            },
        ]);

        $this->withExtensionInstall('install_deferred_unload_test')
            ->postJson('/v1/local-models/sync', [
                'cohereSelected' => false,
                'localFastTranslatorSelected' => false,
            ])
            ->assertOk()
            ->assertJsonPath('actions', [
                'deferred_unload_local_fast_translator',
                'deferred_unload_cohere',
            ]);

        $this->assertTrue($cohereLoaded);
        $this->assertTrue($qwenLoaded);
        $this->assertTrue((bool) Cache::get(LocalModelLifecycleService::DEFERRED_COHERE_KEY));
        $this->assertTrue((bool) Cache::get(LocalModelLifecycleService::DEFERRED_LOCAL_FAST_KEY));

        // Cancelling the active job triggers handleJobFinished() after commit and drains deferred unloads.
        app(SubtitleJobService::class)->cancel($job);

        $this->assertFalse($cohereLoaded);
        $this->assertFalse($qwenLoaded);
        $this->assertFalse((bool) Cache::get(LocalModelLifecycleService::DEFERRED_COHERE_KEY));
        $this->assertFalse((bool) Cache::get(LocalModelLifecycleService::DEFERRED_LOCAL_FAST_KEY));
    }

    public function test_changing_transcription_provider_via_put_settings_unloads_cohere(): void
    {
        $cohereLoaded = true;

        Http::fake([
            '127.0.0.1:8787/health' => function () use (&$cohereLoaded) {
                return Http::response([
                    'ok' => true,
                    'loaded' => $cohereLoaded,
                    'model' => 'cohere-transcribe-2.0-nano',
                ]);
            },
            '127.0.0.1:8787/v1/unload' => function () use (&$cohereLoaded) {
                $cohereLoaded = false;

                return Http::response(['ok' => true, 'loaded' => false]);
            },
            '127.0.0.1:8788/health' => Http::response([
                'ok' => true,
                'loaded' => false,
                'model' => 'Qwen3-14B-Q4_K_M',
                'gpu_layers' => 0,
                'cpu_layers' => 0,
            ]),
        ]);

        $this->withExtensionInstall('install_settings_unload_cohere_test')
            ->putJson('/v1/settings', [
                'transcriptionProvider' => 'elevenlabs',
            ])
            ->assertOk()
            ->assertJsonPath('transcriptionProvider', 'elevenlabs')
            ->assertJsonPath('cohereLocal.loaded', false);

        $this->assertFalse($cohereLoaded);
        Http::assertSent(fn (Request $request): bool => $request->method() === 'POST'
            && $request->url() === 'http://127.0.0.1:8787/v1/unload');
    }

    public function test_older_sidecar_returning_404_on_unload_succeeds_gracefully(): void
    {
        Http::fake([
            '127.0.0.1:8787/health' => Http::response([
                'ok' => true,
                'loaded' => true,
                'model' => 'cohere-transcribe-2.0-nano',
            ]),
            '127.0.0.1:8787/v1/unload' => Http::response(['detail' => 'Not Found'], 404),
            '127.0.0.1:8788/health' => Http::response([
                'ok' => true,
                'loaded' => true,
                'model' => 'Qwen3-14B-Q4_K_M',
            ]),
            '127.0.0.1:8788/v1/unload' => Http::response(['error' => 'not found'], 404),
        ]);

        $this->withExtensionInstall('install_older_sidecar_404_test')
            ->postJson('/v1/local-models/sync', [
                'cohereSelected' => false,
                'localFastTranslatorSelected' => false,
            ])
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('actions', []);
    }

    public function test_sync_endpoint_requires_install_id_and_validates_payload(): void
    {
        $this->postJson('/v1/local-models/sync', [
            'cohereSelected' => false,
            'localFastTranslatorSelected' => false,
        ])->assertUnprocessable();

        $this->withExtensionInstall('install_sync_validation_test')
            ->postJson('/v1/local-models/sync', [
                'cohereSelected' => 'not-a-bool',
                'cohereModel' => 'unknown-model',
            ])
            ->assertUnprocessable();
    }

    public function test_local_fast_translator_allows_docker_host_gateway_and_rejects_unsafe_variants(): void
    {
        config([
            'subtitles.two_speed.local_translator.url' => 'http://host.docker.internal:8788/v1',
        ]);

        // ProviderEndpointUrl remains strict for user-supplied endpoints.
        $this->assertFalse(ProviderEndpointUrl::isValid('http://host.docker.internal:8788/v1'));

        $service = app(LocalFastTranslationService::class);
        $this->assertTrue($service->hasValidLoopbackUrl());

        Http::fake([
            'host.docker.internal:8788/health' => Http::response([
                'ok' => true,
                'loaded' => false,
                'model' => 'Qwen3-14B-Q4_K_M',
                'gpu_layers' => 0,
                'cpu_layers' => 0,
            ]),
        ]);

        $summary = $service->healthSummary();
        $this->assertTrue($summary['available']);
        $this->assertTrue($summary['configured']);
        $this->assertFalse($summary['loaded']);
        $this->assertSame(0, $summary['gpuLayers']);
        $this->assertSame(0, $summary['cpuLayers']);
        $this->assertTrue($service->isAvailable());

        $unsafeUrls = [
            'http://user@host.docker.internal:8788/v1',
            'http://user:pass@host.docker.internal:8788/v1',
            'http://host.docker.internal:8788/v1?x=1',
            'http://host.docker.internal:8788/v1#frag',
            'http://host.docker.internal:8788/../v1',
            'http://host.docker.internal.evil.com:8788/v1',
            'ftp://host.docker.internal:8788/v1',
            'https://translator.example.com/v1',
        ];

        foreach ($unsafeUrls as $unsafeUrl) {
            config(['subtitles.two_speed.local_translator.url' => $unsafeUrl]);
            $this->assertFalse($service->hasValidLoopbackUrl(), "Expected {$unsafeUrl} to be rejected.");
        }
    }
}
