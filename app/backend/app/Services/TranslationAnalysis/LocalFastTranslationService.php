<?php

namespace App\Services\TranslationAnalysis;

use App\Exceptions\SubtitleProcessingException;
use App\Models\SubtitleJob;
use App\Services\Subtitles\ProviderAdmission;
use App\Support\ProviderEndpointUrl;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Optional loopback-only client for a local Speed 1 fast translation server
 * (for example `jinference.exe --serve` on http://127.0.0.1:8788/v1).
 */
class LocalFastTranslationService
{
    public const PROVIDER_ID = 'local_fast_translator';

    private const ADAPTER = 'local-openai-compatible-http';

    private const HEALTH_CACHE_TTL_SECONDS = 5;

    private const CIRCUIT_TTL_SECONDS = 15;

    protected function providerId(): string
    {
        return static::PROVIDER_ID;
    }

    protected function configPrefix(): string
    {
        return 'subtitles.two_speed.local_translator';
    }

    protected function defaultUrl(): string
    {
        return 'http://127.0.0.1:8788/v1';
    }

    protected function defaultModel(): string
    {
        return 'Qwen3-1.7B-Q4_K_M';
    }

    protected function defaultDisableThinking(): bool
    {
        return true;
    }

    public function isEnabled(): bool
    {
        return (bool) config($this->configPrefix().'.enabled', false);
    }

    public function url(): string
    {
        return rtrim(trim((string) config($this->configPrefix().'.url', $this->defaultUrl())), '/');
    }

    public function model(): string
    {
        $configured = trim((string) config($this->configPrefix().'.model', $this->defaultModel()));

        return $configured !== '' ? $configured : $this->defaultModel();
    }

    public function hasValidLoopbackUrl(): bool
    {
        $url = $this->url();
        if ($url === '') {
            return false;
        }

        if (ProviderEndpointUrl::isValid($url) && ProviderEndpointUrl::isLoopback($url)) {
            return true;
        }

        // Allow the Docker host gateway (compose.yaml backend -> host jinference)
        // while keeping ProviderEndpointUrl strict for user-supplied URLs.
        if (strlen($url) > 512 || preg_match('/[\x00-\x1F\x7F]/', $url) === 1) {
            return false;
        }

        $parts = parse_url($url);
        if (! is_array($parts)) {
            return false;
        }

        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower((string) ($parts['host'] ?? ''));
        if (
            $host !== 'host.docker.internal'
            || ! in_array($scheme, ['http', 'https'], true)
            || isset($parts['user'])
            || isset($parts['pass'])
            || isset($parts['query'])
            || isset($parts['fragment'])
        ) {
            return false;
        }

        $path = (string) ($parts['path'] ?? '');

        return $path === '' || preg_match('/(?:^|\/)\.\.(?:\/|$)/', $path) !== 1;
    }

    public function baseUrl(): string
    {
        return rtrim((string) preg_replace('#/v1$#i', '', $this->url()), '/');
    }

    public function healthUrl(): string
    {
        return $this->baseUrl().'/health';
    }

    public function loadUrl(): string
    {
        return $this->baseUrl().'/v1/load';
    }

    public function unloadUrl(): string
    {
        return $this->baseUrl().'/v1/unload';
    }

    public function chatCompletionsUrl(): string
    {
        return $this->url().'/chat/completions';
    }

    /**
     * @return array{enabled: bool, available: bool, configured: bool, loaded: bool, gpuLayers?: int, cpuLayers?: int, model: string, url: string}
     */
    public function healthSummary(): array
    {
        $enabled = $this->isEnabled();
        $configuredModel = $this->model();
        $url = $this->url();

        $base = [
            'enabled' => $enabled,
            'available' => false,
            'configured' => false,
            'loaded' => false,
            'model' => $configuredModel,
            'url' => $url,
        ];

        if (! $enabled || ! $this->hasValidLoopbackUrl()) {
            return $base;
        }

        $probe = function () use ($base, $configuredModel): array {
            try {
                $response = Http::acceptJson()
                    ->connectTimeout(0.5)
                    ->timeout(1)
                    ->withoutRedirecting()
                    ->get($this->healthUrl());

                if ($response->failed()) {
                    return $base;
                }

                $data = $response->json();
                if (! is_array($data)) {
                    return $base;
                }

                $ok = false;
                $loaded = false;
                if (array_key_exists('ok', $data)) {
                    $ok = (bool) $data['ok'];
                    $loaded = $ok && (array_key_exists('loaded', $data) ? (bool) $data['loaded'] : true);
                } elseif (is_string($data['status'] ?? null)) {
                    $ok = strtolower(trim($data['status'])) === 'ok';
                    $loaded = $ok && (array_key_exists('loaded', $data) ? (bool) $data['loaded'] : true);
                }

                $reportedModel = is_string($data['model'] ?? null) && trim($data['model']) !== ''
                    ? trim($data['model'])
                    : $configuredModel;

                $summary = [
                    ...$base,
                    'available' => $ok,
                    'configured' => $ok && ! $this->isCircuitOpen(),
                    'loaded' => $loaded,
                    'model' => $reportedModel,
                ];

                if (is_int($data['gpu_layers'] ?? null) && $data['gpu_layers'] >= 0) {
                    $summary['gpuLayers'] = $data['gpu_layers'];
                }
                if (is_int($data['cpu_layers'] ?? null) && $data['cpu_layers'] >= 0) {
                    $summary['cpuLayers'] = $data['cpu_layers'];
                }

                return $summary;
            } catch (Throwable) {
                return $base;
            }
        };

        if (app()->runningUnitTests()) {
            return $probe();
        }

        try {
            $summary = Cache::remember($this->healthSummaryCacheKey(), self::HEALTH_CACHE_TTL_SECONDS, $probe);

            return is_array($summary) ? $summary : $base;
        } catch (Throwable) {
            return $probe();
        }
    }

    /**
     * Perform an uncached /health check to inspect live residency and GPU/CPU layer placement.
     *
     * @return array{ok: bool, loaded: bool, model: ?string, gpuLayers: ?int, cpuLayers: ?int}
     */
    public function liveHealth(): array
    {
        $empty = [
            'ok' => false,
            'loaded' => false,
            'model' => null,
            'gpuLayers' => null,
            'cpuLayers' => null,
        ];

        if (! $this->isEnabled() || ! $this->hasValidLoopbackUrl()) {
            return $empty;
        }

        try {
            $response = Http::acceptJson()
                ->connectTimeout(0.5)
                ->timeout(1)
                ->withoutRedirecting()
                ->get($this->healthUrl());

            if ($response->failed()) {
                return $empty;
            }

            $data = $response->json();
            if (! is_array($data)) {
                return $empty;
            }

            $ok = false;
            $loaded = false;
            if (array_key_exists('ok', $data)) {
                $ok = (bool) $data['ok'];
                $loaded = $ok && (array_key_exists('loaded', $data) ? (bool) $data['loaded'] : true);
            } elseif (is_string($data['status'] ?? null)) {
                $ok = strtolower(trim($data['status'])) === 'ok';
                $loaded = $ok && (array_key_exists('loaded', $data) ? (bool) $data['loaded'] : true);
            }

            $model = is_string($data['model'] ?? null) && trim($data['model']) !== ''
                ? trim($data['model'])
                : null;
            $gpuLayers = is_int($data['gpu_layers'] ?? null) && $data['gpu_layers'] >= 0
                ? $data['gpu_layers']
                : null;
            $cpuLayers = is_int($data['cpu_layers'] ?? null) && $data['cpu_layers'] >= 0
                ? $data['cpu_layers']
                : null;

            return [
                'ok' => $ok,
                'loaded' => $loaded,
                'model' => $model,
                'gpuLayers' => $gpuLayers,
                'cpuLayers' => $cpuLayers,
            ];
        } catch (Throwable) {
            return $empty;
        }
    }

    public function load(): bool
    {
        if (! $this->isEnabled() || ! $this->hasValidLoopbackUrl()) {
            return false;
        }

        $timeout = max(10, (int) config($this->configPrefix().'.timeout_seconds', 30));

        try {
            $response = Http::acceptJson()
                ->connectTimeout(2)
                ->timeout($timeout)
                ->withoutRedirecting()
                ->post($this->loadUrl());
            $this->clearHealthCache();

            return $response->successful();
        } catch (Throwable) {
            $this->clearHealthCache();

            return false;
        }
    }

    public function unload(): bool
    {
        if (! $this->isEnabled() || ! $this->hasValidLoopbackUrl()) {
            return false;
        }

        try {
            $response = Http::acceptJson()
                ->connectTimeout(2)
                ->timeout(10)
                ->withoutRedirecting()
                ->post($this->unloadUrl());
            $this->clearHealthCache();

            return $response->successful();
        } catch (Throwable) {
            $this->clearHealthCache();

            return false;
        }
    }

    public function clearHealthCache(): void
    {
        try {
            Cache::forget($this->healthCacheKey());
            Cache::forget($this->healthSummaryCacheKey());
        } catch (Throwable) {
            // Ignore cache errors.
        }
    }

    public function isAvailable(): bool
    {
        if (! $this->isEnabled()) {
            return false;
        }

        if (! $this->hasValidLoopbackUrl()) {
            Log::warning('backend.local_fast_translator_rejected_url', [
                'url' => $this->url(),
            ]);

            return false;
        }

        if ($this->isCircuitOpen()) {
            return false;
        }

        $probe = function (): bool {
            try {
                $response = Http::acceptJson()
                    ->connectTimeout(0.5)
                    ->timeout(1)
                    ->withoutRedirecting()
                    ->get($this->healthUrl());

                if ($response->failed()) {
                    return false;
                }

                $data = $response->json();
                if (! is_array($data)) {
                    return false;
                }

                if (array_key_exists('ok', $data)) {
                    return (bool) $data['ok'];
                }

                if (is_string($data['status'] ?? null)) {
                    return strtolower(trim($data['status'])) === 'ok';
                }

                return false;
            } catch (Throwable) {
                return false;
            }
        };

        try {
            return (bool) Cache::remember($this->healthCacheKey(), self::HEALTH_CACHE_TTL_SECONDS, $probe);
        } catch (Throwable) {
            return $probe();
        }
    }

    public function complete(SubtitleJob $job, string $instructions, string $prompt): string
    {
        if (! $this->hasValidLoopbackUrl()) {
            throw SubtitleProcessingException::providerUnavailable(
                'Local fast translator URL failed loopback validation.',
                ['provider' => $this->providerId(), 'adapter' => self::ADAPTER, 'reason' => 'invalid_loopback_url'],
            );
        }

        $model = $this->model();
        $timeout = max(2, (int) config($this->configPrefix().'.timeout_seconds', 30));
        $payload = [
            'model' => $model,
            'messages' => [
                ['role' => 'system', 'content' => $instructions],
                ['role' => 'user', 'content' => $prompt],
            ],
            'temperature' => 0,
            'stream' => false,
        ];

        if ((bool) config($this->configPrefix().'.disable_thinking', $this->defaultDisableThinking())) {
            $payload['chat_template_kwargs'] = ['enable_thinking' => false];
        }

        try {
            $response = app(ProviderAdmission::class)->run($this->providerId(), $job, function () use ($payload, $timeout): Response {
                return Http::acceptJson()
                    ->connectTimeout(2)
                    ->timeout($timeout)
                    ->withoutRedirecting()
                    ->post($this->chatCompletionsUrl(), $payload);
            });
        } catch (ConnectionException $exception) {
            throw SubtitleProcessingException::providerUnavailable(
                'Local fast translator is unavailable.',
                [
                    'provider' => $this->providerId(),
                    'adapter' => self::ADAPTER,
                    'model' => $model,
                    'reason' => 'connection_failure',
                ],
                $exception,
            );
        }

        if ($response->failed()) {
            throw SubtitleProcessingException::providerUnavailable(
                'Local fast translator request failed.',
                [
                    'provider' => $this->providerId(),
                    'adapter' => self::ADAPTER,
                    'model' => $model,
                    'status' => $response->status(),
                    'reason' => 'http_error',
                ],
            );
        }

        $content = $response->json('choices.0.message.content');
        if (! is_string($content) || trim($content) === '') {
            throw SubtitleProcessingException::providerUnavailable(
                'Local fast translator returned an empty or invalid response.',
                [
                    'provider' => $this->providerId(),
                    'adapter' => self::ADAPTER,
                    'model' => $model,
                    'reason' => 'invalid_response',
                ],
            );
        }

        $this->clearHealthCache();

        return self::stripThinkingBlocks($content);
    }

    public function isCircuitOpen(): bool
    {
        try {
            return (bool) Cache::get($this->circuitKey(), false);
        } catch (Throwable) {
            return false;
        }
    }

    public function tripCircuit(): void
    {
        try {
            Cache::put($this->circuitKey(), true, now()->addSeconds(self::CIRCUIT_TTL_SECONDS));
            Cache::forget($this->healthCacheKey());
            Cache::forget($this->healthSummaryCacheKey());
        } catch (Throwable) {
            // Ignore cache errors.
        }
    }

    public static function stripThinkingBlocks(string $text): string
    {
        $cleaned = (string) preg_replace('/<think\b[^>]*>.*?<\/think>/is', '', $text);
        $cleaned = (string) preg_replace('/<think\b[^>]*>.*$/is', '', $cleaned);

        return trim($cleaned);
    }

    private function healthCacheKey(): string
    {
        return $this->providerId().'_health:'.md5($this->url());
    }

    private function healthSummaryCacheKey(): string
    {
        return $this->providerId().'_health_summary:'.md5($this->url());
    }

    private function circuitKey(): string
    {
        return $this->providerId().'_circuit_open:'.md5($this->url());
    }
}
