<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\User\Find;

use App\Tasks\User\Find\TitleComparisonReport;
use PHPUnit\Framework\TestCase;

final class TitleComparisonReportTest extends TestCase
{
    public function testAnEpisodeUnderTheAverageReadsHowFarUnder(): void
    {
        self::assertSame(
            "Bitrate 1.2 Mb/s, 71.93% under the season's 4.28 Mb/s",
            TitleComparisonReport::deviation('bitrate', 1_200_000, 4_275_000)->summary,
        );
    }

    public function testAnEpisodeOverTheAverageReadsHowFarOver(): void
    {
        self::assertSame(
            "Duration 1:26:30, 84.7% over the season's 46:50",
            TitleComparisonReport::deviation('duration', 5190, 2810)->summary,
        );
    }

    /** With Flag Longer Episodes Too on, a season with no average still flags an episode with a duration. */
    public function testASeasonWithNoAverageNamesBothValuesAndDividesByNothing(): void
    {
        self::assertSame(
            "Duration 43:00, compared with the season's 0:00",
            TitleComparisonReport::deviation('duration', 2580, 0)->summary,
        );
    }

    public function testAPercentDropsItsTrailingZeros(): void
    {
        self::assertSame('100', TitleComparisonReport::percent(100.0));
        self::assertSame('12.5', TitleComparisonReport::percent(12.5));
    }
}
