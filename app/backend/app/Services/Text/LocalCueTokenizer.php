<?php

namespace App\Services\Text;

use App\Services\Languages\LanguageCatalog;
use App\Services\TranslationAnalysis\LearningTokenOutputValidator;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use IntlBreakIterator;
use Throwable;

class LocalCueTokenizer
{
    private const UNSPACED_LANGUAGES = ['jpn', 'zho', 'cmn', 'yue', 'tha', 'lao', 'khm', 'mya'];

    private const CIRCUIT_KEY = 'cohere_sidecar_nlp_circuit_open';

    public function __construct(
        private readonly LearningTokenOutputValidator $tokenValidator,
    ) {}

    /**
     * Prepare tokens (and optional romanization) for a whole batch via one sidecar call.
     *
     * @param  array<int, array<string, mixed>>  $cues
     * @return array<int, array{tokens?: array<int, array{index: int, text: string, normalizedText: string}>, romanization?: string|null}>
     */
    public function prepareBatch(array $cues, string $sourceLanguage, bool $includeRomanization): array
    {
        if ($cues === [] || ! $this->sidecarEnabled()) {
            return [];
        }

        $needsSidecar = $includeRomanization && LocalCueRomanizer::supportsSidecarRomanization($sourceLanguage);
        if (! $needsSidecar) {
            foreach ($cues as $cue) {
                if ($this->isUnspaced((string) ($cue['sourceText'] ?? ''), $sourceLanguage)) {
                    $needsSidecar = true;
                    break;
                }
            }
        }
        if (! $needsSidecar) {
            return [];
        }

        $url = rtrim((string) config('subtitles.cohere.url', ''), '/');
        if ($url === '' || $this->isCircuitOpen()) {
            return [];
        }

        $payloadCues = [];
        $sourceByIndex = [];
        foreach ($cues as $cue) {
            $index = (int) $cue['index'];
            $sourceText = (string) ($cue['sourceText'] ?? '');
            $sourceByIndex[$index] = SubtitleText::canonicalComparable($sourceText);
            $payloadCues[] = [
                'cueId' => $cue['cueId'] ?? "cue-{$index}",
                'index' => $index,
                'sourceText' => $sourceText,
            ];
        }

        try {
            $request = Http::acceptJson()->connectTimeout(0.5)->timeout(2);
            $token = config('subtitles.cohere.token');
            if (is_string($token) && $token !== '') {
                $request = $request->withToken($token);
            }

            $response = $request->post($url.'/v1/nlp/prepare', [
                'source_language' => $sourceLanguage,
                'include_romanization' => $includeRomanization,
                'cues' => $payloadCues,
            ]);

            if (! $response->successful()) {
                if ($response->serverError()) {
                    $this->tripCircuit();
                }

                return [];
            }

            $prepared = $response->json('cues');
            if (! is_array($prepared)) {
                return [];
            }

            $out = [];
            foreach ($prepared as $item) {
                if (! is_array($item) || ! is_int($item['index'] ?? null)) {
                    continue;
                }
                $index = $item['index'];
                $canonical = $sourceByIndex[$index] ?? null;
                if ($canonical === null) {
                    continue;
                }

                $entry = [];
                if (is_array($item['tokens'] ?? null)) {
                    $rawTokens = [];
                    foreach ($item['tokens'] as $tok) {
                        $val = is_array($tok) ? ($tok['text'] ?? null) : null;
                        if (is_string($val) && trim($val) !== '') {
                            $rawTokens[] = trim($val);
                        }
                    }
                    $validated = $this->buildValidatedTokens($rawTokens, $canonical);
                    if ($validated !== null) {
                        $entry['tokens'] = $validated;
                    }
                }
                if ($includeRomanization && is_string($item['romanization'] ?? null) && trim($item['romanization']) !== '') {
                    $entry['romanization'] = SubtitleText::collapseWhitespace($item['romanization']);
                }
                if ($entry !== []) {
                    $out[$index] = $entry;
                }
            }

            return $out;
        } catch (Throwable) {
            $this->tripCircuit();

            return [];
        }
    }

    /**
     * Tokenize a single cue's source text locally in <1ms (or via warm sidecar for
     * unspaced Asian scripts) while guaranteeing LearningTokenOutputValidator parity.
     *
     * @return array<int, array{index: int, text: string, normalizedText: string}>
     */
    public function tokenize(string $sourceText, string $language): array
    {
        $canonical = SubtitleText::canonicalComparable($sourceText);
        $rawTokens = $this->extractRawTokens($canonical, $language);
        $tokens = $this->buildValidatedTokens($rawTokens, $canonical);

        if ($tokens !== null) {
            return $tokens;
        }

        // Deterministic grapheme fallback preserves Thai/Lao vowel and tone marks.
        $graphemeTokens = $this->graphemeTokens($canonical);
        $validated = $this->buildValidatedTokens($graphemeTokens, $canonical);

        if ($validated !== null) {
            return $validated;
        }

        return [[
            'index' => 0,
            'text' => $canonical,
            'normalizedText' => $this->tokenValidator->normalizeTokenText($canonical),
        ]];
    }

    /**
     * @return list<string>
     */
    private function extractRawTokens(string $text, string $language): array
    {
        if ($this->isUnspaced($text, $language)) {
            $sidecarTokens = $this->tokenizeViaSidecar($text, $language);
            if ($sidecarTokens !== null && $sidecarTokens !== []) {
                return $sidecarTokens;
            }

            if (class_exists(IntlBreakIterator::class)) {
                $intlTokens = $this->tokenizeWithIntl($text, $language);
                if ($intlTokens !== []) {
                    return $intlTokens;
                }
            }

            return $this->graphemeTokens($text);
        }

        if (preg_match_all("/[\p{L}\p{N}\p{M}]+(?:['’\-][\p{L}\p{N}\p{M}]+)*/u", $text, $matches) > 0) {
            return $matches[0];
        }

        return $this->graphemeTokens($text);
    }

    private function isUnspaced(string $text, string $language): bool
    {
        $normalized = LanguageCatalog::normalizeCode($language) ?? strtolower(trim($language));
        if (in_array($normalized, self::UNSPACED_LANGUAGES, true)) {
            return true;
        }

        return preg_match('/['.NoSpaceArtifactBoundary::SCRIPT_CLASS.']/u', $text) === 1;
    }

    private function sidecarEnabled(): bool
    {
        if (! config('subtitles.two_speed.sidecar_nlp_enabled', true)) {
            return false;
        }
        if (app()->runningUnitTests() && ! config('subtitles.two_speed.sidecar_nlp_in_tests', false)) {
            return false;
        }

        return true;
    }

    private function isCircuitOpen(): bool
    {
        try {
            return (bool) Cache::get(self::CIRCUIT_KEY, false);
        } catch (Throwable) {
            return false;
        }
    }

    private function tripCircuit(): void
    {
        try {
            Cache::put(self::CIRCUIT_KEY, true, now()->addSeconds(15));
        } catch (Throwable) {
            // Ignore cache errors.
        }
    }

    /**
     * @return list<string>|null
     */
    private function tokenizeViaSidecar(string $text, string $language): ?array
    {
        if (! $this->sidecarEnabled() || $this->isCircuitOpen()) {
            return null;
        }

        $url = rtrim((string) config('subtitles.cohere.url', ''), '/');
        if ($url === '') {
            return null;
        }

        try {
            $request = Http::acceptJson()->connectTimeout(0.5)->timeout(2);
            $token = config('subtitles.cohere.token');
            if (is_string($token) && $token !== '') {
                $request = $request->withToken($token);
            }

            $response = $request->post($url.'/v1/nlp/prepare', [
                'source_language' => $language,
                'include_romanization' => false,
                'cues' => [['cueId' => 'cue-0', 'index' => 0, 'sourceText' => $text]],
            ]);

            if (! $response->successful()) {
                if ($response->serverError()) {
                    $this->tripCircuit();
                }

                return null;
            }

            $tokens = $response->json('cues.0.tokens');
            if (! is_array($tokens)) {
                return null;
            }

            $parts = [];
            foreach ($tokens as $item) {
                $value = is_array($item) ? ($item['text'] ?? null) : null;
                if (is_string($value) && trim($value) !== '') {
                    $parts[] = trim($value);
                }
            }

            return $parts === [] ? null : $parts;
        } catch (Throwable) {
            $this->tripCircuit();

            return null;
        }
    }

    /**
     * @return list<string>
     */
    private function tokenizeWithIntl(string $text, string $language): array
    {
        $locale = match (LanguageCatalog::normalizeCode($language) ?? $language) {
            'jpn' => 'ja_JP',
            'zho', 'cmn' => 'zh_CN',
            'yue' => 'zh_HK',
            'tha' => 'th_TH',
            'lao' => 'lo_LA',
            'khm' => 'km_KH',
            'mya' => 'my_MM',
            default => 'root',
        };

        $iterator = IntlBreakIterator::createWordInstance($locale);
        $iterator->setText($text);

        $tokens = [];
        foreach ($iterator->getPartsIterator() as $part) {
            $cleaned = SubtitleText::canonicalComparable((string) $part);
            if ($cleaned !== '' && preg_match('/[\p{L}\p{N}]/u', $cleaned) === 1) {
                $tokens[] = $cleaned;
            }
        }

        return $tokens;
    }

    /**
     * @return list<string>
     */
    private function graphemeTokens(string $text): array
    {
        if (preg_match_all('/\X/u', $text, $matches) < 1) {
            return [];
        }

        $tokens = [];
        foreach ($matches[0] as $cluster) {
            if (preg_match('/[\p{L}\p{N}]/u', $cluster) === 1) {
                $tokens[] = $cluster;
            }
        }

        return $tokens;
    }

    /**
     * @param  list<string>  $rawTokens
     * @return array<int, array{index: int, text: string, normalizedText: string}>|null
     */
    private function buildValidatedTokens(array $rawTokens, string $sourceText): ?array
    {
        if ($rawTokens === []) {
            return null;
        }

        $tokens = [];
        foreach (array_values($rawTokens) as $raw) {
            $text = SubtitleText::canonicalComparable($raw);
            if ($text === '' || preg_match('/[\p{L}\p{N}]/u', $text) !== 1) {
                continue;
            }

            $tokens[] = [
                'index' => count($tokens),
                'text' => $text,
                'normalizedText' => $this->tokenValidator->normalizeTokenText($text),
            ];
        }

        if ($tokens === []) {
            return null;
        }

        if (! $this->tokenValidator->tokensMatchSourceText($tokens, $sourceText)) {
            return null;
        }

        return $tokens;
    }
}
