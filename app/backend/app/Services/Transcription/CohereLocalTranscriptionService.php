<?php

namespace App\Services\Transcription;

use App\Exceptions\SubtitleProcessingException;
use App\Models\SubtitleJob;
use App\Services\Audio\TemporaryAudioFile;
use App\Services\Subtitles\ProviderAdmission;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Client for the persistent local Cohere Transcribe 2 FastAPI sidecar.
 * Sends local audio slice bounds directly when running on loopback so no
 * intermediate FFmpeg chunk files or HTTP multipart uploads are needed.
 */
class CohereLocalTranscriptionService implements TranscriptionProvider
{
    private const ADAPTER = 'cohere-local-http';

    private ?string $pinnedProvider = null;

    public function __construct(
        private readonly WordPayloadNormalizer $payloadNormalizer,
    ) {}

    public function providerId(): string
    {
        return $this->pinnedProvider ?? 'cohere_local';
    }

    public function forProvider(string $provider): self
    {
        $target = CohereLanguageSupport::isCohereProvider($provider) ? $provider : 'cohere_local';
        if ($target === $this->providerId()) {
            return $this;
        }

        $service = clone $this;
        $service->pinnedProvider = $target;

        return $service;
    }

    public function defaultModel(): string
    {
        if ($this->pinnedProvider === 'cohere_local_nano') {
            $model = trim((string) config('ai.providers.cohere_local_nano.models.transcription.default', 'cohere-transcribe-2.0-nano'));

            return in_array($model, CohereLanguageSupport::MODELS, true) ? $model : 'cohere-transcribe-2.0-nano';
        }

        if ($this->pinnedProvider === 'cohere_local') {
            $configured = trim((string) config('ai.providers.cohere_local.models.transcription.default', ''));
            if ($configured !== '' && in_array($configured, CohereLanguageSupport::MODELS, true)) {
                return $configured;
            }
        }

        $model = (string) config('subtitles.cohere.model', 'cohere-transcribe-2.0-nano');

        return in_array($model, CohereLanguageSupport::MODELS, true) ? $model : 'cohere-transcribe-2.0-nano';
    }

    public function supportsLanguage(string $sourceLanguage): bool
    {
        return CohereLanguageSupport::supports($sourceLanguage);
    }

    public function supportsDirectAudioSlices(): bool
    {
        $host = strtolower((string) parse_url($this->baseUrl(), PHP_URL_HOST));

        return in_array($host, ['127.0.0.1', 'localhost', '::1', '[::1]'], true);
    }

    public function batchSize(): int
    {
        return max(1, min(128, (int) config('subtitles.cohere.batch_size', 8)));
    }

    public function assertAudioCanBePrepared(TemporaryAudioFile $audio): void
    {
        if (! is_file($audio->path) && ! app()->runningUnitTests()) {
            throw SubtitleProcessingException::transcriptionFailed('Audio file is unavailable for local transcription.', [
                'provider' => $this->providerId(),
                'adapter' => self::ADAPTER,
            ]);
        }
    }

    public function prepareAudio(TemporaryAudioFile $audio): TemporaryAudioFile
    {
        return $audio;
    }

    /**
     * @return array{available: bool, configured: bool, loaded: bool, model: string, backend?: string, device?: string, languages: list<string>}
     */
    public function healthSummary(): array
    {
        $configuredModel = $this->defaultModel();
        $probe = function () use ($configuredModel): array {
            $base = [
                'available' => false,
                'configured' => false,
                'loaded' => false,
                'model' => $configuredModel,
                'languages' => CohereLanguageSupport::CODES,
            ];

            try {
                $response = $this->client(timeoutSeconds: 1)->get($this->baseUrl().'/health');
                if ($response->failed()) {
                    return $base;
                }
                $data = $response->json();
                if (! is_array($data)) {
                    return $base;
                }
                $ok = (bool) ($data['ok'] ?? false);
                $loaded = $ok && (bool) ($data['loaded'] ?? false);
                $summary = [
                    'available' => $ok,
                    'configured' => $ok,
                    'loaded' => $loaded,
                    'model' => $configuredModel,
                    'languages' => CohereLanguageSupport::CODES,
                ];
                if (is_string($data['backend'] ?? null) && $data['backend'] !== '') {
                    $summary['backend'] = $data['backend'];
                }
                if (is_string($data['device'] ?? null) && $data['device'] !== '') {
                    $summary['device'] = $data['device'];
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
            $cached = Cache::remember($this->healthCacheKey(), 5, $probe);
            $cached['model'] = $configuredModel;

            return $cached;
        } catch (Throwable) {
            return $probe();
        }
    }

    /**
     * Perform an uncached /health check to inspect live model residency and the sidecar's loaded model id.
     *
     * @return array{ok: bool, loaded: bool, model: ?string}
     */
    public function liveHealth(): array
    {
        try {
            $response = $this->client(timeoutSeconds: 1)->get($this->baseUrl().'/health');
            if ($response->failed()) {
                return ['ok' => false, 'loaded' => false, 'model' => null];
            }
            $data = $response->json();
            if (! is_array($data)) {
                return ['ok' => false, 'loaded' => false, 'model' => null];
            }
            $ok = (bool) ($data['ok'] ?? false);
            $loaded = $ok && (bool) ($data['loaded'] ?? false);
            $model = is_string($data['model'] ?? null) && trim($data['model']) !== ''
                ? trim($data['model'])
                : null;

            return [
                'ok' => $ok,
                'loaded' => $loaded,
                'model' => $model,
            ];
        } catch (Throwable) {
            return ['ok' => false, 'loaded' => false, 'model' => null];
        }
    }

    public function load(?string $model = null): bool
    {
        $payload = [];
        if (is_string($model) && trim($model) !== '') {
            $payload['model'] = trim($model);
        }

        $timeout = max(5, (int) config('subtitles.cohere.timeout_seconds', 120));

        try {
            $response = $this->client($timeout)->post($this->baseUrl().'/v1/load', $payload);
            $this->clearHealthCache();

            return $response->successful();
        } catch (Throwable) {
            $this->clearHealthCache();

            return false;
        }
    }

    public function unload(): bool
    {
        try {
            $response = $this->client(timeoutSeconds: 10)->post($this->baseUrl().'/v1/unload');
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
        } catch (Throwable) {
            // Ignore cache errors.
        }
    }

    public function transcribeChunk(
        TemporaryAudioFile $audio,
        string $sourceLanguage,
        ?SubtitleJob $job = null,
        ?float $startSeconds = null,
        ?float $endSeconds = null,
    ): array {
        if (! $this->supportsLanguage($sourceLanguage)) {
            throw new SubtitleProcessingException(
                'transcription_language_unsupported',
                'Cohere Transcribe 2 does not support this language.',
                422,
                ['provider' => $this->providerId(), 'source_language' => $sourceLanguage],
            );
        }

        $model = $job?->transcription_model ?: $this->defaultModel();
        $timeout = max(5, (int) config('subtitles.cohere.timeout_seconds', 120));

        try {
            $response = app(ProviderAdmission::class)->run('cohere_local', $job, function () use ($audio, $sourceLanguage, $model, $timeout, $startSeconds, $endSeconds): Response {
                if ($this->supportsDirectAudioSlices()) {
                    $payload = [
                        'audio_path' => $audio->path,
                        'language' => $sourceLanguage,
                        'verbatim' => true,
                        'model' => $model,
                    ];
                    if ($startSeconds !== null && $endSeconds !== null) {
                        $payload['start_seconds'] = $startSeconds;
                        $payload['end_seconds'] = $endSeconds;
                    }
                    $directResponse = $this->client($timeout)->post($this->baseUrl().'/v1/transcribe', $payload);
                    if ($directResponse->status() !== 403) {
                        return $directResponse;
                    }
                }

                return $this->uploadForTranscription($audio, $sourceLanguage, $model, $timeout);
            });
        } catch (ConnectionException $exception) {
            throw SubtitleProcessingException::providerUnavailable(
                'Local Cohere ASR sidecar is unavailable.',
                ['provider' => $this->providerId(), 'adapter' => self::ADAPTER, 'model' => $model],
                $exception,
            );
        }

        if ($response->failed()) {
            $context = ['provider' => $this->providerId(), 'adapter' => self::ADAPTER, 'model' => $model, 'status' => $response->status()];
            if ($response->serverError()) {
                throw SubtitleProcessingException::providerUnavailable('Local Cohere ASR sidecar error.', $context);
            }
            throw SubtitleProcessingException::transcriptionFailed('Local Cohere ASR request failed.', $context);
        }

        $payload = $response->json();
        if (! is_array($payload)) {
            throw SubtitleProcessingException::transcriptionFailed('Local Cohere ASR returned invalid JSON.', [
                'provider' => $this->providerId(),
                'adapter' => self::ADAPTER,
                'model' => $model,
                'reason' => 'invalid_json',
            ]);
        }

        $this->clearHealthCache();

        return $this->payloadNormalizer->normalize($payload, $this->providerId(), self::ADAPTER, $model);
    }

    /**
     * Transcribe multiple time-bounded slices of one local audio file in a single
     * GPU-batched request, falling back cleanly to per-slice transcription when
     * direct local audio slices are unavailable.
     *
     * @param  array<int, array{chunk_index: int, start_seconds: float, end_seconds: float}>  $slices
     * @return array<int, array<string, mixed>>
     */
    public function transcribeBatch(
        TemporaryAudioFile $audio,
        string $sourceLanguage,
        array $slices,
        ?SubtitleJob $job = null,
    ): array {
        if (! $this->supportsLanguage($sourceLanguage)) {
            throw new SubtitleProcessingException(
                'transcription_language_unsupported',
                'Cohere Transcribe 2 does not support this language.',
                422,
                ['provider' => $this->providerId(), 'source_language' => $sourceLanguage],
            );
        }

        if ($slices === []) {
            return [];
        }

        $requestSlices = [];
        foreach (array_values($slices) as $slice) {
            $requestSlices[] = [
                'chunk_index' => (int) $slice['chunk_index'],
                'start_seconds' => (float) $slice['start_seconds'],
                'end_seconds' => (float) $slice['end_seconds'],
            ];
        }

        if (! $this->supportsDirectAudioSlices()) {
            return $this->transcribeSlicesSequentially($audio, $sourceLanguage, $requestSlices, $job);
        }

        $model = $job?->transcription_model ?: $this->defaultModel();
        $timeout = max(5, (int) config('subtitles.cohere.timeout_seconds', 120));

        try {
            $response = app(ProviderAdmission::class)->run('cohere_local', $job, function () use ($audio, $sourceLanguage, $model, $timeout, $requestSlices): Response {
                return $this->client($timeout)->post($this->baseUrl().'/v1/transcribe-batch', [
                    'audio_path' => $audio->path,
                    'language' => $sourceLanguage,
                    'verbatim' => true,
                    'model' => $model,
                    'slices' => $requestSlices,
                ]);
            });
        } catch (ConnectionException $exception) {
            throw SubtitleProcessingException::providerUnavailable(
                'Local Cohere ASR sidecar is unavailable.',
                ['provider' => $this->providerId(), 'adapter' => self::ADAPTER, 'model' => $model],
                $exception,
            );
        }

        if ($response->status() === 403) {
            return $this->transcribeSlicesSequentially($audio, $sourceLanguage, $requestSlices, $job);
        }

        if ($response->failed()) {
            $context = ['provider' => $this->providerId(), 'adapter' => self::ADAPTER, 'model' => $model, 'status' => $response->status()];
            if ($response->serverError()) {
                throw SubtitleProcessingException::providerUnavailable('Local Cohere ASR batch sidecar error.', $context);
            }
            throw SubtitleProcessingException::transcriptionFailed('Local Cohere ASR batch request failed.', $context);
        }

        $payload = $response->json();
        $rawResults = is_array($payload) ? ($payload['results'] ?? null) : null;
        if (! is_array($rawResults)) {
            throw SubtitleProcessingException::transcriptionFailed('Local Cohere ASR batch returned invalid JSON.', [
                'provider' => $this->providerId(),
                'adapter' => self::ADAPTER,
                'model' => $model,
                'reason' => 'invalid_json',
            ]);
        }

        $normalizedByIndex = [];
        foreach ($rawResults as $row) {
            if (! is_array($row) || ! is_int($row['chunk_index'] ?? null) || ! is_array($row['payload'] ?? null)) {
                throw SubtitleProcessingException::transcriptionFailed('Local Cohere ASR batch returned malformed slice result.', [
                    'provider' => $this->providerId(),
                    'adapter' => self::ADAPTER,
                    'model' => $model,
                    'reason' => 'invalid_batch_item',
                ]);
            }

            $chunkIndex = $row['chunk_index'];
            $normalizedByIndex[$chunkIndex] = $this->payloadNormalizer->normalize(
                $row['payload'],
                $this->providerId(),
                self::ADAPTER,
                $model,
                ['chunk_index' => $chunkIndex],
            );
        }

        $ordered = [];
        foreach ($requestSlices as $slice) {
            $chunkIndex = $slice['chunk_index'];
            if (! array_key_exists($chunkIndex, $normalizedByIndex)) {
                throw SubtitleProcessingException::transcriptionFailed('Local Cohere ASR batch response omitted a requested slice.', [
                    'provider' => $this->providerId(),
                    'adapter' => self::ADAPTER,
                    'model' => $model,
                    'reason' => 'incomplete_batch_results',
                    'chunk_index' => $chunkIndex,
                ]);
            }
            $ordered[$chunkIndex] = $normalizedByIndex[$chunkIndex];
        }

        $this->clearHealthCache();

        return $ordered;
    }

    /**
     * @param  list<array{chunk_index: int, start_seconds: float, end_seconds: float}>  $slices
     * @return array<int, array<string, mixed>>
     */
    private function transcribeSlicesSequentially(
        TemporaryAudioFile $audio,
        string $sourceLanguage,
        array $slices,
        ?SubtitleJob $job,
    ): array {
        $results = [];
        foreach ($slices as $slice) {
            $chunkIndex = $slice['chunk_index'];
            $results[$chunkIndex] = $this->transcribeChunk(
                audio: $audio,
                sourceLanguage: $sourceLanguage,
                job: $job,
                startSeconds: $slice['start_seconds'],
                endSeconds: $slice['end_seconds'],
            );
        }

        return $results;
    }

    private function uploadForTranscription(
        TemporaryAudioFile $audio,
        string $sourceLanguage,
        string $model,
        int $timeout,
    ): Response {
        $stream = fopen($audio->path, 'rb');
        if ($stream === false) {
            throw SubtitleProcessingException::transcriptionFailed('Audio file could not be opened for Cohere upload.', [
                'provider' => $this->providerId(),
                'adapter' => self::ADAPTER,
                'model' => $model,
            ]);
        }

        try {
            return $this->client($timeout)
                ->attach('file', $stream, basename($audio->path), ['Content-Type' => $audio->mimeType])
                ->post($this->baseUrl().'/v1/transcribe/upload', [
                    'language' => $sourceLanguage,
                    'verbatim' => 'true',
                    'model' => $model,
                ]);
        } finally {
            fclose($stream);
        }
    }

    private function healthCacheKey(): string
    {
        return 'cohere_local_health:'.md5($this->baseUrl());
    }

    private function baseUrl(): string
    {
        $providerUrl = trim((string) config('ai.providers.'.$this->providerId().'.url', ''));
        $fallbackUrl = trim((string) config('subtitles.cohere.url', 'http://127.0.0.1:8787'));
        $url = $providerUrl !== '' ? $providerUrl : ($fallbackUrl !== '' ? $fallbackUrl : 'http://127.0.0.1:8787');

        // When Settings stores http://127.0.0.1:8787 and the backend runs in Docker (COHERE_ASR_URL uses host.docker.internal),
        // route loopback URLs through host.docker.internal so container HTTP requests reach the host sidecar.
        $fallbackHost = strtolower((string) parse_url($fallbackUrl, PHP_URL_HOST));
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        if ($fallbackHost === 'host.docker.internal' && in_array($host, ['127.0.0.1', 'localhost', '::1', '[::1]'], true)) {
            $parts = parse_url($url);
            if (is_array($parts)) {
                $scheme = $parts['scheme'] ?? 'http';
                $port = isset($parts['port']) ? ':'.$parts['port'] : '';
                $path = $parts['path'] ?? '';
                $url = "{$scheme}://host.docker.internal{$port}{$path}";
            }
        }

        return rtrim($url, '/');
    }

    private function client(int $timeoutSeconds): PendingRequest
    {
        $request = Http::timeout($timeoutSeconds)->connectTimeout(1);
        $providerToken = config('ai.providers.'.$this->providerId().'.key');
        $token = is_string($providerToken) && trim($providerToken) !== ''
            ? $providerToken
            : config('subtitles.cohere.token');
        if (is_string($token) && trim($token) !== '') {
            $request = $request->withToken(trim($token));
        }

        return $request;
    }
}
