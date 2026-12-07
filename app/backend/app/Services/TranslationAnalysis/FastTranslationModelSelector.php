<?php

namespace App\Services\TranslationAnalysis;

use App\Ai\SubtitleModel;
use App\Models\SubtitleJob;

class FastTranslationModelSelector
{
    public function select(SubtitleJob $job): SubtitleModel
    {
        // Speed 1 prefers low-latency non-reasoning models before the job's flagship selection.
        if (config('subtitles.two_speed.prefer_job_provider_in_tests', false) || app()->runningUnitTests()) {
            return SubtitleModel::forJob($job);
        }

        $cerebrasKey = config('ai.providers.cerebras.key');
        $cerebrasModel = config('ai.providers.cerebras.models.text.default');
        if (is_string($cerebrasKey) && trim($cerebrasKey) !== '' && is_string($cerebrasModel) && trim($cerebrasModel) !== '') {
            return new SubtitleModel('cerebras', trim($cerebrasModel), false);
        }

        $anthropicKey = config('ai.providers.anthropic.key');
        if (is_string($anthropicKey) && trim($anthropicKey) !== '') {
            return new SubtitleModel('anthropic', 'claude-haiku-5-5', false);
        }

        $openaiKey = config('ai.providers.openai.key');
        $openaiModel = config('ai.providers.openai.models.text.default');
        if (is_string($openaiKey) && trim($openaiKey) !== '' && is_string($openaiModel) && trim($openaiModel) !== '') {
            return new SubtitleModel('openai', trim($openaiModel), false);
        }

        return SubtitleModel::forJob($job);
    }
}
