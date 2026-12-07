<?php

namespace App\Ai\Agents;

use App\Ai\SubtitleModel;
use App\Services\Languages\LanguageCatalog;
use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Promptable;
use Stringable;

class CompactTranslationAgent implements Agent
{
    use Promptable;

    public function __construct(
        public readonly string $sourceLanguage,
        public readonly string $targetLanguage,
    ) {}

    public function provider(): string
    {
        return SubtitleModel::provider();
    }

    public function model(): string
    {
        return SubtitleModel::model();
    }

    public function instructions(): Stringable|string
    {
        $sourceName = LanguageCatalog::label($this->sourceLanguage);
        $targetName = LanguageCatalog::label($this->targetLanguage);

        return implode("\n", [
            "Translate each numbered subtitle line from {$sourceName} ({$this->sourceLanguage}) into natural {$targetName} ({$this->targetLanguage}).",
            'Output strictly one line per input cue in the exact format: <index>\t<translated text>',
            'Preserve each index number, do not merge or omit cues, and output no JSON, markdown, or extra commentary.',
        ]);
    }
}
