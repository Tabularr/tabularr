<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Setup;

use App\Web\Setup\FirstScanEstimate;
use PHPUnit\Framework\TestCase;

/** The First Scan step's figures read as the tiles show them, counted, partly counted, or not counted. */
final class FirstScanEstimateTest extends TestCase
{
    public function testACountedSetupShowsTheFilesAndTheirSource(): void
    {
        $estimate = new FirstScanEstimate(4, 5, 5, 9312, ['Plex', 'Jellyfin']);

        self::assertSame('5 folders', $estimate->foldersCaption());
        self::assertSame('about 9,300', $estimate->filesValue());
        self::assertSame('Counted by Plex and Jellyfin', $estimate->filesCaption());
    }

    public function testAPartlyCountedSetupNamesTheFoldersNoServerCounted(): void
    {
        $estimate = new FirstScanEstimate(2, 3, 1, 640, ['Plex']);

        self::assertSame('640', $estimate->filesValue());
        self::assertSame('2 folders not counted', $estimate->filesCaption());
    }

    public function testASetupNoMediaServerCountedSaysSo(): void
    {
        $estimate = new FirstScanEstimate(1, 1, 0, 0, [], ['Plex']);

        self::assertSame('1 folder', $estimate->foldersCaption());
        self::assertSame('Not counted', $estimate->filesValue());
        self::assertSame('No media server counted them', $estimate->filesCaption());
    }

    public function testFilesCountedInTheFoldersSaySo(): void
    {
        $estimate = new FirstScanEstimate(3, 3, 3, 2268, [], countedOnDisk: true);

        self::assertSame('about 2,300', $estimate->filesValue());
        self::assertSame('Counted in the folders', $estimate->filesCaption());
    }

    public function testACountThatStoppedAtItsTimeLimitSaysMoreThan(): void
    {
        $estimate = new FirstScanEstimate(1, 2, 1, 812, [], countedOnDisk: true, countComplete: false);

        self::assertSame('more than 812', $estimate->filesValue());
        self::assertSame('1 folder not counted', $estimate->filesCaption());
    }

    public function testFoldersThatCouldNotBeCountedSaySo(): void
    {
        self::assertSame('The folders could not be counted', (new FirstScanEstimate(1, 1, 0, 0, [], countedOnDisk: true))->filesCaption());
    }

    public function testALargeCountKeepsTwoFigures(): void
    {
        self::assertSame('about 140,000', (new FirstScanEstimate(10, 20, 20, 137863, ['Plex']))->filesValue());
        self::assertSame('about 1,000', (new FirstScanEstimate(1, 1, 1, 1000, ['Plex']))->filesValue());
    }
}
