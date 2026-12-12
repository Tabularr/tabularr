<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Cleaning;

use App\MediaProcessing\Subtitles\Cleaning\StrayCueNumbers;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A subtitle carries stray cue numbers when at least half of its cues, and at least two, end
 * with a row that holds only a number near their own index.
 *
 * Mirrors: src/MediaProcessing/Subtitles/Cleaning/StrayCueNumbers.php
 */
final class StrayCueNumbersTest extends TestCase
{
    /** @param list<string> $texts */
    #[DataProvider('subtitles')]
    public function testTellsASubtitleThatCarriesItsCueNumbers(array $texts, bool $stray): void
    {
        $cues = array_map(static fn(int $at, string $text): array => [$at + 1, $text], array_keys($texts), $texts);

        self::assertSame($stray, StrayCueNumbers::inMostCues($cues, 2));
    }

    /** @return iterable<string, array{list<string>, bool}> */
    public static function subtitles(): iterable
    {
        yield 'every cue carries its number' => [["Hello\n1", "There\n2", "Now\n3"], true];
        yield 'half of the cues carry a number near their own' => [["Hello\n2", 'There', "Now\n4", 'Go'], true];
        yield 'one cue of many ends with a number' => [['Hello', 'There', "The count is\n3", 'Now', 'Go'], false];
        yield 'a subtitle of one cue that ends with its number' => [["Hello\n1"], false];
        yield 'numbers far from the cues' => [["Hello\n10", "There\n20", "Now\n30"], false];
        yield 'a number on the only row' => [['1', '2', '3'], false];
        yield 'a number after words on the last row' => [["Hello\nroom 1", "There\nroom 2"], false];
    }
}
