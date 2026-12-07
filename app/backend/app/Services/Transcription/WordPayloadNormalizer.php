<?php

namespace App\Services\Transcription;

use App\Exceptions\SubtitleProcessingException;

/**
 * Validates and strips word-level transcription payloads at the provider
 * boundary so only bounded fields enter job artifacts and the chunk merger.
 */
final class WordPayloadNormalizer
{
    /**
     * @param  array<string, mixed>  $payload
     * @param  array<string, mixed>  $context
     * @return array{language_code?: string, language_probability?: float, words: array<int, array{text: string, type: string, start?: float, end?: float, logprob?: float}>}
     */
    public function normalize(
        array $payload,
        string $provider,
        string $adapter,
        string $model,
        array $context = [],
    ): array {
        $words = $payload['words'] ?? null;

        if (! is_array($words) || ! array_is_list($words)) {
            $this->fail($provider, $adapter, $model, 'missing_words', $context);
        }

        $normalizedWords = [];

        foreach ($words as $index => $word) {
            if (! is_array($word) || ! is_string($word['text'] ?? null) || ! is_string($word['type'] ?? null)) {
                $this->fail($provider, $adapter, $model, 'invalid_word', $context, $index);
            }

            $normalized = [
                'text' => $word['text'],
                'type' => $word['type'],
            ];
            $logprob = $word['logprob'] ?? null;
            if (is_numeric($logprob) && is_finite((float) $logprob) && (float) $logprob <= 0) {
                $normalized['logprob'] = (float) $logprob;
            }

            if (($word['start'] ?? null) === null && ($word['end'] ?? null) === null) {
                unset($word['start'], $word['end']);
            }
            $hasStart = array_key_exists('start', $word);
            $hasEnd = array_key_exists('end', $word);

            if ($hasStart !== $hasEnd || ($hasStart && (! is_numeric($word['start']) || ! is_numeric($word['end'])))) {
                $this->fail($provider, $adapter, $model, 'invalid_word_timing', $context, $index);
            }

            if ($hasStart) {
                $start = (float) $word['start'];
                $end = (float) $word['end'];

                if (! is_finite($start) || ! is_finite($end) || $start < 0 || $end < $start) {
                    $this->fail($provider, $adapter, $model, 'invalid_word_timing', $context, $index);
                }

                $normalized['start'] = $start;
                $normalized['end'] = $end;
            }

            $normalizedWords[] = $normalized;
        }

        $normalizedPayload = ['words' => $normalizedWords];
        $language = $payload['language_code'] ?? null;

        if (is_string($language) && trim($language) !== '') {
            $normalizedPayload['language_code'] = trim($language);
        }

        $probability = $payload['language_probability'] ?? null;
        if (is_numeric($probability) && is_finite((float) $probability) && $probability >= 0 && $probability <= 1) {
            $normalizedPayload['language_probability'] = (float) $probability;
        }

        return $normalizedPayload;
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function fail(
        string $provider,
        string $adapter,
        string $model,
        string $reason,
        array $context,
        ?int $wordIndex = null,
    ): never {
        throw SubtitleProcessingException::transcriptionFailed('Transcription provider returned an invalid response.', [
            'provider' => $provider,
            'adapter' => $adapter,
            'model' => $model,
            'reason' => $reason,
            ...($wordIndex === null ? [] : ['word_index' => $wordIndex]),
            ...$context,
        ]);
    }
}
