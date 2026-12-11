<?php

namespace App\Services\Transcription;

use App\Exceptions\SubtitleProcessingException;
use App\Models\SubtitleJob;
use App\Services\Audio\ElevenLabsScribeAudioPreparer;
use App\Services\Audio\TemporaryAudioFile;
use App\Services\Languages\LanguageCatalog;
use App\Services\Subtitles\ProviderAdmission;
use App\Support\ProviderEndpointUrl;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\TransferException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Throwable;

class GeminiTranscribeService implements TranscriptionProvider
{
    private const ADAPTER = 'gemini-transcribe-http';

    private const DEFAULT_BASE_URL = 'https://generativelanguage.googleapis.com';

    private const MAX_INLINE_BYTES = 15 * 1024 * 1024;

    private const SUPPORTED_AUDIO_MIMES = [
        'audio/aac',
        'audio/flac',
        'audio/m4a',
        'audio/mp3',
        'audio/mp4',
        'audio/mpeg',
        'audio/ogg',
        'audio/wav',
        'audio/webm',
        'audio/x-flac',
        'audio/x-m4a',
        'audio/x-wav',
    ];

    public function __construct(
        private readonly ElevenLabsScribeAudioPreparer $audioPreparer,
        private readonly WordPayloadNormalizer $payloadNormalizer,
    ) {}

    public function providerId(): string
    {
        return 'gemini_transcribe';
    }

    public function defaultModel(): string
    {
        $model = trim((string) config('ai.providers.gemini_transcribe.models.transcription.default', 'gemini-transcribe-1'));

        return $model !== '' ? $model : 'gemini-transcribe-1';
    }

    public function supportsLanguage(string $sourceLanguage): bool
    {
        return true;
    }

    public function supportsDirectAudioSlices(): bool
    {
        return false;
    }

    public function assertAudioCanBePrepared(TemporaryAudioFile $audio): void
    {
        $this->geminiConfig();
        $this->assertSupportedAudioMime($audio);
    }

    public function prepareAudio(TemporaryAudioFile $audio): TemporaryAudioFile
    {
        $this->assertAudioCanBePrepared($audio);

        return $this->audioPreparer->prepare($audio);
    }

    /**
     * @return array<string, mixed>
     */
    public function transcribeChunk(
        TemporaryAudioFile $audio,
        string $sourceLanguage,
        ?SubtitleJob $job = null,
        ?float $startSeconds = null,
        ?float $endSeconds = null,
    ): array {
        $this->assertSupportedAudioMime($audio);

        ['apiKey' => $apiKey, 'model' => $model, 'baseUrl' => $baseUrl] = $this->geminiConfig();
        $model = $job?->transcription_model ?: $model;
        $endpoint = $this->interactionsUrl($baseUrl);

        $resolved = ProviderEndpointUrl::resolveAndValidate($endpoint);
        if ($resolved === false) {
            throw SubtitleProcessingException::transcriptionFailed('Gemini Transcribe URL failed security validation.', [
                'provider' => $this->providerId(),
                'adapter' => self::ADAPTER,
                'model' => $model,
            ]);
        }

        $mimeType = $this->normalizedMimeType($audio->mimeType);
        $timeout = max(10, (int) config('subtitles.transcription.timeout_seconds', 600));
        $transcriptionConfig = $this->buildTranscriptionConfig($sourceLanguage);

        try {
            $audioInput = $this->buildAudioInput($audio, $mimeType, $baseUrl, $apiKey, $timeout, $model, $resolved);
            $requestPayload = [
                'model' => $model,
                'input' => [$audioInput],
                'generation_config' => [
                    'transcription_config' => $transcriptionConfig,
                ],
                'store' => false,
            ];

            $response = app(ProviderAdmission::class)->run($this->providerId(), $job, function () use ($endpoint, $apiKey, $timeout, $resolved, $requestPayload): Response {
                $request = Http::timeout($timeout)
                    ->withoutRedirecting()
                    ->acceptJson()
                    ->withHeaders([
                        'x-goog-api-key' => $apiKey,
                    ]);

                if (is_array($resolved)) {
                    $request = $request->withOptions([
                        'curl' => [
                            CURLOPT_RESOLVE => ["{$resolved['host']}:{$resolved['port']}:{$resolved['ip']}"],
                        ],
                    ]);
                }

                return $request->post($endpoint, $requestPayload);
            });
        } catch (ConnectionException $exception) {
            throw SubtitleProcessingException::providerUnavailable(
                context: [
                    'provider' => $this->providerId(),
                    'adapter' => self::ADAPTER,
                    'model' => $model,
                ],
                previous: $exception,
            );
        } catch (SubtitleProcessingException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            throw SubtitleProcessingException::transcriptionFailed(
                context: [
                    'provider' => $this->providerId(),
                    'adapter' => self::ADAPTER,
                    'model' => $model,
                    'exception' => $exception::class,
                ],
                previous: $exception,
            );
        }

        return $this->validateAndNormalizeResponse($response, $model);
    }

    /**
     * Transcribe multiple audio slices concurrently over a shared HTTP/2 connection
     * pool for inline payloads (<= MAX_INLINE_BYTES), falling back to transcribeChunk()
     * for oversized slices that require the Gemini Files API.
     *
     * @param  list<array{chunkIndex: int, audio: TemporaryAudioFile, startSeconds?: ?float, endSeconds?: ?float}>  $slices
     * @return array<int, array<string, mixed>>
     */
    public function transcribeChunksPool(
        array $slices,
        string $sourceLanguage,
        ?SubtitleJob $job = null,
    ): array {
        if ($slices === []) {
            return [];
        }

        ['apiKey' => $apiKey, 'model' => $defaultModel, 'baseUrl' => $baseUrl] = $this->geminiConfig();
        $model = $job?->transcription_model ?: $defaultModel;
        $endpoint = $this->interactionsUrl($baseUrl);

        $resolved = ProviderEndpointUrl::resolveAndValidate($endpoint);
        if ($resolved === false) {
            throw SubtitleProcessingException::transcriptionFailed('Gemini Transcribe URL failed security validation.', [
                'provider' => $this->providerId(),
                'adapter' => self::ADAPTER,
                'model' => $model,
            ]);
        }

        $timeout = max(10, (int) config('subtitles.transcription.timeout_seconds', 600));
        $transcriptionConfig = $this->buildTranscriptionConfig($sourceLanguage);

        $inlinePayloads = [];
        $oversizedSlices = [];

        foreach ($slices as $slice) {
            $chunkIndex = (int) $slice['chunkIndex'];
            $audio = $slice['audio'];
            $this->assertSupportedAudioMime($audio);

            $bytes = @file_get_contents($audio->path);
            if (! is_string($bytes) || $bytes === '') {
                throw SubtitleProcessingException::transcriptionFailed('Audio file is unavailable for transcription.', [
                    'provider' => $this->providerId(),
                    'adapter' => self::ADAPTER,
                    'model' => $model,
                    'reason' => 'unreadable_audio',
                ]);
            }

            if (strlen($bytes) > self::MAX_INLINE_BYTES) {
                $oversizedSlices[$chunkIndex] = $slice;

                continue;
            }

            $inlinePayloads[$chunkIndex] = [
                'model' => $model,
                'input' => [[
                    'type' => 'audio',
                    'data' => base64_encode($bytes),
                    'mime_type' => $this->normalizedMimeType($audio->mimeType),
                ]],
                'generation_config' => [
                    'transcription_config' => $transcriptionConfig,
                ],
                'store' => false,
            ];
        }

        $poolResponses = [];
        if ($inlinePayloads !== []) {
            try {
                $poolResponses = app(ProviderAdmission::class)->run(
                    $this->providerId(),
                    $job,
                    function () use ($inlinePayloads, $endpoint, $apiKey, $timeout, $resolved): array {
                        return Http::pool(function (Pool $pool) use ($inlinePayloads, $endpoint, $apiKey, $timeout, $resolved): void {
                            foreach ($inlinePayloads as $chunkIndex => $requestPayload) {
                                $request = $pool->as('chunk_'.$chunkIndex)
                                    ->timeout($timeout)
                                    ->withoutRedirecting()
                                    ->acceptJson()
                                    ->withHeaders([
                                        'x-goog-api-key' => $apiKey,
                                    ]);

                                if (is_array($resolved)) {
                                    $request = $request->withOptions([
                                        'curl' => [
                                            CURLOPT_RESOLVE => ["{$resolved['host']}:{$resolved['port']}:{$resolved['ip']}"],
                                        ],
                                    ]);
                                }

                                $request->post($endpoint, $requestPayload);
                            }
                        });
                    },
                );
            } catch (ConnectionException|ConnectException|TransferException $exception) {
                throw SubtitleProcessingException::providerUnavailable(
                    context: [
                        'provider' => $this->providerId(),
                        'adapter' => self::ADAPTER,
                        'model' => $model,
                    ],
                    previous: $exception,
                );
            } catch (SubtitleProcessingException $exception) {
                throw $exception;
            } catch (Throwable $exception) {
                throw SubtitleProcessingException::transcriptionFailed(
                    context: [
                        'provider' => $this->providerId(),
                        'adapter' => self::ADAPTER,
                        'model' => $model,
                        'exception' => $exception::class,
                    ],
                    previous: $exception,
                );
            }
        }

        $results = [];
        foreach ($slices as $slice) {
            $chunkIndex = (int) $slice['chunkIndex'];

            if (isset($oversizedSlices[$chunkIndex])) {
                $results[$chunkIndex] = $this->transcribeChunk(
                    audio: $slice['audio'],
                    sourceLanguage: $sourceLanguage,
                    job: $job,
                    startSeconds: $slice['startSeconds'] ?? null,
                    endSeconds: $slice['endSeconds'] ?? null,
                );

                continue;
            }

            $poolItem = $poolResponses['chunk_'.$chunkIndex] ?? null;
            if ($poolItem instanceof ConnectionException || $poolItem instanceof ConnectException || $poolItem instanceof TransferException) {
                throw SubtitleProcessingException::providerUnavailable(
                    context: [
                        'provider' => $this->providerId(),
                        'adapter' => self::ADAPTER,
                        'model' => $model,
                    ],
                    previous: $poolItem,
                );
            }
            if ($poolItem instanceof SubtitleProcessingException) {
                throw $poolItem;
            }
            if ($poolItem instanceof Throwable) {
                throw SubtitleProcessingException::transcriptionFailed(
                    context: [
                        'provider' => $this->providerId(),
                        'adapter' => self::ADAPTER,
                        'model' => $model,
                        'exception' => $poolItem::class,
                    ],
                    previous: $poolItem,
                );
            }
            if (! $poolItem instanceof Response) {
                throw SubtitleProcessingException::transcriptionFailed('Gemini Transcribe pool request did not return a response.', [
                    'provider' => $this->providerId(),
                    'adapter' => self::ADAPTER,
                    'model' => $model,
                ]);
            }

            $results[$chunkIndex] = $this->validateAndNormalizeResponse($poolItem, $model);
        }

        return $results;
    }

    /**
     * @return array<string, mixed>
     */
    private function buildTranscriptionConfig(string $sourceLanguage): array
    {
        $transcriptionConfig = [
            'mode' => [
                'type' => 'verbatim',
                'timestamp_granularities' => ['word'],
            ],
        ];
        if ($sourceLanguage !== 'auto') {
            $iso = LanguageCatalog::iso639_1($sourceLanguage);
            if ($iso !== null) {
                $transcriptionConfig['language_codes'] = [$iso];
            }
        }

        return $transcriptionConfig;
    }

    /**
     * @return array{language_code?: string, language_probability?: float, words: array<int, array{text: string, type: string, start?: float, end?: float, logprob?: float}>}
     */
    private function validateAndNormalizeResponse(Response $response, string $model): array
    {
        if ($response->failed()) {
            $context = [
                'provider' => $this->providerId(),
                'adapter' => self::ADAPTER,
                'model' => $model,
                'status' => $response->status(),
            ];
            if ($response->status() === 429) {
                throw SubtitleProcessingException::rateLimited(context: $context);
            }
            if ($response->serverError()) {
                throw SubtitleProcessingException::providerUnavailable(context: $context);
            }

            throw SubtitleProcessingException::transcriptionFailed('Gemini Transcribe request failed.', $context);
        }

        $body = $response->json();
        if (! is_array($body)) {
            throw SubtitleProcessingException::transcriptionFailed('Gemini Transcribe returned invalid JSON.', [
                'provider' => $this->providerId(),
                'adapter' => self::ADAPTER,
                'model' => $model,
                'reason' => 'invalid_json',
            ]);
        }

        return $this->normalizedPayload($body, $model);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array{language_code?: string, language_probability?: float, words: array<int, array{text: string, type: string, start?: float, end?: float, logprob?: float}>}
     */
    private function normalizedPayload(array $payload, string $model): array
    {
        $rawAnnotations = $this->extractWordAnnotations($payload);
        $normalizedWords = [];
        $detectedLanguage = $this->extractDetectedLanguage($payload);

        foreach ($rawAnnotations as $index => $annotation) {
            if (! is_array($annotation)) {
                continue;
            }

            $rawText = $annotation['text'] ?? $annotation['word'] ?? null;
            if (! is_string($rawText)) {
                continue;
            }
            $text = trim($rawText);
            if ($text === '') {
                continue;
            }

            if ($detectedLanguage === null) {
                $wordLang = $annotation['language_code'] ?? $annotation['languageCode'] ?? null;
                if (is_string($wordLang) && trim($wordLang) !== '') {
                    $detectedLanguage = trim($wordLang);
                }
            }

            $start = $this->parseOffsetSeconds(
                $annotation['start_offset'] ?? $annotation['startOffset'] ?? $annotation['start'] ?? null,
            );
            $end = $this->parseOffsetSeconds(
                $annotation['end_offset'] ?? $annotation['endOffset'] ?? $annotation['end'] ?? null,
            );

            if ($start === null || $end === null || $start < 0 || $end < $start) {
                throw SubtitleProcessingException::transcriptionFailed('Transcription provider returned an invalid response.', [
                    'provider' => $this->providerId(),
                    'adapter' => self::ADAPTER,
                    'model' => $model,
                    'reason' => 'invalid_word_timing',
                    'word_index' => $index,
                ]);
            }

            $word = [
                'text' => $text,
                'type' => 'word',
                'start' => $start,
                'end' => $end,
            ];

            $normalizedWords[] = $word;
        }

        if ($normalizedWords === [] && $this->extractTranscriptText($payload) !== '') {
            throw SubtitleProcessingException::transcriptionFailed('Gemini Transcribe response is missing word timestamps.', [
                'provider' => $this->providerId(),
                'adapter' => self::ADAPTER,
                'model' => $model,
                'reason' => 'missing_words',
            ]);
        }

        $result = ['words' => $normalizedWords];
        if ($detectedLanguage !== null) {
            $result['language_code'] = $detectedLanguage;
        }

        return $this->payloadNormalizer->normalize(
            $result,
            $this->providerId(),
            self::ADAPTER,
            $model,
        );
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return list<array<string, mixed>>
     */
    private function extractWordAnnotations(array $payload): array
    {
        $words = [];

        if (is_array($payload['steps'] ?? null)) {
            foreach ($payload['steps'] as $step) {
                if (! is_array($step) || ! is_array($step['content'] ?? null)) {
                    continue;
                }
                foreach ($step['content'] as $content) {
                    if (! is_array($content) || ! is_array($content['annotations'] ?? null)) {
                        continue;
                    }
                    foreach ($content['annotations'] as $annotation) {
                        if ($this->isWordAnnotation($annotation)) {
                            $words[] = $annotation;
                        }
                    }
                }
            }
        }

        if ($words === [] && is_array($payload['outputs'] ?? null)) {
            foreach ($payload['outputs'] as $output) {
                if (! is_array($output)) {
                    continue;
                }
                if (is_array($output['annotations'] ?? null)) {
                    foreach ($output['annotations'] as $annotation) {
                        if ($this->isWordAnnotation($annotation)) {
                            $words[] = $annotation;
                        }
                    }
                }
            }
        }

        if ($words === [] && is_array($payload['metadata']['annotations'] ?? null)) {
            foreach ($payload['metadata']['annotations'] as $annotation) {
                if ($this->isWordAnnotation($annotation)) {
                    $words[] = $annotation;
                }
            }
        }

        if ($words === [] && is_array($payload['words'] ?? null) && array_is_list($payload['words'])) {
            foreach ($payload['words'] as $annotation) {
                if ($this->isWordAnnotation($annotation)) {
                    $words[] = $annotation;
                }
            }
        }

        return $words;
    }

    private function isWordAnnotation(mixed $annotation): bool
    {
        if (! is_array($annotation)) {
            return false;
        }

        $type = $annotation['type'] ?? null;
        if (is_string($type) && $type !== '' && ! in_array($type, ['word_info', 'word'], true)) {
            return false;
        }

        return is_string($annotation['text'] ?? $annotation['word'] ?? null);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function extractTranscriptText(array $payload): string
    {
        foreach (['output_text', 'outputText', 'text', 'transcript'] as $key) {
            if (is_string($payload[$key] ?? null) && trim($payload[$key]) !== '') {
                return trim($payload[$key]);
            }
        }

        if (is_array($payload['outputs'] ?? null)) {
            foreach ($payload['outputs'] as $output) {
                if (is_array($output) && is_string($output['text'] ?? null) && trim($output['text']) !== '') {
                    return trim($output['text']);
                }
            }
        }

        return '';
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function extractDetectedLanguage(array $payload): ?string
    {
        $candidates = [
            $payload['language_code'] ?? null,
            $payload['languageCode'] ?? null,
            $payload['detected_language'] ?? null,
            $payload['language'] ?? null,
            $payload['metadata']['language_code'] ?? null,
            $payload['metadata']['languageCode'] ?? null,
        ];

        foreach ($candidates as $candidate) {
            if (is_string($candidate) && trim($candidate) !== '') {
                return trim($candidate);
            }
        }

        return null;
    }

    private function parseOffsetSeconds(mixed $value): ?float
    {
        if (is_int($value) || is_float($value)) {
            $float = (float) $value;

            return is_finite($float) ? $float : null;
        }

        if (is_string($value)) {
            $trimmed = trim($value);
            if ($trimmed === '') {
                return null;
            }
            if (str_ends_with($trimmed, 's')) {
                $trimmed = substr($trimmed, 0, -1);
            }
            if (is_numeric($trimmed)) {
                $float = (float) $trimmed;

                return is_finite($float) ? $float : null;
            }

            return null;
        }

        if (is_array($value)) {
            $seconds = $value['seconds'] ?? 0;
            $nanos = $value['nanos'] ?? 0;
            if (is_numeric($seconds) && is_numeric($nanos)) {
                $float = (float) $seconds + ((float) $nanos / 1_000_000_000);

                return is_finite($float) ? $float : null;
            }
        }

        return null;
    }

    /**
     * @param  array{host: string, port: int, ip: string}|null  $resolved
     * @return array<string, string>
     */
    private function buildAudioInput(
        TemporaryAudioFile $audio,
        string $mimeType,
        string $baseUrl,
        string $apiKey,
        int $timeout,
        string $model,
        ?array $resolved,
    ): array {
        $bytes = @file_get_contents($audio->path);
        if (! is_string($bytes) || $bytes === '') {
            throw SubtitleProcessingException::transcriptionFailed('Audio file is unavailable for transcription.', [
                'provider' => $this->providerId(),
                'adapter' => self::ADAPTER,
                'model' => $model,
                'reason' => 'unreadable_audio',
            ]);
        }

        if (strlen($bytes) <= self::MAX_INLINE_BYTES) {
            return [
                'type' => 'audio',
                'data' => base64_encode($bytes),
                'mime_type' => $mimeType,
            ];
        }

        $uploadUrl = $this->filesUploadUrl($baseUrl);
        $request = Http::timeout($timeout)
            ->withoutRedirecting()
            ->acceptJson()
            ->withHeaders([
                'x-goog-api-key' => $apiKey,
                'X-Goog-Upload-Protocol' => 'raw',
            ]);

        if (is_array($resolved)) {
            $request = $request->withOptions([
                'curl' => [
                    CURLOPT_RESOLVE => ["{$resolved['host']}:{$resolved['port']}:{$resolved['ip']}"],
                ],
            ]);
        }

        $uploadResponse = $request->withBody($bytes, $mimeType)->post($uploadUrl);
        if ($uploadResponse->failed()) {
            throw SubtitleProcessingException::transcriptionFailed('Failed to upload audio to Gemini Files API.', [
                'provider' => $this->providerId(),
                'adapter' => self::ADAPTER,
                'model' => $model,
                'status' => $uploadResponse->status(),
            ]);
        }

        $fileUri = $uploadResponse->json('file.uri') ?? $uploadResponse->json('uri');
        if (! is_string($fileUri) || trim($fileUri) === '') {
            throw SubtitleProcessingException::transcriptionFailed('Gemini Files API did not return a file URI.', [
                'provider' => $this->providerId(),
                'adapter' => self::ADAPTER,
                'model' => $model,
                'reason' => 'missing_file_uri',
            ]);
        }

        return [
            'type' => 'audio',
            'uri' => trim($fileUri),
            'mime_type' => $mimeType,
        ];
    }

    /**
     * @return array{apiKey: string, model: string, baseUrl: string}
     */
    private function geminiConfig(): array
    {
        $apiKey = config('ai.providers.gemini_transcribe.key');
        if (! is_string($apiKey) || trim($apiKey) === '') {
            throw SubtitleProcessingException::transcriptionFailed('Gemini Transcribe API key is not configured.', [
                'provider' => $this->providerId(),
                'adapter' => self::ADAPTER,
            ]);
        }

        $baseUrl = config('ai.providers.gemini_transcribe.url')
            ?: config('ai.providers.gemini.url')
            ?: self::DEFAULT_BASE_URL;

        return [
            'apiKey' => trim($apiKey),
            'model' => $this->defaultModel(),
            'baseUrl' => trim((string) $baseUrl),
        ];
    }

    private function interactionsUrl(string $baseUrl): string
    {
        $base = rtrim($baseUrl, '/');
        $base = preg_replace('#/v1(?:beta)?$#i', '', $base) ?: $base;

        return $base.'/v1beta/interactions';
    }

    private function filesUploadUrl(string $baseUrl): string
    {
        $base = rtrim($baseUrl, '/');
        $base = preg_replace('#/v1(?:beta)?$#i', '', $base) ?: $base;

        return $base.'/upload/v1beta/files';
    }

    private function assertSupportedAudioMime(TemporaryAudioFile $audio): void
    {
        $mime = strtolower(trim(explode(';', $audio->mimeType)[0]));

        if (! in_array($mime, self::SUPPORTED_AUDIO_MIMES, true)) {
            throw SubtitleProcessingException::transcriptionFailed('Audio format is not supported by Gemini Transcribe.', [
                'provider' => $this->providerId(),
                'adapter' => self::ADAPTER,
                'mime_type' => $mime,
            ]);
        }
    }

    private function normalizedMimeType(string $mimeType): string
    {
        $mime = strtolower(trim(explode(';', $mimeType)[0]));

        return match ($mime) {
            'audio/x-flac' => 'audio/flac',
            'audio/x-wav' => 'audio/wav',
            'audio/x-m4a', 'audio/m4a' => 'audio/mp4',
            default => $mime !== '' ? $mime : 'audio/flac',
        };
    }
}
