<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Batch\Models;

use App\Tasks\Batch\Models\BatchMode;
use App\Tasks\Batch\Models\ReportUnit;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(ReportUnit::class)]
final class ReportUnitTest extends TestCase
{
    public function testAStoredValueReadsBackAndAnythingElseIsFile(): void
    {
        self::assertSame(ReportUnit::Title, ReportUnit::fromStored('title'));
        self::assertSame(ReportUnit::Season, ReportUnit::fromStored(' Season '));
        self::assertSame(ReportUnit::File, ReportUnit::fromStored('library'));
        self::assertSame(ReportUnit::File, ReportUnit::fromStored(null));
    }

    public function testEachUnitRaisesSmallerBatchesToItsOwn(): void
    {
        self::assertNull(ReportUnit::File->batchMode());
        self::assertSame(BatchMode::SEASON, ReportUnit::Season->batchMode());
        self::assertSame(BatchMode::TITLE, ReportUnit::Title->batchMode());

        self::assertTrue(ReportUnit::Season->keptWholeBy(BatchMode::TITLE));
        self::assertFalse(ReportUnit::Season->keptWholeBy(BatchMode::DIRECTORY));
        self::assertFalse(ReportUnit::Title->keptWholeBy(BatchMode::SEASON));
        self::assertTrue(ReportUnit::Title->keptWholeBy(BatchMode::ALL));
        self::assertTrue(ReportUnit::File->keptWholeBy(BatchMode::DIRECTORY));
    }

    public function testOnlySeasonAndTitleGroupFiles(): void
    {
        self::assertFalse(ReportUnit::File->groupsFiles());
        self::assertTrue(ReportUnit::Season->groupsFiles());
        self::assertSame('3 titles', '3 ' . ReportUnit::Title->nouns());
        self::assertSame('season', ReportUnit::Season->noun());
    }
}
