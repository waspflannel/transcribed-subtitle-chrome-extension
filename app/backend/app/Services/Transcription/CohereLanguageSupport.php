<?php

namespace App\Services\Transcription;

/**
 * Canonical 14 languages supported natively by Cohere Transcribe 2 and 2 Nano.
 */
final class CohereLanguageSupport
{
    /** @var list<string> */
    public const CODES = [
        'eng',
        'fra',
        'deu',
        'ita',
        'spa',
        'por',
        'ell',
        'nld',
        'pol',
        'cmn',
        'jpn',
        'kor',
        'vie',
        'ara',
    ];

    /** @var list<string> */
    public const MODELS = [
        'cohere-transcribe-2.0',
        'cohere-transcribe-2.0-nano',
    ];

    public static function supports(string $languageCode): bool
    {
        return $languageCode === 'auto' || in_array($languageCode, self::CODES, true);
    }
}
