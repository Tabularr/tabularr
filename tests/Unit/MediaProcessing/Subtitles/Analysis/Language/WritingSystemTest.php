<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Analysis\Language;

use App\Core\Utils\LanguageUtils;
use App\MediaProcessing\Subtitles\Analysis\Language\LanguageVocabulary;
use App\MediaProcessing\Subtitles\Analysis\Language\WritingSystem;
use PHPUnit\Framework\TestCase;

final class WritingSystemTest extends TestCase
{
    public function testEveryCharacterClassCompiles(): void
    {
        foreach (WritingSystem::cases() as $script) {
            self::assertNotFalse(@preg_match('/[' . $script->characterClass() . ']/u', ''), $script->value);
        }
    }

    public function testEachScriptMatchesItsOwnLetters(): void
    {
        $samples = [
            'Latin' => 'a', 'Cyrillic' => 'ж', 'Arabic' => 'ب', 'Devanagari' => 'क', 'Greek' => 'λ',
            'Hebrew' => 'ש', 'Thai' => 'ก', 'Hangul' => '한', 'Han' => '中', 'Kana' => 'の',
            'Tamil' => 'த', 'Telugu' => 'త', 'Kannada' => 'ಕ', 'Malayalam' => 'മ', 'Bengali' => 'ব',
            'Gujarati' => 'ગ', 'Gurmukhi' => 'ਪ', 'Sinhala' => 'ස', 'Khmer' => 'ក', 'Lao' => 'ລ',
            'Myanmar' => 'မ', 'Georgian' => 'ქ', 'Armenian' => 'հ', 'Ethiopic' => 'አ',
        ];
        foreach (WritingSystem::cases() as $script) {
            self::assertSame(1, preg_match('/[' . $script->characterClass() . ']/u', $samples[$script->value]), $script->value);
        }
    }

    public function testKanaCoversHiraganaAndKatakana(): void
    {
        self::assertSame(2, preg_match_all('/[' . WritingSystem::Kana->characterClass() . ']/u', 'のカ'));
    }

    public function testAScriptNamesALanguageExactlyWhenNoWordListReadsIt(): void
    {
        $listed = [];
        foreach ((new LanguageVocabulary())->lists() as $list) {
            $listed[$list['script']->value] = true;
        }
        foreach (WritingSystem::cases() as $script) {
            self::assertSame(isset($listed[$script->value]), $script->language() === null, $script->value);
        }
    }

    public function testEveryNamedLanguageIsOneTheAppKnows(): void
    {
        $known = (new LanguageUtils())->getIso2ToNameMap();
        foreach (WritingSystem::cases() as $script) {
            $language = $script->language();
            if ($language !== null) {
                self::assertArrayHasKey($language, $known, $script->value);
            }
        }
    }

    public function testLogographicScriptsWeighThreeLetters(): void
    {
        self::assertSame(3, WritingSystem::Han->letterWeight());
        self::assertSame(3, WritingSystem::Kana->letterWeight());
        self::assertSame(3, WritingSystem::Hangul->letterWeight());
        self::assertSame(1, WritingSystem::Latin->letterWeight());
    }
}
