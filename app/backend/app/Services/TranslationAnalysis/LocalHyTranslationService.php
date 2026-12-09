<?php

namespace App\Services\TranslationAnalysis;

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
}
