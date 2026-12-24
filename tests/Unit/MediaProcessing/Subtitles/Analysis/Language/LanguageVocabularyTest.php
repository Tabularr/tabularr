<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Analysis\Language;

use App\Core\Utils\Cast;
use App\Core\Utils\LanguageUtils;
use App\MediaProcessing\Subtitles\Analysis\Language\LanguageLetters;
use App\MediaProcessing\Subtitles\Analysis\Language\LanguageVocabulary;
use App\MediaProcessing\Subtitles\Analysis\Language\SubtitleTextStripper;
use App\MediaProcessing\Subtitles\Analysis\Language\TextLanguageDetector;
use App\MediaProcessing\Subtitles\Analysis\Language\WritingSystem;
use PHPUnit\Framework\TestCase;

final class LanguageVocabularyTest extends TestCase
{
    public function testEveryListNamesALanguageTheAppKnows(): void
    {
        $known = (new LanguageUtils())->getIso2ToNameMap();
        foreach ((new LanguageVocabulary())->lists() as $list) {
            self::assertArrayHasKey($list['language'], $known);
        }
    }

    public function testEveryWordIsWrittenInItsListsScript(): void
    {
        foreach ((new LanguageVocabulary())->lists() as $list) {
            $letters = '[' . $list['script']->characterClass() . ']';
            foreach ($list['words'] as $word) {
                self::assertSame(
                    1,
                    preg_match("/^(?:{$letters}|\\p{M}|')+$/u", $word),
                    "{$list['language']} word '$word' is not written in {$list['script']->value}",
                );
            }
        }
    }

    public function testNoListRepeatsAWord(): void
    {
        foreach ((new LanguageVocabulary())->lists() as $list) {
            $duplicates = array_keys(array_filter(array_count_values($list['words']), static fn(int $n): bool => $n > 1));
            self::assertSame([], $duplicates, $list['language']);
        }
    }

    /** A list longer than the others wins hits by its length, and a shorter one loses them. */
    public function testEveryListHoldsAboutAsManyWordsAsTheOthers(): void
    {
        $sizes = array_map(static fn(array $list): int => count($list['words']), (new LanguageVocabulary())->lists());
        sort($sizes);
        $middle = $sizes[intdiv(count($sizes), 2)];

        self::assertGreaterThanOrEqual(300, $middle);
        foreach ((new LanguageVocabulary())->lists() as $list) {
            self::assertEqualsWithDelta($middle, count($list['words']), $middle * 0.1, $list['key']);
        }
    }

    /** A letter the language does not write marks a text as another language, so no word of its own holds one. */
    public function testNoListHoldsAWordWithALetterItsLanguageDoesNotWrite(): void
    {
        $detector = new \ReflectionMethod(TextLanguageDetector::class, 'normalize');
        $instance = new TextLanguageDetector(new SubtitleTextStripper(), new LanguageVocabulary());
        foreach ((new LanguageVocabulary())->lists() as $list) {
            $foreign = LanguageLetters::foreignTo($list['key']);
            if ($foreign === null) {
                continue;
            }
            $words = array_filter($list['words'], static fn(string $word): bool => preg_match($foreign, Cast::toString($detector->invoke($instance, $word))) === 1);
            self::assertSame([], array_values($words), $list['key']);
        }
    }

    public function testEveryListOfTheLatinAndCyrillicAndArabicScriptsNamesItsLetters(): void
    {
        foreach ((new LanguageVocabulary())->lists() as $list) {
            if (in_array($list['script'], [WritingSystem::Latin, WritingSystem::Cyrillic, WritingSystem::Arabic], true)) {
                self::assertNotNull(LanguageLetters::foreignTo($list['key']), $list['key']);
            }
        }
    }

    public function testEveryListNamesTheShareOfATextItMustCover(): void
    {
        foreach ((new LanguageVocabulary())->lists() as $list) {
            self::assertGreaterThanOrEqual(0.1, $list['share'], $list['key']);
            self::assertLessThanOrEqual(0.6, $list['share'], $list['key']);
        }
    }

    public function testSerbianIsListedInBothOfItsScripts(): void
    {
        $scripts = [];
        foreach ((new LanguageVocabulary())->lists() as $list) {
            if ($list['language'] === 'SR') {
                $scripts[] = $list['script'];
            }
        }

        self::assertEqualsCanonicalizing([WritingSystem::Latin, WritingSystem::Cyrillic], $scripts);
    }

    /**
     * Twenty languages is the floor the detector was specified for.
     */
    public function testTheListsAndTheSingleLanguageScriptsCoverAtLeastTwentyLanguages(): void
    {
        $languages = array_column((new LanguageVocabulary())->lists(), 'language');
        foreach (WritingSystem::cases() as $script) {
            $languages[] = $script->language();
        }

        self::assertGreaterThanOrEqual(20, count(array_unique(array_filter($languages))));
    }
}
