<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\System;

use App\Core\Progress\StageSnapshot;
use App\Library\Models\ScanStats;
use App\Library\Scanner\LibraryScanner;
use App\Library\Scanner\ScanProgressReporter;
use App\Library\ValueObjects\ScanGates;
use App\Library\ValueObjects\ScanPlan;
use App\Tasks\System\LibraryScanSummary;
use App\Tasks\System\ScanStageChecklist;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * The step list a scan writes falls back to its plan only until the scan reports one of its own,
 * so the closing write never puts back a list whose first step still runs.
 */
#[CoversClass(ScanStageChecklist::class)]
final class ScanStageChecklistTest extends TestCase
{
    public function testThePlanStandsInOnlyUntilTheScanReports(): void
    {
        $plan = ScanPlan::fromGates(ScanGates::scanAndUpdate(), ['plex']);
        $live = ScanProgressReporter::pendingSnapshot($plan);
        $snapshots = [StageSnapshot::empty(), $live, StageSnapshot::empty()];
        $scanner = self::createStub(LibraryScanner::class);
        $scanner->method('stageSnapshot')->willReturnCallback(static function () use (&$snapshots): StageSnapshot {
            return array_shift($snapshots) ?? StageSnapshot::empty();
        });
        $last = null;
        $provider = ScanStageChecklist::provider($scanner, $plan, $last);

        self::assertEquals(ScanProgressReporter::pendingSnapshot($plan), $provider(), 'before the scan reports, the plan stands in');
        self::assertSame($live, $provider());
        self::assertNull($provider(), 'once the scan reported, an empty list is no news');
        self::assertSame($live, $last);

        $stats = new ScanStats();
        $stats->incrementTotalScanned();
        $finished = ScanStageChecklist::finished($last, $plan, LibraryScanSummary::metrics($stats));
        self::assertSame($live->stages, $finished->stages);
        self::assertSame(['label' => 'Scanned', 'value' => 1], $finished->metrics[0]);
        self::assertStringStartsWith('Library scan starts with', ScanStageChecklist::startMessage($plan));
    }
}
