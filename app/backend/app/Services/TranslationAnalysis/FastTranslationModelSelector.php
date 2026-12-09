<?php

namespace App\Services\TranslationAnalysis;

use App\Ai\SubtitleModel;
use App\Models\SubtitleJob;

class FastTranslationModelSelector
{
    public function select(SubtitleJob $job): SubtitleModel
    {
        if (
            is_string($job->initial_ai_provider)
            && $job->initial_ai_provider !== ''
            && $job->initial_ai_provider !== LocalFastTranslationService::PROVIDER_ID
            && $job->initial_ai_provider !== LocalHyTranslationService::PROVIDER_ID
        ) {
            $model = is_string($job->initial_ai_model) && $job->initial_ai_model !== ''
                ? $job->initial_ai_model
                : SubtitleModel::model($job->initial_ai_provider);

            return new SubtitleModel($job->initial_ai_provider, $model, (bool) $job->initial_ai_fast_mode);
        }

        // Keep Speed 1 strictly within the user's selected provider.
        $selection = SubtitleModel::forJob($job);

        if ($selection->provider === 'anthropic' && ($job->ai_model === null || $job->ai_model === '')) {
            return new SubtitleModel('anthropic', 'claude-haiku-5-5', false);
        }

        return $selection;
    }
}
