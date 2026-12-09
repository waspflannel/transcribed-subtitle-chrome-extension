<?php

namespace App\Services\TranslationAnalysis;

use App\Ai\Agents\CompactTranslationAgent;
use App\Ai\SubtitleModel;
use App\Exceptions\SubtitleProcessingException;
use App\Models\SubtitleJob;
use App\Services\Subtitles\ProviderAdmission;
use App\Services\Subtitles\ProviderExceptionPolicy;
use App\Services\Text\SubtitleText;
use Illuminate\Support\Facades\Log;
use Laravel\Ai\Streaming\Events\StreamEnd;
use Laravel\Ai\Streaming\Events\TextDelta;
use Laravel\Ai\Streaming\Events\TextEnd;
use Throwable;

class StreamingCompactTranslationService
{
    public function __construct(
        private readonly FastTranslationModelSelector $selector,
        private readonly ?LocalFastTranslationService $localTranslator = null,
        private readonly ?LocalHyTranslationService $localHyTranslator = null,
    ) {}

    /**
     * Stream compact `{index}\t{translatedText}` (or `{index}\t{translatedText}\t{romanization}`)
     * lines so Speed 1 emits translations and romanization cue-by-cue.
     *
     * @param  array<int, array<string, mixed>>  $cues
     * @param  (callable(int, string): void)|null  $onCueTranslated
     * @param  (callable(int, string): void)|null  $onCueRomanized
     * @return array<int, string>
     */
    public function translateBatch(
        SubtitleJob $job,
        array $cues,
        ?callable $onCueTranslated = null,
        bool $includeRomanization = false,
        ?callable $onCueRomanized = null,
    ): array {
        if (! $job->include_translation || $job->source_language === $job->target_language || $cues === []) {
            return [];
        }

        $explicitInitial = is_string($job->initial_ai_provider) && $job->initial_ai_provider !== ''
            ? $job->initial_ai_provider
            : null;
        $selection = $this->selector->select($job);
        $canUseCloudFallback = ! in_array($selection->provider, ['codex', 'claude'], true);
        $isExplicitLocal = in_array($explicitInitial, [
            LocalFastTranslationService::PROVIDER_ID,
            LocalHyTranslationService::PROVIDER_ID,
        ], true);
        $preferLocal = $isExplicitLocal
            || ($explicitInitial === null && $canUseCloudFallback);
        if (! $preferLocal && ! $canUseCloudFallback) {
            return [];
        }

        $agent = new CompactTranslationAgent(
            sourceLanguage: $job->source_language,
            targetLanguage: $job->target_language,
            includeRomanization: $includeRomanization,
        );
        $agent->fastMode = $selection->fastMode;

        $lines = [];
        foreach ($cues as $cue) {
            $index = (int) $cue['index'];
            $source = SubtitleText::collapseWhitespace((string) $cue['sourceText']);
            $lines[] = "{$index}\t{$source}";
        }
        $prompt = implode("\n", $lines);

        $translations = [];
        $validIndexes = array_flip(array_map(static fn (array $cue): int => (int) $cue['index'], $cues));
        $buffer = '';
        $startedAtMs = (int) floor(microtime(true) * 1000);

        if ($preferLocal) {
            $localProviderId = $explicitInitial === LocalHyTranslationService::PROVIDER_ID
                ? LocalHyTranslationService::PROVIDER_ID
                : LocalFastTranslationService::PROVIDER_ID;
            $localTranslations = $localProviderId === LocalHyTranslationService::PROVIDER_ID
                ? $this->tryLocalHyTranslation(
                    job: $job,
                    cues: $cues,
                    onCueTranslated: $onCueTranslated,
                    startedAtMs: $startedAtMs,
                )
                : $this->tryLocalTranslation(
                    job: $job,
                    instructions: (string) $agent->instructions(),
                    prompt: $prompt,
                    validIndexes: $validIndexes,
                    onCueTranslated: $onCueTranslated,
                    includeRomanization: $includeRomanization,
                    onCueRomanized: $onCueRomanized,
                    startedAtMs: $startedAtMs,
                    localProviderId: $localProviderId,
                );
            if ($localTranslations !== null) {
                return $localTranslations;
            }
            if ($isExplicitLocal && (! $canUseCloudFallback || ! $job->isRefinementEnabled())) {
                throw SubtitleProcessingException::providerUnavailable(
                    'Local fast model is unavailable.',
                    ['provider' => $localProviderId, 'reason' => $localProviderId.'_unavailable'],
                );
            }
            if (! $canUseCloudFallback) {
                return [];
            }
        }

        try {
            app(ProviderAdmission::class)->run($selection->provider, $job, function () use (
                $agent,
                $prompt,
                $selection,
                &$buffer,
                &$translations,
                $validIndexes,
                $onCueTranslated,
                $includeRomanization,
                $onCueRomanized,
            ): void {
                $stream = $agent->stream(
                    $prompt,
                    provider: $selection->provider,
                    model: $selection->model,
                );

                $endedEarly = false;
                foreach ($stream as $event) {
                    if ($event instanceof TextEnd || $event instanceof StreamEnd) {
                        // Stop once output text ends instead of waiting for HTTP keep-alive EOF.
                        $endedEarly = true;
                        break;
                    }

                    $delta = $event instanceof TextDelta ? $event->delta : (is_string($event) ? $event : '');
                    if ($delta === '') {
                        continue;
                    }

                    $buffer .= $delta;

                    while (($newlinePos = strpos($buffer, "\n")) !== false) {
                        $line = trim(substr($buffer, 0, $newlinePos));
                        $buffer = substr($buffer, $newlinePos + 1);
                        $this->consumeLine($line, $validIndexes, $translations, $onCueTranslated, $includeRomanization, $onCueRomanized);
                    }
                }

                if (! $endedEarly && isset($stream->text) && $translations === [] && trim($buffer) === '') {
                    $buffer = $stream->text;
                }
            });
        } catch (Throwable $exception) {
            throw ProviderExceptionPolicy::classify($exception, [
                'provider' => $selection->provider,
                'adapter' => SubtitleModel::adapter($selection->provider),
                'agent' => CompactTranslationAgent::class,
            ]);
        }

        foreach (preg_split('/\R/u', trim($buffer)) ?: [] as $remainingLine) {
            $this->consumeLine(trim($remainingLine), $validIndexes, $translations, $onCueTranslated, $includeRomanization, $onCueRomanized);
        }

        Log::info('backend.compact_translation_completed', [
            'job_id' => $job->public_id,
            'provider' => $selection->provider,
            'model' => $selection->model,
            'cue_count' => count($validIndexes),
            'received_count' => count($translations),
            'include_romanization' => $includeRomanization,
            'duration_ms' => max(0, (int) floor(microtime(true) * 1000) - $startedAtMs),
        ]);

        if (count($translations) < count($validIndexes)) {
            throw SubtitleProcessingException::enrichmentFailed(
                'Compact translation omitted one or more cues.',
                [
                    'provider' => $selection->provider,
                    'adapter' => SubtitleModel::adapter($selection->provider),
                    'agent' => CompactTranslationAgent::class,
                    'reason' => 'incomplete_compact_translation',
                    'expected' => count($validIndexes),
                    'received' => count($translations),
                ],
            );
        }

        return $translations;
    }

    /**
     * Translate cues one-by-one using Hy-MT3's native translation prompt.
     *
     * @param  array<int, array<string, mixed>>  $cues
     * @param  (callable(int, string): void)|null  $onCueTranslated
     * @return array<int, string>|null
     */
    private function tryLocalHyTranslation(
        SubtitleJob $job,
        array $cues,
        ?callable $onCueTranslated,
        int $startedAtMs,
    ): ?array {
        $hyTranslator = $this->localHyTranslator ?? app(LocalHyTranslationService::class);
        if (! $hyTranslator->isAvailable()) {
            return null;
        }

        $translations = [];
        try {
            foreach ($cues as $cue) {
                $index = (int) $cue['index'];
                $source = SubtitleText::collapseWhitespace((string) $cue['sourceText']);
                if ($source === '') {
                    continue;
                }
                $translated = $hyTranslator->translateCue($job, $job->target_language, $source);
                if ($translated === '') {
                    continue;
                }
                $translations[$index] = $translated;
                if ($onCueTranslated !== null) {
                    $onCueTranslated($index, $translated);
                }
            }
        } catch (SubtitleProcessingException $exception) {
            if ($exception->publicCode === 'generation_cancelled') {
                throw $exception;
            }
            if (($exception->context['reason'] ?? null) !== 'provider_admission') {
                $hyTranslator->tripCircuit();
            }
            Log::warning('backend.local_fast_translation_fallback', [
                'job_id' => $job->public_id,
                'model' => $hyTranslator->model(),
                'reason' => $exception->context['reason'] ?? $exception->publicCode,
                'status' => $exception->context['status'] ?? null,
                'exception' => $exception::class,
            ]);

            return null;
        } catch (Throwable $exception) {
            $hyTranslator->tripCircuit();
            Log::warning('backend.local_fast_translation_fallback', [
                'job_id' => $job->public_id,
                'model' => $hyTranslator->model(),
                'reason' => 'transport_error',
                'exception' => $exception::class,
            ]);

            return null;
        }

        if ($translations === []) {
            $hyTranslator->tripCircuit();

            return null;
        }

        Log::info('backend.compact_translation_completed', [
            'job_id' => $job->public_id,
            'provider' => LocalHyTranslationService::PROVIDER_ID,
            'model' => $hyTranslator->model(),
            'cue_count' => count($cues),
            'received_count' => count($translations),
            'include_romanization' => false,
            'duration_ms' => max(0, (int) floor(microtime(true) * 1000) - $startedAtMs),
        ]);

        return $translations;
    }

    /**
     * @param  array<int, int>  $validIndexes
     * @param  (callable(int, string): void)|null  $onCueTranslated
     * @param  (callable(int, string): void)|null  $onCueRomanized
     * @return array<int, string>|null
     */
    private function tryLocalTranslation(
        SubtitleJob $job,
        string $instructions,
        string $prompt,
        array $validIndexes,
        ?callable $onCueTranslated,
        bool $includeRomanization,
        ?callable $onCueRomanized,
        int $startedAtMs,
        string $localProviderId = LocalFastTranslationService::PROVIDER_ID,
    ): ?array {
        $localTranslator = $localProviderId === LocalHyTranslationService::PROVIDER_ID
            ? ($this->localHyTranslator ?? app(LocalHyTranslationService::class))
            : ($this->localTranslator ?? app(LocalFastTranslationService::class));
        if (! $localTranslator->isAvailable()) {
            return null;
        }

        try {
            $rawText = $localTranslator->complete($job, $instructions, $prompt);
        } catch (SubtitleProcessingException $exception) {
            if ($exception->publicCode === 'generation_cancelled') {
                throw $exception;
            }

            if (($exception->context['reason'] ?? null) !== 'provider_admission') {
                $localTranslator->tripCircuit();
            }

            Log::warning('backend.local_fast_translation_fallback', [
                'job_id' => $job->public_id,
                'model' => $localTranslator->model(),
                'reason' => $exception->context['reason'] ?? $exception->publicCode,
                'status' => $exception->context['status'] ?? null,
                'exception' => $exception::class,
            ]);

            return null;
        } catch (Throwable $exception) {
            $localTranslator->tripCircuit();

            Log::warning('backend.local_fast_translation_fallback', [
                'job_id' => $job->public_id,
                'model' => $localTranslator->model(),
                'reason' => 'transport_error',
                'exception' => $exception::class,
            ]);

            return null;
        }

        $translations = [];
        $romanizations = [];
        foreach (preg_split('/\R/u', trim($rawText)) ?: [] as $line) {
            $this->consumeLine(
                line: trim($line),
                validIndexes: $validIndexes,
                translations: $translations,
                onCueTranslated: null,
                includeRomanization: $includeRomanization,
                onCueRomanized: $includeRomanization
                    ? static function (int $index, string $romanization) use (&$romanizations): void {
                        $romanizations[$index] = $romanization;
                    }
                : null,
            );
        }

        if (count($translations) < count($validIndexes)) {
            $localTranslator->tripCircuit();

            Log::warning('backend.local_fast_translation_fallback', [
                'job_id' => $job->public_id,
                'model' => $localTranslator->model(),
                'reason' => 'incomplete_compact_translation',
                'expected' => count($validIndexes),
                'received' => count($translations),
            ]);

            return null;
        }

        foreach ($translations as $index => $translated) {
            if ($onCueTranslated !== null) {
                $onCueTranslated($index, $translated);
            }
            if ($includeRomanization && isset($romanizations[$index]) && $onCueRomanized !== null) {
                $onCueRomanized($index, $romanizations[$index]);
            }
        }

        Log::info('backend.compact_translation_completed', [
            'job_id' => $job->public_id,
            'provider' => $localProviderId,
            'model' => $localTranslator->model(),
            'cue_count' => count($validIndexes),
            'received_count' => count($translations),
            'include_romanization' => $includeRomanization,
            'duration_ms' => max(0, (int) floor(microtime(true) * 1000) - $startedAtMs),
        ]);

        return $translations;
    }

    /**
     * @param  array<int, int>  $validIndexes
     * @param  array<int, string>  $translations
     * @param  (callable(int, string): void)|null  $onCueTranslated
     * @param  (callable(int, string): void)|null  $onCueRomanized
     */
    private function consumeLine(
        string $line,
        array $validIndexes,
        array &$translations,
        ?callable $onCueTranslated,
        bool $includeRomanization = false,
        ?callable $onCueRomanized = null,
    ): void {
        if ($line === '' || preg_match('/^(\d+)\s*(?:\t|\|\s*|:\s*)(.+)$/u', $line, $m) !== 1) {
            return;
        }

        $index = (int) $m[1];
        if (! isset($validIndexes[$index])) {
            return;
        }

        $parts = $includeRomanization ? explode("\t", $m[2], 2) : [$m[2]];
        $translated = SubtitleText::collapseWhitespace($parts[0]);
        if ($translated === '') {
            return;
        }

        $translations[$index] = $translated;

        if ($onCueTranslated !== null) {
            $onCueTranslated($index, $translated);
        }

        if ($includeRomanization && isset($parts[1]) && $onCueRomanized !== null) {
            $romanization = SubtitleText::collapseWhitespace($parts[1]);
            if ($romanization !== '') {
                $onCueRomanized($index, $romanization);
            }
        }
    }
}
