<?php

namespace App\Services\TranslationAnalysis;

use App\Ai\SubtitleModel;
use App\Models\SubtitleJob;

class FastTranslationModelSelector
{
    public function select(SubtitleJob $job): SubtitleModel
    {
        // Keep Speed 1 strictly within the user's selected provider.
        $selection = SubtitleModel::forJob($job);

        if ($selection->provider === 'anthropic' && ($job->ai_model === null || $job->ai_model === '')) {
            return new SubtitleModel('anthropic', 'claude-haiku-5-5', false);
        }

        return $selection;
    }
}
