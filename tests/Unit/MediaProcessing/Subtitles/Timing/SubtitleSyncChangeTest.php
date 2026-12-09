<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Timing;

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
        self::assertSame('The speed is not one Basic Sync knows.', SubtitleSyncChange::fromValues(0, 'warp', 1.0)->getMessage());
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
        self::assertSame(1, $change->parts[0]->firstLine);
        self::assertNull($change->parts[0]->lastLine);
        self::assertSame(1500, $change->parts[0]->offsetMs);
        self::assertEqualsWithDelta(25 / 24, $change->parts[0]->factor, 1e-12);
        self::assertSame($change->timeOf(4000, 1), $change->timeOf(4000, 90_000));
        self::assertSame([], $change->takenOut(700));
    }

    /** Each line moves by the part that covers it, and a line no part covers is taken out. */
    public function testEachLineMovesByItsOwnPartAndALineNoPartCoversIsTakenOut(): void
    {
        $change = self::inParts([
            new SubtitleSyncPart(1, 3, 1.0, 1000),
            new SubtitleSyncPart(6, 8, 2.0, -500),
            new SubtitleSyncPart(10, null, 1.0, -60_000),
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
        $change = self::inParts([new SubtitleSyncPart(3, 4, 1.0, 0), new SubtitleSyncPart(5, 6, 1.0, 200)]);

        self::assertSame([1, 2, 7, 8], $change->takenOut(8));
        self::assertSame([1, 2], $change->takenOut(5));
    }

    /** One part over every line with no move is no change, and one that leaves a line out is one. */
    public function testOnePartOverEveryLineWithNoMoveIsNoChange(): void
    {
        self::assertTrue(self::inParts([new SubtitleSyncPart(1, null, 1.0, 0)])->isNoChange());
        self::assertFalse(self::inParts([new SubtitleSyncPart(2, null, 1.0, 0)])->isNoChange());
        self::assertFalse(self::inParts([new SubtitleSyncPart(1, 9, 1.0, 0)])->isNoChange());
        self::assertFalse(self::inParts([new SubtitleSyncPart(1, 9, 1.0, 0), new SubtitleSyncPart(10, null, 1.0, 0)])->isNoChange());
    }

    /**
     * @param list<SubtitleSyncPart> $parts
     */
    #[DataProvider('refusedParts')]
    public function testPartsThatOverlapRunOutOfOrderOrLeaveTheirRangeAreRefused(array $parts, string $reason): void
    {
        $result = SubtitleSyncChange::inParts($parts);

        self::assertTrue($result->isInvalidArgumentFailure());
        self::assertSame($reason, $result->getMessage());
    }

    /** @return iterable<string, array{list<SubtitleSyncPart>, string}> */
    public static function refusedParts(): iterable
    {
        yield 'no part' => [[], 'A change in parts needs at least one part.'];
        yield 'line zero' => [[new SubtitleSyncPart(0, 5, 1.0, 0)], 'Part 1 starts at line 0, and lines are numbered from 1.'];
        yield 'ends before it starts' => [[new SubtitleSyncPart(9, 5, 1.0, 0)], 'Part 1 ends at line 5, before its first line, 9.'];
        yield 'overlap' => [
            [new SubtitleSyncPart(1, 10, 1.0, 0), new SubtitleSyncPart(10, 20, 1.0, 0)],
            'Part 2 starts at line 10, which part 1 already covers.',
        ];
        yield 'out of order' => [
            [new SubtitleSyncPart(20, 30, 1.0, 0), new SubtitleSyncPart(1, 10, 1.0, 0)],
            'Part 2 starts at line 1, before part 1 starts at line 20, so the parts are out of order.',
        ];
        yield 'open part before another' => [
            [new SubtitleSyncPart(1, null, 1.0, 0), new SubtitleSyncPart(30, 40, 1.0, 0)],
            'Part 1 runs to the last line, so only the last part may.',
        ];
        yield 'offset' => [[new SubtitleSyncPart(1, 5, 1.0, -36_000_001)], 'The offset of part 1 is more than ten hours.'];
        yield 'factor' => [
            [new SubtitleSyncPart(1, 5, 1.0, 0), new SubtitleSyncPart(6, 9, 2.5, 0)],
            'The speed factor of part 2 is outside 0.5 to 2.',
        ];
    }

    public function testAChangeInPartsIsDescribedInWords(): void
    {
        self::assertSame(
            'In 3 parts, from earlier by 480 s to later by 0.1 s',
            self::inParts([new SubtitleSyncPart(1, 9, 1.0, 100), new SubtitleSyncPart(10, 20, 1.0, -480_000), new SubtitleSyncPart(22, null, 1.0, -2_000)])->describe(),
        );
        self::assertSame(
            'In 2 parts, later by 1 s, with a speed change',
            self::inParts([new SubtitleSyncPart(1, 9, 1.001, 1000), new SubtitleSyncPart(10, null, 1.0, 1000)])->describe(),
        );
        self::assertSame('In 1 part, later by 2 s', self::inParts([new SubtitleSyncPart(4, null, 1.0, 2000)])->describe());
        self::assertSame('Later by 2 s', self::inParts([new SubtitleSyncPart(1, null, 1.0, 2000)])->describe());
    }

    /** @param list<SubtitleSyncPart> $parts */
    private static function inParts(array $parts): SubtitleSyncChange
    {
        $change = SubtitleSyncChange::inParts($parts);
        self::assertTrue($change->isSuccess(), $change->getMessage());

        return $change->getValue();
    }
}
