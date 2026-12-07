<?php

namespace App\Support;

/**
 * Bump the relevant value whenever a processing change can affect generated
 * output. Each consumer includes its value in a durable reuse/cache key.
 */
final class SubtitleProcessingVersion
{
    public const JOB = 'scribe-v3-analysis-v21-';

    public const TRANSCRIPT_CACHE = 'transcript-chunks-v10';

    public const LEARNING_TOKEN_CACHE = 'learning-token-v11';

    public static function transcriptCacheModel(string $model, string $provider = 'elevenlabs'): string
    {
        if ($provider === 'elevenlabs') {
            return $model.':'.self::TRANSCRIPT_CACHE;
        }

        $key = $provider.':'.$model.':'.self::TRANSCRIPT_CACHE;

        return strlen($key) <= 64 ? $key : substr(hash('sha256', $key), 0, 48).':v10';
    }

    public static function transcriptionOptionsHash(string $mode): string
    {
        return $mode === 'upload' ? '' : hash('sha256', $mode);
    }
}
