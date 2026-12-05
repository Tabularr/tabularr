<?php

declare(strict_types=1);

namespace App\MediaServer\Sync;

use App\Config\SettingsRegistry;
use App\Core\Database\PlannerStatisticsRefresher;
use App\Core\Utils\ResultHandler;
use App\MediaServer\Support\MediaServerSyncStats;

/**
 * Refreshes the planner statistics of each table a media server sync outside a library scan has
 * grown far past them, as a scan does after its media server pass.
 *
 * A media server connected after the first library scan is read by its owed reads or by a
 * recent-changes sync, not by a scan, and on a new install the tables those reads fill have no
 * statistics until the night's maintenance. A sync that wrote at least `$manyRows` rows asks
 * {@see PlannerStatisticsRefresher::refreshOutgrown()} which tables outgrew theirs, with the
 * thresholds a scan uses, and a table that did not costs one rowid seek. A sync that wrote fewer
 * rows grew no table past the minimum on its own, so it asks nothing. See
 * docs/PLANNER_STATISTICS.md "After a media server sync".
 */
final readonly class MediaServerSyncStatistics
{
    public function __construct(
        private PlannerStatisticsRefresher $plannerStatisticsRefresher,
        private ResultHandler $resultHandler,
        private int $manyRows = SettingsRegistry::SCAN_STATISTICS_MINIMUM_ROWS,
    ) {}

    /**
     * Refreshes every outgrown table's statistics when the sync's connections wrote many rows
     * together. A failure is logged and the sync's answer stands, because the rows it wrote are
     * right with any statistics, and only the reads of them are slower.
     *
     * @param iterable<MediaServerSyncStats> $stats
     */
    public function afterSync(iterable $stats): void
    {
        $written = 0;
        foreach ($stats as $connection) {
            $written += $connection->getTitles() + $connection->getGroups() + $connection->getMembers() + $connection->getFiles();
        }
        if ($written < $this->manyRows) {
            return;
        }

        $this->plannerStatisticsRefresher->refreshOutgrown(
            SettingsRegistry::SCAN_STATISTICS_MINIMUM_ROWS,
            SettingsRegistry::SCAN_STATISTICS_GROWTH_FACTOR,
        )->log($this->resultHandler, __METHOD__);
    }
}
