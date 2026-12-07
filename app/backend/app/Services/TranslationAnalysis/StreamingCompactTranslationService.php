<?php

namespace App\Services\TranslationAnalysis;

use App\Ai\Agents\CompactTranslationAgent;
use App\Models\SubtitleJob;
use App\Services\ClaudeCode\ClaudeCodeService;
use App\Services\Codex\CodexService;
use App\Services\Subtitles\ProviderAdmission;
use App\Services\Text\SubtitleText;
use Laravel\Ai\Streaming\Events\TextDelta;

class StreamingCompactTranslationService
{
    public function __construct(
        private readonly FastTranslationModelSelector $selector,
    ) {}

    /**
     * Stream compact `{index}\t{translatedText}` lines so Speed 1 emits translations cue-by-cue.
     *
     * @param  array<int, array<string, mixed>>  $cues
     * @param  (callable(int, string): void)|null  $onCueTranslated
     * @return array<int, string>
     */
    public function translateBatch(SubtitleJob $job, array $cues, ?callable $onCueTranslated = null): array
    {
        if (! $job->include_translation || $job->source_language === $job->target_language || $cues === []) {
            return [];
        }

        $selection = $this->selector->select($job);
        $agent = new CompactTranslationAgent(
            sourceLanguage: $job->source_language,
            targetLanguage: $job->target_language,
        );

        $lines = [];
        foreach ($cues as $cue) {
            $index = (int) $cue['index'];
            $source = SubtitleText::collapseWhitespace((string) $cue['sourceText']);
            $lines[] = "{$index}\t{$source}";
        }
        $prompt = implode("\n", $lines);

        if ($selection->provider === 'codex') {
            $raw = app(ProviderAdmission::class)->run($selection->provider, $job, static fn () => app(CodexService::class)->prompt($agent, ['prompt' => $prompt], $selection));
            $text = is_array($raw) ? (string) ($raw['text'] ?? '') : (string) $raw;

            return $this->parseLines($text, $cues, $onCueTranslated);
        }

        if ($selection->provider === 'claude') {
            $raw = app(ProviderAdmission::class)->run($selection->provider, $job, static fn () => app(ClaudeCodeService::class)->prompt($agent, ['prompt' => $prompt], $selection));
            $text = is_array($raw) ? (string) ($raw['text'] ?? '') : (string) $raw;

            return $this->parseLines($text, $cues, $onCueTranslated);
        }

        $translations = [];
        $validIndexes = array_flip(array_map(static fn (array $cue): int => (int) $cue['index'], $cues));
        $buffer = '';

        app(ProviderAdmission::class)->run($selection->provider, $job, function () use (
            $agent,
            $prompt,
            $selection,
            &$buffer,
            &$translations,
            $validIndexes,
            $onCueTranslated,
        ): void {
            $stream = $agent->stream(
                $prompt,
                provider: $selection->provider,
                model: $selection->model,
            );

            foreach ($stream as $event) {
                $delta = $event instanceof TextDelta ? $event->delta : (is_string($event) ? $event : '');
                if ($delta === '') {
                    continue;
                }

                $buffer .= $delta;

                while (($newlinePos = strpos($buffer, "\n")) !== false) {
                    $line = trim(substr($buffer, 0, $newlinePos));
                    $buffer = substr($buffer, $newlinePos + 1);
                    $this->consumeLine($line, $validIndexes, $translations, $onCueTranslated);
                }
            }

            if ($stream->text !== null && $translations === [] && trim($buffer) === '') {
                $buffer = $stream->text;
            }
        });

        foreach (preg_split('/\R/u', trim($buffer)) ?: [] as $remainingLine) {
            $this->consumeLine(trim($remainingLine), $validIndexes, $translations, $onCueTranslated);
        }

        return $translations;
    }

    /**
     * @param  array<int, array<string, mixed>>  $cues
     * @param  (callable(int, string): void)|null  $onCueTranslated
     * @return array<int, string>
     */
    private function parseLines(string $text, array $cues, ?callable $onCueTranslated): array
    {
        $validIndexes = array_flip(array_map(static fn (array $cue): int => (int) $cue['index'], $cues));
        $translations = [];

        foreach (preg_split('/\R/u', $text) ?: [] as $line) {
            $this->consumeLine(trim($line), $validIndexes, $translations, $onCueTranslated);
        }

        return $translations;
    }

    /**
     * @param  array<int, int>  $validIndexes
     * @param  array<int, string>  $translations
     * @param  (callable(int, string): void)|null  $onCueTranslated
     */
    private function consumeLine(string $line, array $validIndexes, array &$translations, ?callable $onCueTranslated): void
    {
        if ($line === '' || preg_match('/^(\d+)\s*(?:\t|\|\s*|:\s*)(.+)$/u', $line, $m) !== 1) {
            return;
        }

        $index = (int) $m[1];
        if (! isset($validIndexes[$index])) {
            return;
        }

        $translated = SubtitleText::collapseWhitespace($m[2]);
        if ($translated === '') {
            return;
        }

        $translations[$index] = $translated;

        if ($onCueTranslated !== null) {
            $onCueTranslated($index, $translated);
        }
    }
}
