<?php

namespace App\Services\Text;

use App\Services\Languages\LanguageCatalog;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Throwable;
use Transliterator;

class LocalCueRomanizer
{
    private const CIRCUIT_KEY = 'cohere_sidecar_nlp_circuit_open';

    private const SIDECAR_ROMANIZATION_LANGUAGES = ['jpn', 'zho', 'cmn'];

    public static function supportsSidecarRomanization(string $language): bool
    {
        $normalized = LanguageCatalog::normalizeCode($language) ?? strtolower(trim($language));

        return in_array($normalized, self::SIDECAR_ROMANIZATION_LANGUAGES, true);
    }

    public function romanize(string $sourceText, string $language, bool $allowSidecar = true): ?string
    {
        $cleaned = SubtitleText::collapseWhitespace($sourceText);
        if ($cleaned === '' || ! SubtitleText::hasNonLatinCues([['sourceText' => $cleaned]])) {
            return null;
        }

        if ($allowSidecar && self::supportsSidecarRomanization($language)) {
            $sidecarResult = $this->romanizeViaSidecar($cleaned, $language);
            if ($sidecarResult !== null) {
                return $sidecarResult;
            }
        }

        // ICU Any-Latin transliterates Han characters as Mandarin Pinyin (wrong for
        // Japanese/Cantonese) and turns abjads (Arabic/Hebrew/Persian/Urdu) into
        // vowelless consonant strings; leave those to AI romanization.
        $normalizedLang = LanguageCatalog::normalizeCode($language) ?? strtolower(trim($language));
        if (
            in_array($normalizedLang, ['jpn', 'yue', 'ara', 'heb', 'fas', 'urd'], true)
            || preg_match('/[\x{0590}-\x{05FF}\x{0600}-\x{06FF}]/u', $cleaned) === 1
        ) {
            return null;
        }

        if (class_exists(Transliterator::class)) {
            $transliterator = Transliterator::create('Any-Latin; Latin-ASCII');
            if ($transliterator !== null) {
                $romanized = $transliterator->transliterate($cleaned);
                if (is_string($romanized)) {
                    $normalized = SubtitleText::collapseWhitespace($romanized);
                    if ($normalized !== '' && $normalized !== $cleaned) {
                        return $normalized;
                    }
                }
            }
        }

        return null;
    }

    private function romanizeViaSidecar(string $text, string $language): ?string
    {
        if (! self::supportsSidecarRomanization($language)) {
            return null;
        }
        if (! config('subtitles.two_speed.sidecar_nlp_enabled', true)) {
            return null;
        }
        if (app()->runningUnitTests() && ! config('subtitles.two_speed.sidecar_nlp_in_tests', false)) {
            return null;
        }

        $url = rtrim((string) config('subtitles.cohere.url', ''), '/');
        if ($url === '') {
            return null;
        }

        try {
            if (Cache::get(self::CIRCUIT_KEY, false)) {
                return null;
            }
        } catch (Throwable) {
            // Ignore cache errors.
        }

        try {
            $request = Http::acceptJson()->connectTimeout(0.5)->timeout(2);
            $token = config('subtitles.cohere.token');
            if (is_string($token) && $token !== '') {
                $request = $request->withToken($token);
            }

            $response = $request->post($url.'/v1/nlp/prepare', [
                'source_language' => $language,
                'include_romanization' => true,
                'cues' => [['cueId' => 'cue-0', 'index' => 0, 'sourceText' => $text]],
            ]);

            if (! $response->successful()) {
                if ($response->serverError()) {
                    try {
                        Cache::put(self::CIRCUIT_KEY, true, now()->addSeconds(15));
                    } catch (Throwable) {
                    }
                }

                return null;
            }

            $romanization = $response->json('cues.0.romanization');

            return is_string($romanization) && trim($romanization) !== ''
                ? SubtitleText::collapseWhitespace($romanization)
                : null;
        } catch (Throwable) {
            try {
                Cache::put(self::CIRCUIT_KEY, true, now()->addSeconds(15));
            } catch (Throwable) {
            }

            return null;
        }
    }
}
