<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Timing;

use App\Core\Utils\NameMark;
use App\MediaProcessing\Subtitles\Timing\SubtitleSpeed;
use App\MediaProcessing\Subtitles\Timing\SubtitleSyncChange;
use App\MediaProcessing\Subtitles\Timing\SubtitleSyncPart;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SubtitleSyncChangeTest extends TestCase
{
    public function testEachPairMultipliesByItsFirstRateOverItsSecond(): void
    {
        self::assertEqualsWithDelta(0.95904, SubtitleSpeed::FilmToPal->factor(1.0), 0.00001);
        self::assertEqualsWithDelta(1.04271, SubtitleSpeed::PalToFilm->factor(1.0), 0.00001);
        self::assertEqualsWithDelta(0.999, SubtitleSpeed::FilmToCinema->factor(1.0), 0.00001);
        self::assertEqualsWithDelta(1.001, SubtitleSpeed::CinemaToFilm->factor(1.0), 0.00001);
        self::assertSame(0.96, SubtitleSpeed::CinemaToPal->factor(1.0));
        self::assertEqualsWithDelta(1.041667, SubtitleSpeed::PalToCinema->factor(1.0), 0.000001);
        self::assertSame(1.0, SubtitleSpeed::None->factor(3.0));
        self::assertSame(1.25, SubtitleSpeed::Custom->factor(1.25));
    }

    public function testATimeIsScaledThenMoved(): void
    {
        $change = SubtitleSyncChange::fromValues(-500, 'custom', 2.0)->getValue();

        self::assertSame(1500, $change->timeOf(1000, 1));
        self::assertSame(-500, $change->timeOf(0, 1));
    }

    public function testNoOffsetAndNoSpeedIsNoChange(): void
    {
        self::assertTrue(SubtitleSyncChange::fromValues(0, 'none', 1.7)->getValue()->isNoChange());
        self::assertTrue(SubtitleSyncChange::fromValues('0', 'custom', 1.0)->getValue()->isNoChange());
        self::assertFalse(SubtitleSyncChange::fromValues(1, 'none', 1.0)->getValue()->isNoChange());
        self::assertFalse(SubtitleSyncChange::fromValues(0, '25_24', 1.0)->getValue()->isNoChange());
    }

    public function testValuesOutsideTheirRangeAreRefused(): void
    {
        self::assertSame(NameMark::fromStars('The speed is not one *Basic Sync* knows.'), SubtitleSyncChange::fromValues(0, 'warp', 1.0)->getMessage());
        self::assertSame('The offset is more than ten hours.', SubtitleSyncChange::fromValues(36_000_001, 'none', 1.0)->getMessage());
        self::assertTrue(SubtitleSyncChange::fromValues(-36_000_000, 'none', 1.0)->isSuccess());
        self::assertSame('The custom speed factor is outside 0.5 to 2.', SubtitleSyncChange::fromValues(0, 'custom', 0.49)->getMessage());
        self::assertTrue(SubtitleSyncChange::fromValues(0, 'custom', 2.0)->isSuccess());
        self::assertTrue(SubtitleSyncChange::fromValues(0, 'custom', 0.5)->isSuccess());
        self::assertTrue(SubtitleSyncChange::fromValues(0, 'custom', 2.01)->isFailure());
    }

    public function testTheChangeIsDescribedInWords(): void
    {
        self::assertSame('Later by 1.25 s', SubtitleSyncChange::fromValues(1250, 'none', 1.0)->getValue()->describe());
        self::assertSame('Earlier by 0.5 s, speed 25 to 23.976 fps', SubtitleSyncChange::fromValues(-500, '25_23.976', 1.0)->getValue()->describe());
        self::assertSame('Speed times 1.0427', SubtitleSyncChange::fromValues(0, 'custom', 1.0427)->getValue()->describe());
        self::assertSame('No timing change', SubtitleSyncChange::fromValues(0, 'none', 1.0)->getValue()->describe());
    }

    /** One offset and one speed are one part that covers every line, so nothing is taken out. */
    public function testOneOffsetAndSpeedIsOnePartCoveringEveryLine(): void
    {
        $change = SubtitleSyncChange::fromValues(1500, '25_24', 1.0)->getValue();

        self::assertCount(1, $change->parts);
        self::assertSame(1, $change->parts[0]->firstLine());
        self::assertNull($change->parts[0]->lastLine());
        self::assertSame(1500, $change->parts[0]->offsetMs);
        self::assertEqualsWithDelta(25 / 24, $change->parts[0]->factor, 1e-12);
        self::assertSame($change->timeOf(4000, 1), $change->timeOf(4000, 90_000));
        self::assertSame([], $change->takenOut(700));
    }

    /** Each line moves by the part that covers it, and a line no part covers is taken out. */
    public function testEachLineMovesByItsOwnPartAndALineNoPartCoversIsTakenOut(): void
    {
        $change = self::inParts([
            SubtitleSyncPart::range(1, 3, 1.0, 1000),
            SubtitleSyncPart::range(6, 8, 2.0, -500),
            SubtitleSyncPart::range(10, null, 1.0, -60_000),
        ]);

        self::assertSame(3000, $change->timeOf(2000, 3));
        self::assertNull($change->timeOf(2000, 4));
        self::assertSame(3500, $change->timeOf(2000, 6));
        self::assertSame(-58_000, $change->timeOf(2000, 10));
        self::assertSame([5_000, 6_000], $change->cueTimes(4_000, 5_000, 2));
        self::assertNull($change->cueTimes(4_000, 5_000, 5));
        self::assertTrue($change->takesOut(9));
        self::assertFalse($change->takesOut(12));
        self::assertSame([4, 5, 9], $change->takenOut(40));
        self::assertFalse($change->isNoChange());
    }

    /** Lines past the last part are taken out when it ends before the last line. */
    public function testLinesAfterTheLastPartAndBeforeTheFirstAreTakenOut(): void
    {
        $change = self::inParts([SubtitleSyncPart::range(3, 4, 1.0, 0), SubtitleSyncPart::range(5, 6, 1.0, 200)]);

        self::assertSame([1, 2, 7, 8], $change->takenOut(8));
        self::assertSame([1, 2], $change->takenOut(5));
    }

    /**
     * An ASS file stored by style holds the lines of one stretch of the video scattered among
     * those of another, so each part lists its own lines, and the parts keep the order of the
     * stretches they move.
     */
    public function testAPartListsLinesScatteredThroughTheFile(): void
    {
        $change = self::inParts([
            new SubtitleSyncPart([1, 2, 5, 6], 1.0, 1000),
            new SubtitleSyncPart([3, 7, 8], 1.0, -4000, true),
        ]);

        self::assertSame(3000, $change->timeOf(2000, 5));
        self::assertSame(-2000, $change->timeOf(2000, 3));
        self::assertSame(-2000, $change->timeOf(2000, 12));
        self::assertSame([4], $change->takenOut(12));
        self::assertSame([0, 0, 1, null, 0, 0, 1, 1], array_map($change->partIndexOf(...), range(1, 8)));
    }

    /** One part over every line with no move is no change, and one that leaves a line out is one. */
    public function testOnePartOverEveryLineWithNoMoveIsNoChange(): void
    {
        self::assertTrue(self::inParts([SubtitleSyncPart::range(1, null, 1.0, 0)])->isNoChange());
        self::assertFalse(self::inParts([SubtitleSyncPart::range(2, null, 1.0, 0)])->isNoChange());
        self::assertFalse(self::inParts([SubtitleSyncPart::range(1, 9, 1.0, 0)])->isNoChange());
        self::assertFalse(self::inParts([SubtitleSyncPart::range(1, 9, 1.0, 0), SubtitleSyncPart::range(10, null, 1.0, 0)])->isNoChange());
    }

    /**
     * @param list<SubtitleSyncPart> $parts
     */
    #[DataProvider('refusedParts')]
    public function testPartsThatShareALineListNoneOrRunOutOfOrderAreRefused(array $parts, string $reason): void
    {
        $result = SubtitleSyncChange::inParts($parts);

        self::assertTrue($result->isInvalidArgumentFailure());
        self::assertSame($reason, $result->getMessage());
    }

    /** @return iterable<string, array{list<SubtitleSyncPart>, string}> */
    public static function refusedParts(): iterable
    {
        yield 'no part' => [[], 'A change in parts needs at least one part.'];
        yield 'line zero' => [[SubtitleSyncPart::range(0, 5, 1.0, 0)], 'Part 1 starts at line 0, and lines are numbered from 1.'];
        yield 'no line' => [[new SubtitleSyncPart([], 1.0, 0)], 'Part 1 lists no line.'];
        yield 'out of the order of the file' => [[new SubtitleSyncPart([4, 9, 7], 1.0, 0)], 'Part 1 lists its lines out of the order of the file.'];
        yield 'overlap' => [
            [SubtitleSyncPart::range(1, 10, 1.0, 0), SubtitleSyncPart::range(10, 20, 1.0, 0)],
            'Line 10 is in part 1 and in part 2.',
        ];
        yield 'two parts through the end' => [
            [SubtitleSyncPart::range(1, null, 1.0, 0), SubtitleSyncPart::range(30, null, 1.0, 0)],
            'Parts 1 and 2 both run through the end of the file, so only one may.',
        ];
        yield 'a part through the end before another' => [
            [SubtitleSyncPart::range(1, null, 1.0, 0), SubtitleSyncPart::range(30, 40, 1.0, 0)],
            "Part 1 runs through the end of the file, which another part's line 40 is in.",
        ];
        yield 'offset' => [[SubtitleSyncPart::range(1, 5, 1.0, -36_000_001)], 'The offset of part 1 is more than ten hours.'];
        yield 'factor' => [
            [SubtitleSyncPart::range(1, 5, 1.0, 0), SubtitleSyncPart::range(6, 9, 2.5, 0)],
            'The speed factor of part 2 is outside 0.5 to 2.',
        ];
    }

    public function testAChangeInPartsIsDescribedInWords(): void
    {
        self::assertSame(
            'In 3 parts, from earlier by 480 s to later by 0.1 s',
            self::inParts([SubtitleSyncPart::range(1, 9, 1.0, 100), SubtitleSyncPart::range(10, 20, 1.0, -480_000), SubtitleSyncPart::range(22, null, 1.0, -2_000)])->describe(),
        );
        self::assertSame(
            'In 2 parts, later by 1 s, with a speed change',
            self::inParts([SubtitleSyncPart::range(1, 9, 1.001, 1000), SubtitleSyncPart::range(10, null, 1.0, 1000)])->describe(),
        );
        self::assertSame('In 1 part, later by 2 s', self::inParts([SubtitleSyncPart::range(4, null, 1.0, 2000)])->describe());
        self::assertSame('Later by 2 s', self::inParts([SubtitleSyncPart::range(1, null, 1.0, 2000)])->describe());
    }

    /** @param list<SubtitleSyncPart> $parts */
    private static function inParts(array $parts): SubtitleSyncChange
    {
        $change = SubtitleSyncChange::inParts($parts);
        self::assertTrue($change->isSuccess(), $change->getMessage());

        return $change->getValue();
    }

    /** A line taken out between two lines that moved alike is kept with the part of the line before it. */
    public function testAKeptLineMovesWithThePartBeforeIt(): void
    {
        $change = self::inParts([SubtitleSyncPart::range(1, 3, 1.0, -500), SubtitleSyncPart::range(5, null, 1.0, -480)]);
        $spans = [1 => [1_000, 3_000], 2 => [5_000, 7_000], 3 => [9_000, 11_000], 4 => [13_000, 15_000], 5 => [17_000, 19_000], 6 => [21_000, 23_000]];

        $kept = $change->keeping([4], $spans);

        self::assertSame([], $kept->takenOut(6));
        self::assertSame(12_500, $kept->timeOf(13_000, 4));
        self::assertSame([4], $change->takenOut(6), 'The change it came from is left as it was.');
    }

    /** The first line, with no line before it, joins the part of the line after it. */
    public function testAKeptFirstLineMovesWithThePartAfterIt(): void
    {
        $change = self::inParts([SubtitleSyncPart::range(2, null, 1.0, 2_000)]);

        $kept = $change->keeping([1], [1 => [500, 1_500], 2 => [4_000, 5_000], 3 => [8_000, 9_000]]);

        self::assertSame(2_500, $kept->timeOf(500, 1));
    }

    /**
     * The lines of a scene the video lacks land after the next part has started under the part
     * before them, and before the part before them ended under the next part, so they have no
     * place between their neighbors. They are kept after the line before them, each starting where
     * the line before it ends and keeping its own length, so the lines stay in order and none
     * flashes by.
     */
    public function testALineOfASceneTheVideoLacksIsKeptAfterTheLineBeforeIt(): void
    {
        $change = self::inParts([SubtitleSyncPart::range(1, 2, 1.0, 0), SubtitleSyncPart::range(5, null, 1.0, -90_000)]);
        $spans = [1 => [10_000, 12_000], 2 => [20_000, 22_000], 3 => [60_000, 62_500], 4 => [100_000, 103_000], 5 => [120_000, 122_000], 6 => [130_000, 132_000]];

        $kept = $change->keeping([3, 4], $spans);

        self::assertSame([], $kept->takenOut(6), 'Line 3 lands at 60 s under the part before it, after line 5 starts at 30 s, and before the video starts under the part after it, so it has no place, and is kept.');
        self::assertTrue($kept->isPlaced(3));
        self::assertTrue($kept->isPlaced(4));
        self::assertFalse($kept->isPlaced(2));
        self::assertSame([22_000, 24_500], $kept->cueTimes(60_000, 62_500, 3), 'Line 3 starts where line 2 ends and keeps its 2.5 s.');
        self::assertSame([24_500, 27_500], $kept->cueTimes(100_000, 103_000, 4), 'Line 4 starts where line 3 ends and keeps its 3 s.');
    }

    /**
     * A placed line starts when the line before it ends as the file is written. The retimer ends
     * a line that runs over a join where the next part starts, so line 1 ends at 11 s, where line
     * 3 starts, and the placed line starts there too: it never starts after the line after it,
     * and only two lines show at once.
     */
    public function testAPlacedLineStartsWhereTheLineBeforeItEndsAtTheJoin(): void
    {
        $change = self::inParts([SubtitleSyncPart::range(1, 1, 1.0, 0), SubtitleSyncPart::range(3, null, 1.0, -60_000)]);
        $spans = [1 => [10_000, 14_000], 2 => [40_000, 42_000], 3 => [71_000, 73_000]];

        $kept = $change->keeping([2], $spans);

        self::assertSame([11_000, 13_000], $kept->cueTimes(40_000, 42_000, 2), 'Line 1 runs to 14 s, and the retimer ends it at 11 s, where line 3 starts.');
    }

    /**
     * A line before the placed line that itself starts after the next part's first line keeps its
     * whole length in the written file, so it still shows when the line after the placed line
     * has started. The placed line then waits until that line ends, though the line after it
     * started earlier, because starting it with the line after it would show three lines at once.
     */
    public function testAPlacedLineAfterALineThatCrossesTheNextPartWaitsForItToEnd(): void
    {
        $change = self::inParts([SubtitleSyncPart::range(1, 2, 1.0, 0), SubtitleSyncPart::range(4, null, 1.0, -55_000)]);
        $spans = [1 => [10_000, 12_000], 2 => [20_000, 24_000], 3 => [40_000, 42_000], 4 => [71_000, 77_000], 5 => [90_000, 92_000]];

        $kept = $change->keeping([3], $spans);

        self::assertTrue($kept->isPlaced(3));
        self::assertSame([24_000, 26_000], $kept->cueTimes(40_000, 42_000, 3), 'Line 2 starts at 20 s, after line 4 starts at 16 s, so the retimer keeps it to 24 s.');
        $shown = array_map(static fn(int $line): array => $kept->cueTimes($spans[$line][0], $spans[$line][1], $line) ?? [0, 0], [1, 2, 3, 4, 5]);
        self::assertSame(2, self::mostShownAtOnce($shown));
    }

    /**
     * The most cues that show at the same moment.
     *
     * @param list<array{int, int}> $cues
     */
    private static function mostShownAtOnce(array $cues): int
    {
        $most = 0;
        foreach ($cues as [$start]) {
            $most = max($most, count(array_filter($cues, static fn(array $cue): bool => $cue[0] <= $start && $start < $cue[1])));
        }

        return $most;
    }

    /**
     * Keep Every Line holds the lines a sync would end before the start of the video one after
     * another from the start, in the order of the file, rather than all at once at the start: a
     * cold open of signs that fits before the first line that stays keeps each sign's own length,
     * and one that does not keeps at least 1 s of each, or its own length when shorter, so the
     * signs that do not fit show over the first lines that stay.
     *
     * @return iterable<string, array{int, list<array{int, int}>}>
     */
    public static function coldOpens(): iterable
    {
        // Six signs of 0.9 s a second apart, which a part moved 8 s earlier ends before the start,
        // and the first line that stays, at 9 s before the change and so at 1 s after it.
        yield 'six signs of 0.9 s keep their own lengths past the line at 1 s' => [9_000, [[0, 900], [900, 1_800], [1_800, 2_700], [2_700, 3_600], [3_600, 4_500], [4_500, 5_400]]];
        // The same signs with the first line that stays at 14 s, so at 6 s, where all 5.4 s fit.
        yield 'six signs that fit keep their own lengths' => [14_000, [[0, 900], [900, 1_800], [1_800, 2_700], [2_700, 3_600], [3_600, 4_500], [4_500, 5_400]]];
        // The first line that stays starts at the start of the video, so nothing fits before it.
        yield 'no room keeps their own lengths' => [8_000, [[0, 900], [900, 1_800], [1_800, 2_700], [2_700, 3_600], [3_600, 4_500], [4_500, 5_400]]];
    }

    /** @param list<array{int, int}> $slots */
    #[DataProvider('coldOpens')]
    public function testHeldLinesPlayOneAfterAnotherBeforeTheFirstLineThatStays(int $stayingStartMs, array $slots): void
    {
        $change = self::inParts([SubtitleSyncPart::everyLine(1.0, -8_000)]);
        $spans = [];
        for ($line = 1; $line <= 6; $line++) {
            $spans[$line] = [$line * 1_000, $line * 1_000 + 900];
        }
        $spans[7] = [$stayingStartMs, $stayingStartMs + 1_500];

        $kept = $change->keeping(array_keys($spans), $spans);

        $times = [];
        for ($line = 1; $line <= 6; $line++) {
            self::assertTrue($kept->isHeldAtStart($line));
            $times[] = $kept->cueTimes($spans[$line][0], $spans[$line][1], $line);
        }
        self::assertSame($slots, $times);
        self::assertSame([$stayingStartMs - 8_000, $stayingStartMs - 6_500], $kept->cueTimes($spans[7][0], $spans[7][1], 7), 'The line that stays keeps its place.');
    }

    /**
     * Held lines longer than a second share the time before the first line that stays in
     * proportion to their lengths, but each keeps at least 1 s, so three signs of 3 s before a line
     * at 2 s show 1 s each and the third shows over that line.
     */
    public function testAHeldLineKeepsAtLeastOneSecond(): void
    {
        $change = self::inParts([SubtitleSyncPart::everyLine(1.0, -20_000)]);
        $spans = [1 => [1_000, 4_000], 2 => [5_000, 8_000], 3 => [9_000, 12_000], 4 => [22_000, 24_000]];

        $kept = $change->keeping([1, 2, 3], $spans);

        self::assertSame([0, 1_000], $kept->cueTimes(1_000, 4_000, 1));
        self::assertSame([1_000, 2_000], $kept->cueTimes(5_000, 8_000, 2));
        self::assertSame([2_000, 3_000], $kept->cueTimes(9_000, 12_000, 3));
        self::assertSame([2_000, 4_000], $kept->cueTimes(22_000, 24_000, 4));
    }

    /**
     * A cold open of signs that the speech check reads as lines whose scene the video lacks, so no
     * part covers them, is held at the start one after another when the part of the line after them
     * would move them before the start, as 691 found in a subtitle 15 s late: six signs of 0.9 s
     * from 0.1 s, and the first line that stays at 36.7 s, which moves to 21.67 s.
     */
    public function testSignsInNoPartThatTheSyncWouldMoveBeforeTheStartAreHeldThere(): void
    {
        $change = self::inParts([SubtitleSyncPart::range(7, null, 1.0, -15_030)]);
        $spans = [];
        for ($line = 1; $line <= 6; $line++) {
            $spans[$line] = [100 + ($line - 1) * 900, 1_000 + ($line - 1) * 900];
        }
        $spans[7] = [36_700, 39_540];
        $spans[8] = [39_670, 41_210];

        $kept = $change->keeping([1, 2, 3, 4, 5, 6], $spans);

        $times = [];
        for ($line = 1; $line <= 6; $line++) {
            self::assertTrue($kept->isHeldAtStart($line), 'Sign ' . $line . ' is held at the start.');
            self::assertFalse($kept->isPlaced($line), 'Sign ' . $line . ' is no line placed after the line before it.');
            $times[] = $kept->cueTimes($spans[$line][0], $spans[$line][1], $line);
        }
        self::assertSame([[0, 900], [900, 1_800], [1_800, 2_700], [2_700, 3_600], [3_600, 4_500], [4_500, 5_400]], $times);
        self::assertSame([21_670, 24_510], $kept->cueTimes(36_700, 39_540, 7));
        self::assertSame([], $kept->takenOutOf($spans));
    }

    /** A line in no part that the part after it moves past the start still has no place and is placed, as before. */
    public function testALineInNoPartThatLandsAfterTheStartIsStillPlaced(): void
    {
        $change = self::inParts([SubtitleSyncPart::range(1, 1, 1.0, 0), SubtitleSyncPart::range(3, null, 1.0, -10_000)]);
        $spans = [1 => [20_000, 22_000], 2 => [40_000, 42_000], 3 => [30_000, 32_000]];

        $kept = $change->keeping([2], $spans);

        self::assertFalse($kept->isHeldAtStart(2));
        self::assertTrue($kept->isPlaced(2));
    }

    /**
     * When the part after a missing scene starts right where the line before the scene ends,
     * the scene's lines have no time of their own. The first starts there, and each next one
     * starts where the kept line before it ends, so a player shows them one after another, each
     * for its own length, rather than all of them at once.
     */
    public function testARunOfPlacedLinesWithNoRoomPlaysOneAfterAnother(): void
    {
        $change = self::inParts([SubtitleSyncPart::range(1, 1, 1.0, 0), SubtitleSyncPart::range(5, null, 1.0, -40_000)]);
        $spans = [1 => [10_000, 12_000], 2 => [20_000, 22_000], 3 => [23_000, 26_000], 4 => [27_000, 28_500], 5 => [52_000, 54_000]];

        $kept = $change->keeping([2, 3, 4], $spans);

        self::assertSame([12_000, 14_000], $kept->cueTimes(20_000, 22_000, 2), 'Line 2 starts where line 1 ends, which is where line 5 starts.');
        self::assertSame([14_000, 17_000], $kept->cueTimes(23_000, 26_000, 3), 'Line 3 starts where line 2 ends and keeps its 3 s.');
        self::assertSame([17_000, 18_500], $kept->cueTimes(27_000, 28_500, 4), 'Line 4 starts where line 3 ends and keeps its 1.5 s.');
    }
}
