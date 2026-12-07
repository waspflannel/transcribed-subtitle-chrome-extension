<?php

namespace Tests\Unit;

use App\Services\Text\LocalCueTokenizer;
use App\Services\TranslationAnalysis\LearningTokenOutputValidator;
use Tests\TestCase;

class LocalCueTokenizerTest extends TestCase
{
    public function test_tokenizes_spaced_contractions_cjk_korean_thai_and_arabic_with_validator_parity(): void
    {
        $validator = new LearningTokenOutputValidator;
        $tokenizer = new LocalCueTokenizer($validator);

        $cases = [
            ['eng', "Hello, world! It's 2026."],
            ['fra', "C'est l'été d'aujourd'hui."],
            ['jpn', '今日はいい天気ですね'],
            ['kor', '안녕하세요 여러분'],
            ['tha', 'สวัสดีครับผม'],
            ['ara', 'مرحبا بكم جميعا'],
        ];

        foreach ($cases as [$language, $text]) {
            $tokens = $tokenizer->tokenize($text, $language);

            $this->assertNotEmpty($tokens, "Expected non-empty tokens for {$language}");
            $validated = $validator->validatedGeneratedTokens($tokens, 0);
            $this->assertTrue(
                $validator->tokensMatchSourceText($validated, $text),
                "Tokens failed LearningTokenOutputValidator parity for {$language}: {$text}",
            );
        }
    }

    public function test_french_contractions_stay_intact_as_single_tokens(): void
    {
        $tokenizer = new LocalCueTokenizer(new LearningTokenOutputValidator);
        $tokens = $tokenizer->tokenize("C'est l'heure", 'fra');

        $this->assertSame(["C'est", "l'heure"], array_column($tokens, 'text'));
        $this->assertSame(["c'est", "l'heure"], array_column($tokens, 'normalizedText'));
    }
}
