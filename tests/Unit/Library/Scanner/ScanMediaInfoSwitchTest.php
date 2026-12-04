<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Scanner;

use App\Config\Config;
use App\Library\Scanner\ScanMediaInfoSwitch;
use App\Library\ValueObjects\ScanGates;
use App\MediaInfo\DetailedMediaInfoMode;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The scan settings shape every scan's gates as it starts: Read MediaInfo in Library Scans leaves
 * the MediaInfo unread, and Detailed MediaInfo on Automatic lets a scan that reads up to 100 files
 * read them in detail. A scan the folder watcher queues gets its gates the same way.
 */
final class ScanMediaInfoSwitchTest extends TestCase
{
    /** @return iterable<string, array{string, int}> */
    public static function detailedModes(): iterable
    {
        yield 'Automatic' => [DetailedMediaInfoMode::Automatic->value, 100];
        yield 'Fast Scan Only' => [DetailedMediaInfoMode::Never->value, 0];
        yield 'During the Scan' => [DetailedMediaInfoMode::DuringTheScan->value, 0];
    }

    #[DataProvider('detailedModes')]
    public function testDetailedMediaInfoSetsHowManyFilesAScanMayReadInDetail(string $stored, int $limit): void
    {
        $gates = $this->switch(true, $stored)->apply(ScanGates::scan());

        self::assertSame($limit, $gates->detailedMediaInfoUpTo);
        self::assertFalse($gates->leavesMediaInfoUnread);
    }

    public function testAScanReadsInDetailUpToTheLimitAndFastPastIt(): void
    {
        $gates = $this->switch(true, DetailedMediaInfoMode::Automatic->value)->apply(ScanGates::scan());

        self::assertTrue($gates->readsMediaInfoInDetail(1));
        self::assertTrue($gates->readsMediaInfoInDetail(100));
        self::assertFalse($gates->readsMediaInfoInDetail(101));
        self::assertFalse(ScanGates::scan()->readsMediaInfoInDetail(1), 'Gates no setting shaped read nothing in detail.');
    }

    public function testTheLimitStaysWhenReadMediaInfoInLibraryScansIsOff(): void
    {
        $gates = $this->switch(false, DetailedMediaInfoMode::Automatic->value)->apply(ScanGates::scanAndUpdate());

        self::assertTrue($gates->leavesMediaInfoUnread);
        self::assertSame(100, $gates->detailedMediaInfoUpTo);
    }

    private function switch(bool $readsMediaInfo, string $detailed): ScanMediaInfoSwitch
    {
        return new ScanMediaInfoSwitch(self::createConfiguredStub(Config::class, [
            'settingBool' => $readsMediaInfo,
            'settingString' => $detailed,
        ]));
    }
}
