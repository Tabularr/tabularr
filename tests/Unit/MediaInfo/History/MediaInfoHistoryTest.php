<?php

declare(strict_types=1);

namespace Tests\Unit\MediaInfo\History;

use App\Config\Config;
use App\Core\Models\Result;
use App\MediaInfo\History\MediaInfoHistory;
use App\MediaInfo\History\MediaInfoSnapshotRepository;
use PHPUnit\Framework\TestCase;

/** A replaced version is snapshotted only while MediaInfo History keeps any days. */
final class MediaInfoHistoryTest extends TestCase
{
    public function testAReplacedVersionIsCapturedWhileHistoryIsOn(): void
    {
        $repository = $this->createMock(MediaInfoSnapshotRepository::class);
        $repository->expects(self::once())->method('capture')
            ->with(41, self::matchesRegularExpression('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/'))
            ->willReturn(Result::successWithBool(true));

        $kept = $this->history($repository, 90)->keepReplaced(41);

        self::assertTrue($kept->isSuccess());
        self::assertTrue($kept->getValue());
    }

    public function testZeroDaysKeepsNone(): void
    {
        $repository = $this->createMock(MediaInfoSnapshotRepository::class);
        $repository->expects(self::never())->method('capture');

        $kept = $this->history($repository, 0)->keepReplaced(41);

        self::assertTrue($kept->isSuccess());
        self::assertFalse($kept->getValue());
    }

    public function testAVersionWithoutAnIdKeepsNothing(): void
    {
        $repository = $this->createMock(MediaInfoSnapshotRepository::class);
        $repository->expects(self::never())->method('capture');

        self::assertFalse($this->history($repository, 90)->keepReplaced(0)->getValue());
    }

    public function testANegativeSettingReadsAsKeepingNone(): void
    {
        self::assertSame(0, $this->history(self::createStub(MediaInfoSnapshotRepository::class), -5)->retentionDays());
    }

    public function testARestoredVersionForgetsItsOwnSnapshot(): void
    {
        $repository = $this->createMock(MediaInfoSnapshotRepository::class);
        $repository->expects(self::once())->method('deleteByMediaFileIds')->with([12])->willReturn(Result::successWithInt(1));

        self::assertSame(1, $this->history($repository, 90)->forgetLive(12)->getValue());
    }

    private function history(MediaInfoSnapshotRepository $repository, int $days): MediaInfoHistory
    {
        $config = self::createStub(Config::class);
        $config->method('settingInt')->willReturnMap([['history.mediainfo_retention_days', $days]]);

        return new MediaInfoHistory($repository, $config);
    }
}
