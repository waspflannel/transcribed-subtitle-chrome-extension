<?php

namespace App\Ai\Agents;

use App\Ai\SubtitleModel;
use App\Services\Languages\LanguageCatalog;
use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Contracts\HasProviderOptions;
use Laravel\Ai\Enums\Lab;
use Laravel\Ai\Promptable;
use Stringable;

class CompactTranslationAgent implements Agent, HasProviderOptions
{
    use Promptable;

    public bool $fastMode = false;

    public function __construct(
        public readonly string $sourceLanguage,
        public readonly string $targetLanguage,
        public readonly bool $includeRomanization = false,
    ) {}

    public function provider(): string
    {
        return SubtitleModel::provider();
    }

    public function model(): string
    {
        return SubtitleModel::model();
    }

    public function timeout(): int
    {
        return (int) config('subtitles.enrichment.timeout_seconds', 120);
    }

    public function providerOptions(Lab|string $provider): array
    {
        $name = $provider instanceof Lab ? $provider->value : $provider;
        $options = config("ai.providers.{$name}.provider_options", []);
        if (! is_array($options)) {
            $options = [];
        }

        if ($name === 'anthropic') {
            return [
                ...$options,
                'output_config' => ['effort' => 'low'],
                ...($this->fastMode ? ['speed' => 'fast'] : []),
            ];
        }

        return $options;
    }

    public function instructions(): Stringable|string
    {
        $sourceName = LanguageCatalog::label($this->sourceLanguage);
        $targetName = LanguageCatalog::label($this->targetLanguage);

        if ($this->includeRomanization) {
            return implode("\n", [
                "Translate each numbered subtitle line from {$sourceName} ({$this->sourceLanguage}) into natural {$targetName} ({$this->targetLanguage}) and provide a natural phonetic Latin-script romanization of the original line.",
                "Output strictly one line per input cue in the exact format: <index>\t<translated text>\t<romanization>",
                'Preserve each index number, do not merge or omit cues, and output no JSON, markdown, or extra commentary.',
            ]);
        }

        return implode("\n", [
            "Translate each numbered subtitle line from {$sourceName} ({$this->sourceLanguage}) into natural {$targetName} ({$this->targetLanguage}).",
            'Output strictly one line per input cue in the exact format: <index>\t<translated text>',
            'Preserve each index number, do not merge or omit cues, and output no JSON, markdown, or extra commentary.',
        ]);
    }
}
