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

    public function isEnabled(): bool
    {
        return (bool) config('subtitles.two_speed.local_translator.enabled', false);
    }

    public function url(): string
    {
        return rtrim(trim((string) config('subtitles.two_speed.local_translator.url', 'http://127.0.0.1:8788/v1')), '/');
    }

    public function model(): string
    {
        $configured = trim((string) config('subtitles.two_speed.local_translator.model', 'Qwen3-1.7B-Q4_K_M'));

        return $configured !== '' ? $configured : 'Qwen3-1.7B-Q4_K_M';
    }

    public function hasValidLoopbackUrl(): bool
    {
        $url = $this->url();

        return $url !== '' && ProviderEndpointUrl::isValid($url) && ProviderEndpointUrl::isLoopback($url);
    }

    public function healthUrl(): string
    {
        $base = (string) preg_replace('#/v1$#i', '', $this->url());

        return rtrim($base, '/').'/health';
    }

    public function chatCompletionsUrl(): string
    {
        return $this->url().'/chat/completions';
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
                    $ok = (bool) $data['ok'];
                    $loaded = array_key_exists('loaded', $data) ? (bool) $data['loaded'] : true;

                    return $ok && $loaded;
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
                ['provider' => self::PROVIDER_ID, 'adapter' => self::ADAPTER, 'reason' => 'invalid_loopback_url'],
            );
        }

        $model = $this->model();
        $timeout = max(2, (int) config('subtitles.two_speed.local_translator.timeout_seconds', 30));
        $payload = [
            'model' => $model,
            'messages' => [
                ['role' => 'system', 'content' => $instructions],
                ['role' => 'user', 'content' => $prompt],
            ],
            'temperature' => 0,
            'stream' => false,
        ];

        if ((bool) config('subtitles.two_speed.local_translator.disable_thinking', true)) {
            $payload['chat_template_kwargs'] = ['enable_thinking' => false];
        }

        try {
            $response = app(ProviderAdmission::class)->run(self::PROVIDER_ID, $job, function () use ($payload, $timeout): Response {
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
                    'provider' => self::PROVIDER_ID,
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
                    'provider' => self::PROVIDER_ID,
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
                    'provider' => self::PROVIDER_ID,
                    'adapter' => self::ADAPTER,
                    'model' => $model,
                    'reason' => 'invalid_response',
                ],
            );
        }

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
        return 'local_fast_translator_health:'.md5($this->url());
    }

    private function circuitKey(): string
    {
        return 'local_fast_translator_circuit_open:'.md5($this->url());
    }
}
