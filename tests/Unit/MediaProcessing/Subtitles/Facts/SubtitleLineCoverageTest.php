<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Facts;

use App\MediaProcessing\Subtitles\Facts\SubtitleLineCounts;
use App\MediaProcessing\Subtitles\Facts\SubtitleLineCoverage;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A subtitle nobody marked as forced is judged forced by how few spoken lines it has: against
 * another subtitle of the video in its language when there is one, and by its lines a minute of
 * the video when there is none. The cases at each threshold come from the subtitle sync corpus,
 * where a full track had at most 2.4 times fewer lines than another full track in its language
 * and never fewer than 3.6 a minute, and a marked forced track had a median of 0.3 a minute.
 */
final class SubtitleLineCoverageTest extends TestCase
{
    private const int HOUR = 3_600_000;

    /** @return iterable<string, array{SubtitleLineCounts, ?int, bool}> */
    public static function cases(): iterable
    {
        yield 'a sibling with three times its lines' => [new SubtitleLineCounts(200, 600), self::HOUR, true];
        yield 'a sibling with just under three times its lines' => [new SubtitleLineCounts(200, 599), self::HOUR, false];
        yield 'a sibling with the most lines a full track had against another, 2.4 times' => [new SubtitleLineCounts(250, 600), self::HOUR, false];
        yield 'a forced track of 31 lines beside a full one of 812' => [new SubtitleLineCounts(31, 812), self::HOUR, true];
        yield 'a sibling is believed whatever the lines a minute' => [new SubtitleLineCounts(400, 1_300), self::HOUR, true];
        yield 'a short sibling says the subtitle is full, however few its lines a minute' => [new SubtitleLineCounts(30, 40), self::HOUR, false];
        yield 'no spoken line beside a sibling' => [new SubtitleLineCounts(0, 3), self::HOUR, true];
        yield 'no sibling, under two lines a minute' => [new SubtitleLineCounts(119, null), self::HOUR, true];
        yield 'no sibling, two lines a minute' => [new SubtitleLineCounts(120, null), self::HOUR, false];
        yield 'no sibling, the fewest lines a minute of a full track, 3.6' => [new SubtitleLineCounts(216, null), self::HOUR, false];
        yield 'no sibling and no video length' => [new SubtitleLineCounts(3, null), null, false];
        yield 'no sibling and a video of no length' => [new SubtitleLineCounts(3, null), 0, false];
        yield 'a sibling and no video length' => [new SubtitleLineCounts(3, 300), null, true];
    }

    #[DataProvider('cases')]
    public function testASubtitleWithFewLinesMayBeForced(SubtitleLineCounts $counts, ?int $videoMs, bool $mayBe): void
    {
        self::assertSame($mayBe, SubtitleLineCoverage::mayBeForced($counts, $videoMs));
    }

    /** The title words that already mark a subtitle of some lines keep doing so. */
    public function testATitleOfSignsSongsOrForcedNeedsNoWholeVideo(): void
    {
        self::assertFalse(SubtitleLineCoverage::runsTheWholeVideo(false, 'English Signs/Songs [Chihiro]'));
        self::assertFalse(SubtitleLineCoverage::runsTheWholeVideo(true));
        self::assertTrue(SubtitleLineCoverage::runsTheWholeVideo(false, 'English [CR]'));
    }
}
