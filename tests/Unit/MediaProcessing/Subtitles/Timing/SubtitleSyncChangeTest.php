<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Timing;

use App\MediaProcessing\Subtitles\Timing\SubtitleSpeed;
use App\MediaProcessing\Subtitles\Timing\SubtitleSyncChange;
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

        self::assertSame(1500, $change->timeOf(1000));
        self::assertSame(-500, $change->timeOf(0));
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
}
