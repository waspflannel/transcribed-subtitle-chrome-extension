<?php

namespace App\Services\Transcription;

use App\Exceptions\SubtitleProcessingException;
use App\Models\SubtitleJob;
use App\Services\Audio\TemporaryAudioFile;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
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

    public function __construct(
        private readonly WordPayloadNormalizer $payloadNormalizer,
    ) {}

    public function providerId(): string
    {
        return 'cohere_local';
    }

    public function defaultModel(): string
    {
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

        return in_array($host, ['127.0.0.1', 'localhost', '::1'], true);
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
     * @return array{available: bool, configured: bool, model: string, backend?: string, device?: string, languages: list<string>}
     */
    public function healthSummary(): array
    {
        $configuredModel = $this->defaultModel();
        $base = [
            'available' => false,
            'configured' => false,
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
            $loaded = (bool) ($data['loaded'] ?? false);
            $summary = [
                'available' => $ok,
                'configured' => $ok && $loaded,
                'model' => is_string($data['model'] ?? null) && $data['model'] !== '' ? $data['model'] : $configuredModel,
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
            if ($this->supportsDirectAudioSlices() && $startSeconds !== null && $endSeconds !== null) {
                $response = $this->client($timeout)->post($this->baseUrl().'/v1/transcribe', [
                    'audio_path' => $audio->path,
                    'language' => $sourceLanguage,
                    'start_seconds' => $startSeconds,
                    'end_seconds' => $endSeconds,
                    'verbatim' => true,
                ]);
            } elseif ($this->supportsDirectAudioSlices()) {
                $response = $this->client($timeout)->post($this->baseUrl().'/v1/transcribe', [
                    'audio_path' => $audio->path,
                    'language' => $sourceLanguage,
                    'verbatim' => true,
                ]);
            } else {
                $stream = fopen($audio->path, 'rb');
                if ($stream === false) {
                    throw SubtitleProcessingException::transcriptionFailed('Audio file could not be opened for Cohere upload.', [
                        'provider' => $this->providerId(),
                        'adapter' => self::ADAPTER,
                    ]);
                }
                try {
                    $response = $this->client($timeout)
                        ->attach('file', $stream, basename($audio->path), ['Content-Type' => $audio->mimeType])
                        ->post($this->baseUrl().'/v1/transcribe/upload', [
                            'language' => $sourceLanguage,
                            'verbatim' => 'true',
                        ]);
                } finally {
                    fclose($stream);
                }
            }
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

        return $this->payloadNormalizer->normalize($payload, $this->providerId(), self::ADAPTER, $model);
    }

    /**
     * @param  list<array{chunkIndex: int, startSeconds: float, endSeconds: float}>  $slices
     * @return array<int, array<string, mixed>>
     */
    public function transcribeBatch(TemporaryAudioFile $audio, array $slices, string $sourceLanguage, ?SubtitleJob $job = null): array
    {
        if ($slices === []) {
            return [];
        }

        $model = $job?->transcription_model ?: $this->defaultModel();
        $timeout = max(5, (int) config('subtitles.cohere.timeout_seconds', 120));

        try {
            $response = $this->client($timeout)->post($this->baseUrl().'/v1/transcribe-batch', [
                'audio_path' => $audio->path,
                'language' => $sourceLanguage,
                'verbatim' => true,
                'slices' => array_map(fn (array $slice): array => [
                    'chunk_index' => $slice['chunkIndex'],
                    'start_seconds' => $slice['startSeconds'],
                    'end_seconds' => $slice['endSeconds'],
                ], $slices),
            ]);
        } catch (ConnectionException $exception) {
            throw SubtitleProcessingException::providerUnavailable(
                'Local Cohere ASR sidecar is unavailable.',
                ['provider' => $this->providerId(), 'adapter' => self::ADAPTER, 'model' => $model],
                $exception,
            );
        }

        if ($response->failed()) {
            throw SubtitleProcessingException::transcriptionFailed('Local Cohere ASR batch request failed.', [
                'provider' => $this->providerId(),
                'adapter' => self::ADAPTER,
                'model' => $model,
                'status' => $response->status(),
            ]);
        }

        $results = [];
        foreach ((array) $response->json('results', []) as $row) {
            if (! is_array($row) || ! is_int($row['chunk_index'] ?? null) || ! is_array($row['payload'] ?? null)) {
                continue;
            }
            $results[$row['chunk_index']] = $this->payloadNormalizer->normalize(
                $row['payload'],
                $this->providerId(),
                self::ADAPTER,
                $model,
            );
        }

        return $results;
    }

    private function baseUrl(): string
    {
        return rtrim(trim((string) config('subtitles.cohere.url', 'http://127.0.0.1:8787')), '/');
    }

    private function client(int $timeoutSeconds): PendingRequest
    {
        $request = Http::timeout($timeoutSeconds)->connectTimeout(1);
        $token = config('subtitles.cohere.token');
        if (is_string($token) && trim($token) !== '') {
            $request = $request->withToken(trim($token));
        }

        return $request;
    }
}
