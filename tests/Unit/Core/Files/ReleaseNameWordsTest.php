<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Files;

use App\Core\Files\ReleaseNameWords;
use PHPUnit\Framework\TestCase;

/**
 * {@see ReleaseNameWords} keeps everything from the first release word after the title to the
 * next ` - ` or the end of the name, passes over words inside brackets, and leaves English words
 * written in a title's letter case alone. {@see FileNameTitleTest} covers every quality name.
 */
final class ReleaseNameWordsTest extends TestCase
{
    /** @return list<string> */
    private static function kept(string $stem, int $start = 0): array
    {
        return array_map(static fn(array $span): string => substr($stem, $span[0], $span[1]), ReleaseNameWords::keptSpans($stem, $start));
    }

    public function testASceneNameKeepsEverythingFromItsFirstReleaseWord(): void
    {
        self::assertSame(['1080p.AMZN.WEB-DL.DDP5.1.H.264-NTb'], self::kept('Show.S01E01.The.Title.1080p.AMZN.WEB-DL.DDP5.1.H.264-NTb', 12));
    }

    /** A format that puts the title after the quality keeps only up to the next ` - `. */
    public function testAKeptRunEndsAtTheNextSeparator(): void
    {
        self::assertSame(['WEBDL-1080p Proper'], self::kept('Show - S01E01 - WEBDL-1080p Proper - The Long Title', 15));
    }

    public function testAWordInsideBracketsIsPassedOver(): void
    {
        self::assertSame([], self::kept('Show - S01E01 - [HDTV-1080p][x265] - The Long Title', 15));
    }

    public function testAWordBeforeTheStartIsPassedOver(): void
    {
        self::assertSame(['1080p.WEB'], self::kept('Show.2019.S01E01.Title.1080p.WEB', 17));
    }

    public function testEnglishWordsInATitlesLetterCaseAreNotReleaseWords(): void
    {
        self::assertSame([], self::kept('The Web of Proper Real Lies and Remastered Dreams'));
        self::assertSame(['WEB'], self::kept('The Title WEB'));
    }

    /** "Unknown" counts only as the last word, with what `{Quality Full}` adds after it. */
    public function testUnknownCountsOnlyAsTheLastWord(): void
    {
        self::assertSame(['Unknown Proper'], self::kept('Show - S01E01 - Title Unknown Proper', 15));
        self::assertSame([], self::kept('Show - S01E01 - Into the Unknown Lands', 15));
    }

    public function testAGroupAfterTheLastHyphenIsKeptOnlyInANameWithoutSpaces(): void
    {
        self::assertSame(['-GRP'], self::kept('Show.S01E01.The.Title-GRP', 12));
        self::assertSame([], self::kept('Show - S01E01 - Spider-Man', 15));
    }
}
