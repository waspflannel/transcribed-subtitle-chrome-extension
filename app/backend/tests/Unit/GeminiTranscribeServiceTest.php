<?php

namespace Tests\Unit;

use App\Exceptions\SubtitleProcessingException;
use App\Services\Audio\TemporaryAudioFile;
use App\Services\Transcription\GeminiTranscribeService;
use App\Services\Transcription\TranscriptionProviderResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class GeminiTranscribeServiceTest extends TestCase
{
    use RefreshDatabase;

    public function test_transcribes_chunk_via_interactions_api_and_normalizes_word_annotations(): void
    {
        config([
            'ai.providers.gemini_transcribe.key' => 'test-gemini-key',
            'ai.providers.gemini_transcribe.url' => 'https://generativelanguage.googleapis.com',
            'ai.providers.gemini_transcribe.models.transcription.default' => 'gemini-transcribe-1',
        ]);

        Http::fake([
            'https://generativelanguage.googleapis.com/v1beta/interactions' => Http::response([
                'name' => 'interactions/test-1',
                'output_text' => 'Hello world',
                'steps' => [
                    [
                        'content' => [
                            [
                                'annotations' => [
                                    [
                                        'type' => 'word_info',
                                        'text' => 'Hello',
                                        'start_offset' => '0.100s',
                                        'end_offset' => '0.450s',
                                    ],
                                    [
                                        'type' => 'word_info',
                                        'text' => 'world',
                                        'start_offset' => '0.500s',
                                        'end_offset' => '0.920s',
                                    ],
                                ],
                            ],
                        ],
                    ],
                ],
                'metadata' => [
                    'language_code' => 'en',
                ],
            ], 200),
        ]);

        $tempPath = tempnam(sys_get_temp_dir(), 'gemini_tx_');
        $this->assertIsString($tempPath);
        file_put_contents($tempPath, 'fake-flac-bytes');

        try {
            $audio = new TemporaryAudioFile(
                path: $tempPath,
                directory: dirname($tempPath),
                durationSeconds: 1,
                sizeBytes: strlen('fake-flac-bytes'),
                mimeType: 'audio/flac',
            );

            $service = app(GeminiTranscribeService::class);
            $payload = $service->transcribeChunk($audio, 'eng');

            $this->assertSame('en', $payload['language_code']);
            $this->assertSame([
                ['text' => 'Hello', 'type' => 'word', 'start' => 0.1, 'end' => 0.45],
                ['text' => 'world', 'type' => 'word', 'start' => 0.5, 'end' => 0.92],
            ], $payload['words']);

            Http::assertSent(function (Request $request): bool {
                $data = $request->data();

                return $request->url() === 'https://generativelanguage.googleapis.com/v1beta/interactions'
                    && $request->hasHeader('x-goog-api-key', 'test-gemini-key')
                    && ($data['model'] ?? null) === 'gemini-transcribe-1'
                    && ($data['input'][0]['type'] ?? null) === 'audio'
                    && ($data['input'][0]['mime_type'] ?? null) === 'audio/flac'
                    && ($data['input'][0]['data'] ?? null) === base64_encode('fake-flac-bytes')
                    && ($data['generation_config']['transcription_config']['mode']['type'] ?? null) === 'verbatim'
                    && ($data['generation_config']['transcription_config']['mode']['timestamp_granularities'] ?? null) === ['word']
                    && ($data['generation_config']['transcription_config']['language_codes'] ?? null) === ['en']
                    && ($data['store'] ?? null) === false;
            });
        } finally {
            @unlink($tempPath);
        }
    }

    public function test_fails_when_transcript_text_has_no_word_timestamps(): void
    {
        config([
            'ai.providers.gemini_transcribe.key' => 'test-gemini-key',
            'ai.providers.gemini_transcribe.url' => 'https://generativelanguage.googleapis.com',
        ]);

        Http::fake([
            'https://generativelanguage.googleapis.com/v1beta/interactions' => Http::response([
                'outputs' => [
                    ['type' => 'text', 'text' => 'Hello world'],
                ],
            ], 200),
        ]);

        $tempPath = tempnam(sys_get_temp_dir(), 'gemini_tx_');
        $this->assertIsString($tempPath);
        file_put_contents($tempPath, 'fake-flac-bytes');

        try {
            $audio = new TemporaryAudioFile(
                path: $tempPath,
                directory: dirname($tempPath),
                durationSeconds: 1,
                sizeBytes: strlen('fake-flac-bytes'),
                mimeType: 'audio/flac',
            );

            try {
                app(GeminiTranscribeService::class)->transcribeChunk($audio, 'auto');
                $this->fail('Expected missing_words exception.');
            } catch (SubtitleProcessingException $exception) {
                $this->assertSame('missing_words', $exception->context['reason'] ?? null);
            }
        } finally {
            @unlink($tempPath);
        }
    }

    public function test_resolver_routes_gemini_transcribe_provider(): void
    {
        config(['ai.providers.gemini_transcribe.key' => 'test-gemini-key']);

        $resolver = app(TranscriptionProviderResolver::class);
        $resolved = $resolver->resolveForJob('gemini_transcribe', 'jpn');

        $this->assertSame('gemini_transcribe', $resolved['provider']);
        $this->assertSame('gemini-transcribe-1', $resolved['model']);
        $this->assertNull($resolved['fallbackFrom']);
        $this->assertInstanceOf(GeminiTranscribeService::class, $resolver->forProvider('gemini_transcribe'));
    }
}
