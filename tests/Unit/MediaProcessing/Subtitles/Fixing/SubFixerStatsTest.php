<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Fixing;

use App\MediaProcessing\Subtitles\Fixing\SubFixerStats;
use PHPUnit\Framework\TestCase;

final class SubFixerStatsTest extends TestCase
{
    public function testAllPropertiesStartAtZero(): void
    {
        $stats = new SubFixerStats();

        self::assertSame(0, $stats->totalLines);
        self::assertSame(0, $stats->totalModified);
        self::assertSame(0, $stats->totalEmptyRemoved);
        self::assertSame(0, $stats->totalShort);
        self::assertSame(0, $stats->totalLyrics);
        self::assertSame(0, $stats->totalDialogue);
        self::assertSame(0, $stats->totalMaxGapReached);
        self::assertSame(0, $stats->totalSplitMixed);
        self::assertSame(0, $stats->totalSplitRemoved);
        self::assertSame(0, $stats->totalSplitTooLong);
        self::assertSame(0, $stats->totalFast);
        self::assertSame(0, $stats->totalTooFast);
        self::assertSame(0, $stats->totalOverlapping);
        self::assertSame(0, $stats->totalMergedDuplicate);
        self::assertSame(0, $stats->totalMergedTooFast);
        self::assertSame(0, $stats->totalMergedOverlapping);
        self::assertSame(0, $stats->totalRepairedOverlapping);
        self::assertSame(0, $stats->totalTooLong);
        self::assertSame(0, $stats->totalCrowdedSdh);
        self::assertSame(0, $stats->totalDurationTooLong);
        self::assertSame(0, $stats->newTotalLines);
        self::assertSame(0, $stats->newTotalFast);
        self::assertSame(0, $stats->newTotalTooFast);
        self::assertSame(0, $stats->newTotalOverlapping);
        self::assertSame(0, $stats->newTotalTooLong);
    }

    public function testPropertiesCanBeMutated(): void
    {
        $stats = new SubFixerStats();

        $stats->totalLines = 100;
        $stats->totalModified = 20;
        $stats->totalMergedDuplicate = 3;
        $stats->newTotalLines = 95;

        self::assertSame(100, $stats->totalLines);
        self::assertSame(20, $stats->totalModified);
        self::assertSame(3, $stats->totalMergedDuplicate);
        self::assertSame(95, $stats->newTotalLines);
    }

    public function testIncrementPattern(): void
    {
        $stats = new SubFixerStats();

        // Simulate typical increment patterns used by plugins
        $stats->totalLines += 42;
        $stats->totalMergedTooFast++;
        $stats->totalMergedTooFast++;

        self::assertSame(42, $stats->totalLines);
        self::assertSame(2, $stats->totalMergedTooFast);
    }
}
