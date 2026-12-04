<?php

declare(strict_types=1);

namespace Tests\Unit\MediaServer\Support;

use App\Config\SettingsRegistry;
use App\MediaServer\Support\MediaServerScanTime;
use PHPUnit\Framework\TestCase;

final class MediaServerScanTimeTest extends TestCase
{
    /**
     * A file counts as newer than the server's scan when its mtime is past the scan time less
     * the clock margin, so a file up to an hour older than the scan still waits for the server,
     * and a file exactly at the margin's edge is one the scan passed.
     */
    public function testAFileIsNewerWhenItsMtimeIsPastTheScanTimeLessTheMargin(): void
    {
        $scan = 1_785_920_400;
        $margin = SettingsRegistry::MEDIASERVER_FIRST_FILL_CLOCK_MARGIN_SECONDS;

        self::assertTrue(MediaServerScanTime::isNewerThanTheScan($scan + 1, $scan));
        self::assertTrue(MediaServerScanTime::isNewerThanTheScan($scan - $margin + 1, $scan), 'inside the margin');
        self::assertFalse(MediaServerScanTime::isNewerThanTheScan($scan - $margin, $scan), 'at the margin');
        self::assertFalse(MediaServerScanTime::isNewerThanTheScan($scan - 2 * $margin, $scan));
    }

    /** No scan time answers no, because nothing then says the server has not looked yet. */
    public function testNoScanTimeIsNeverNewer(): void
    {
        self::assertFalse(MediaServerScanTime::isNewerThanTheScan(PHP_INT_MAX, null));
    }
}
