<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Analysis\Language;

use App\Core\Utils\LanguageUtils;
use App\MediaProcessing\Subtitles\Analysis\Language\LanguageVocabulary;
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

    public function testListsStayNearOneHundredWords(): void
    {
        foreach ((new LanguageVocabulary())->lists() as $list) {
            self::assertLessThanOrEqual(150, count($list['words']), $list['language']);
            self::assertGreaterThanOrEqual(40, count($list['words']), $list['language']);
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
