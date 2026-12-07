<?php

namespace App\Services\Text;

use Illuminate\Support\Facades\Http;
use Throwable;
use Transliterator;

class LocalCueRomanizer
{
    public function romanize(string $sourceText, string $language): ?string
    {
        $cleaned = SubtitleText::collapseWhitespace($sourceText);
        if ($cleaned === '' || ! SubtitleText::hasNonLatinCues([['sourceText' => $cleaned]])) {
            return null;
        }

        $sidecarResult = $this->romanizeViaSidecar($cleaned, $language);
        if ($sidecarResult !== null) {
            return $sidecarResult;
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
            $request = Http::acceptJson()->connectTimeout(0.5)->timeout(2);
            $token = config('subtitles.cohere.token');
            if (is_string($token) && $token !== '') {
                $request = $request->withToken($token);
            }

            $response = $request->post($url.'/v1/nlp/prepare', [
                'cues' => [['text' => $text]],
                'language' => $language,
                'include_romanization' => true,
            ]);

            if (! $response->successful()) {
                return null;
            }

            $romanization = $response->json('cues.0.romanization');

            return is_string($romanization) && trim($romanization) !== ''
                ? SubtitleText::collapseWhitespace($romanization)
                : null;
        } catch (Throwable) {
            return null;
        }
    }
}
