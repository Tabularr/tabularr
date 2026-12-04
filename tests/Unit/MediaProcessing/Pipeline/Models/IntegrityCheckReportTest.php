<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Pipeline\Models;

use App\MediaProcessing\Pipeline\Models\IntegrityCheckReport;
use PHPUnit\Framework\TestCase;

/** A report is damaged exactly when it lists an error. */
final class IntegrityCheckReportTest extends TestCase
{
    public function testAReportWithoutErrorsIsClean(): void
    {
        $report = new IntegrityCheckReport(ignoredCount: 3);

        self::assertFalse($report->isDamaged());
        self::assertNull($report->firstError());
    }

    public function testADamagedReportNamesItsFirstError(): void
    {
        $report = IntegrityCheckReport::damaged('The decode ended at 17:33 of 42:58.', 2578.592);

        self::assertTrue($report->isDamaged());
        self::assertSame('The decode ended at 17:33 of 42:58.', $report->firstError());
        self::assertSame(2578.592, $report->durationSeconds);
        self::assertSame(0, $report->ignoredCount);
    }
}
