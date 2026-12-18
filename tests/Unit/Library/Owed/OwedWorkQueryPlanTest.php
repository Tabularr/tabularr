<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Owed;

use App\Library\Owed\OwedWorkLedger;
use App\Tasks\Jobs\ScanFoldersOwedRepository;
use App\Tasks\Jobs\TaskJobRepository;
use Tests\Support\LibraryMutationDatabaseTest;

/**
 * Pins the query plans of {@see OwedWorkLedger} and {@see ScanFoldersOwedRepository}: a job's owed
 * folders are found through the key on the job and the folder, so the Tasks page reads each waiting
 * scan's folders without reading every owed folder, and the owed work of one reason for a list of
 * subjects is found through `idx_scan_owed_work_items_subject`, never by reading the whole ledger.
 */
final class OwedWorkQueryPlanTest extends LibraryMutationDatabaseTest
{
    public function testAJobsFoldersAreReadThroughTheKeyOnTheJob(): void
    {
        $plan = $this->plan('SELECT ' . TaskJobRepository::JOB_COLUMNS . ' FROM jobs WHERE id = 1');

        self::assertStringContainsString('USING COVERING INDEX sqlite_autoindex_scan_owed_folders_1 (job_id=?)', $plan, $plan);
        self::assertStringNotContainsString('SCAN o', $plan, $plan);
        self::assertStringNotContainsString('SCAN scan_owed_folders', $plan, $plan);
    }

    public function testTheOwedWorkOfSomeSubjectsIsFoundThroughTheSubjectIndex(): void
    {
        $plan = $this->plan("DELETE FROM scan_owed_work_items WHERE reason = 'subtitle-track-listing' AND subject_id IN (1, 2, 3) RETURNING subject_id");

        self::assertStringContainsString('idx_scan_owed_work_items_subject (reason=? AND subject_id=?)', $plan, $plan);
        self::assertStringNotContainsString('SCAN scan_owed_work_items', $plan, $plan);
    }

    public function testTheNextSequenceIsReadThroughItsKey(): void
    {
        $plan = $this->plan("SELECT value FROM scan_owed_sequences WHERE name = 'scan_owed_work_items'");

        self::assertStringNotContainsString('SCAN scan_owed_sequences', $plan, $plan);
    }

    private function plan(string $sql): string
    {
        $result = $this->db->query('EXPLAIN QUERY PLAN ' . $sql);
        self::assertNotFalse($result, $this->db->lastErrorMsg());
        $lines = [];
        while (is_array($row = $result->fetchArray(SQLITE3_ASSOC))) {
            $lines[] = \App\Core\Utils\RowCast::string($row['detail'] ?? null);
        }

        return implode("\n", $lines);
    }
}
