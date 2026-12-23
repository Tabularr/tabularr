<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Splitting;

use App\MediaProcessing\Splitting\ExactCutPlan;
use App\MediaProcessing\Splitting\ExactCutPoint;
use PHPUnit\Framework\TestCase;

/** The room an exact cut needs beside its output, read from where its cuts stand in the file. */
final class ExactCutPlanTest extends TestCase
{
    /** @param list<int>|null $places */
    private static function plan(?array $places): ExactCutPlan
    {
        $points = [new ExactCutPoint(60.2, 62.4, 55, 60.2, 0, 57.6), new ExactCutPoint(120.2, 122.4, 55, 120.2, 0, 117.6)];

        return new ExactCutPlan(['codec_name' => 'h264'], [], 0.0, 0.0, $points, places: $places);
    }

    public function testTheLargestPartIsReadFromTheBytesBetweenTheCuts(): void
    {
        self::assertSame(500, self::plan([300, 800])->largestPartBytes(1000));
        self::assertSame(700, self::plan([700, 800])->largestPartBytes(1000));
        self::assertSame(600, self::plan([300, 400])->largestPartBytes(1000));
    }

    /** Where the places do not tell, the largest part may be the whole file. */
    public function testTheLargestPartIsTheWholeFileWhereThePlacesDoNotTell(): void
    {
        self::assertSame(1000, self::plan(null)->largestPartBytes(1000));
        self::assertSame(1000, self::plan([800, 300])->largestPartBytes(1000));
        self::assertSame(1000, self::plan([300, 1300])->largestPartBytes(1000));
    }
}
