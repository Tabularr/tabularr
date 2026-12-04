<?php

declare(strict_types=1);

namespace App\Library\Scanner;

use App\Config\Cli\RunOptions;
use App\Config\SettingsRegistry;
use App\Core\Database\PlannerStatisticsRefresher;
use App\Core\Utils\ResultHandler;

/**
 * Refreshes the planner statistics of each table a scan has grown far past them, so its later
 * passes plan from real row counts.
 *
 * A first scan starts from statistics that record empty tables, or none at all, and fills
 * `media_files` and the identity chain with hundreds of thousands of rows. The scan calls this
 * after reconcile, after the media-manager and media-server passes, and after the final merge.
 * A scan that grew nothing far enough costs one rowid seek per table. A dry run writes nothing,
 * so it skips this. See docs/PLANNER_STATISTICS.md "Inside a scan".
 */
final readonly class ScanPlannerStatistics
{
    public function __construct(
        private PlannerStatisticsRefresher $plannerStatisticsRefresher,
        private RunOptions $runOptions,
        private ResultHandler $resultHandler,
    ) {}

    /**
     * Refreshes every outgrown table's statistics. A failure is logged and the scan goes on,
     * because the scan's own work is correct with any statistics, only slower.
     */
    public function refreshOutgrown(): void
    {
        if ($this->runOptions->isDryRun()) {
            return;
        }

        $this->plannerStatisticsRefresher->refreshOutgrown(
            SettingsRegistry::SCAN_STATISTICS_MINIMUM_ROWS,
            SettingsRegistry::SCAN_STATISTICS_GROWTH_FACTOR,
        )->log($this->resultHandler, __METHOD__);
    }
}
