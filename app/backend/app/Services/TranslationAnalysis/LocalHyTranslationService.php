<?php

namespace App\Services\TranslationAnalysis;

use App\Exceptions\SubtitleProcessingException;
use App\Models\SubtitleJob;
use App\Services\Subtitles\ProviderAdmission;
use App\Support\SubtitleLanguage;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * Optional loopback-only client for the local Hy-MT3-1.8B Speed 1 fast translation server
 * (`jinference.exe --serve` on http://127.0.0.1:8789/v1).
 */
class LocalHyTranslationService extends LocalFastTranslationService
{
    public const PROVIDER_ID = 'local_hy_translator';

    protected function configPrefix(): string
    {
        return 'subtitles.two_speed.local_hy_translator';
    }

    protected function defaultUrl(): string
    {
        return 'http://127.0.0.1:8789/v1';
    }

    protected function defaultModel(): string
    {
        return 'Hy-MT3-1.8B-Q4_K_M';
    }

    protected function defaultDisableThinking(): bool
    {
        return false;
    }

    /**
     * Translate a single subtitle cue using Hy-MT3's native translation prompt
     * (no system prompt, single user turn).
     */
    public function translateCue(SubtitleJob $job, string $targetLanguageCode, string $sourceText): string
    {
        if (! $this->hasValidLoopbackUrl()) {
            throw SubtitleProcessingException::providerUnavailable(
                'Local Hy-MT3 translator URL failed loopback validation.',
                ['provider' => $this->providerId(), 'reason' => 'invalid_loopback_url'],
            );
        }

        $targetName = SubtitleLanguage::label($targetLanguageCode);
        $model = $this->model();
        $timeout = max(2, (int) config($this->configPrefix().'.timeout_seconds', 30));
        $payload = [
            'model' => $model,
            'messages' => [
                [
                    'role' => 'user',
                    'content' => "Translate the following text into {$targetName}. Note that you should only output the translated result without any additional explanation:\n\n{$sourceText}",
                ],
            ],
            'temperature' => 0,
            'max_tokens' => 256,
            'stream' => false,
        ];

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
                'Local Hy-MT3 translator is unavailable.',
                ['provider' => $this->providerId(), 'model' => $model, 'reason' => 'connection_failure'],
                $exception,
            );
        }

        if ($response->failed()) {
            throw SubtitleProcessingException::providerUnavailable(
                'Local Hy-MT3 translator request failed.',
                ['provider' => $this->providerId(), 'model' => $model, 'status' => $response->status(), 'reason' => 'http_error'],
            );
        }

        $content = $response->json('choices.0.message.content');
        if (! is_string($content) || trim($content) === '') {
            throw SubtitleProcessingException::providerUnavailable(
                'Local Hy-MT3 translator returned an empty response.',
                ['provider' => $this->providerId(), 'model' => $model, 'reason' => 'invalid_response'],
            );
        }

        $this->clearHealthCache();

        $cleaned = self::stripThinkingBlocks($content);
        // Strip any echoed chat template markers if the engine used a non-Hy template.
        $cleaned = (string) preg_replace('/<\|im_end\|>.*$/s', '', $cleaned);
        $cleaned = (string) preg_replace('/<｜hy_place▁holder▁no▁2｜>.*$/s', '', $cleaned);
        $firstLine = trim((string) (preg_split('/\R/u', trim($cleaned))[0] ?? ''));

        return $firstLine !== '' ? $firstLine : trim($cleaned);
    }
}
