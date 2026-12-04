<?php

declare(strict_types=1);

namespace Tests\Unit\MediaTable\Presets;

use App\Core\Utils\VisibleText;
use App\MediaTable\Presets\PresetLimits;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Covers {@see PresetLimits::fitDescription()}, the one cut of a description that came from outside. */
final class PresetLimitsTest extends TestCase
{
    /**
     * Long texts whose cut falls on a character that does not show, or on one of a pair that makes
     * one character, around the limit.
     *
     * @return iterable<string, array{string}>
     */
    public static function longDescriptions(): iterable
    {
        $marks = ["\u{200D}", "\u{200C}", "\u{3000}", "\u{00A0}", "\u{2028}", "\u{200B}", "\u{FEFF}", "\u{0301}", "\u{FE0F}", ' ', "\t", "\n"];
        foreach ($marks as $index => $mark) {
            foreach ([-3, -2, -1, 0, 1] as $offset) {
                $head = str_repeat('é', PresetLimits::DESCRIPTION_LENGTH + $offset);
                yield sprintf('mark %d at %+d', $index, $offset) => [$head . $mark . '👩' . $mark . 'words after it'];
                yield sprintf('emoji and mark %d at %+d', $index, $offset) => [$head . '👨' . $mark . '👩' . $mark . 'words'];
            }
        }
        yield 'a family emoji across the limit' => [str_repeat('a', PresetLimits::DESCRIPTION_LENGTH - 3) . "👨\u{200D}👩\u{200D}👧\u{200D}👦 words"];
        yield 'only spaces past the limit' => [str_repeat(' ', PresetLimits::DESCRIPTION_LENGTH + 20) . 'x'];
    }

    #[DataProvider('longDescriptions')]
    public function testAFittedDescriptionIsCleanWithinTheLimitAndFitsAgainAsItIs(string $long): void
    {
        $fitted = PresetLimits::fitDescription($long);

        self::assertLessThanOrEqual(PresetLimits::DESCRIPTION_LENGTH, mb_strlen($fitted));
        self::assertNull(PresetLimits::descriptionTooLong($fitted));
        self::assertSame($fitted, VisibleText::clean($fitted), 'Reading the fitted text again changes nothing.');
        self::assertSame($fitted, PresetLimits::fitDescription($fitted));
    }

    public function testADescriptionWithinTheLimitKeepsEveryCharacterThatShows(): void
    {
        $words = 'Shows 4K HDR files, 👨‍👩‍👧 and Фильмы, with  two spaces.';

        self::assertSame($words, PresetLimits::fitDescription("\u{200B} " . $words . " \n"));
    }
}
