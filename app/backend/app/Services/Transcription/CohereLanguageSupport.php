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
    public const PROVIDERS = [
        'cohere_local',
        'cohere_local_nano',
    ];

    /** @var list<string> */
    public const MODELS = [
        'cohere-transcribe-2.0',
        'cohere-transcribe-2.0-nano',
    ];

    public static function isCohereProvider(?string $provider): bool
    {
        return is_string($provider) && in_array($provider, self::PROVIDERS, true);
    }

    public static function defaultModelForProvider(string $provider): string
    {
        return $provider === 'cohere_local_nano'
            ? 'cohere-transcribe-2.0-nano'
            : 'cohere-transcribe-2.0';
    }

    public static function supports(string $languageCode): bool
    {
        return $languageCode === 'auto' || in_array($languageCode, self::CODES, true);
    }
}
