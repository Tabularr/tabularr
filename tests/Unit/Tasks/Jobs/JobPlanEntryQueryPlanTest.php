<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Jobs;

use App\Core\Utils\RowCast;
use App\Tasks\Jobs\JobPlanEntryRepository;
use Tests\Support\LibraryMutationDatabaseTest;

/**
 * Pins the query plans of {@see JobPlanEntryRepository}: a page of a run's plan, the entries below a folder,
 * and the entries that go into a folder are each read through an index of the run's own rows, on the
 * statistics of a database that holds the plans of runs of 2,000,000 entries in all, so a run reads a page
 * of its plan in the same time whatever the size of its plan or of the others.
 */
final class JobPlanEntryQueryPlanTest extends LibraryMutationDatabaseTest
{
    protected function setUp(): void
    {
        parent::setUp();
        self::assertTrue($this->db->exec("ANALYZE; DELETE FROM sqlite_stat1 WHERE tbl = 'job_plan_entries';
            INSERT INTO sqlite_stat1 (tbl, idx, stat) VALUES
                ('job_plan_entries', 'job_plan_entries', '2000000 20000 1'),
                ('job_plan_entries', 'idx_job_plan_entries_path', '2000000 20000 1 1'),
                ('job_plan_entries', 'idx_job_plan_entries_to_folder', '1000000 20000 25 1');
            ANALYZE sqlite_schema"));
    }

    public function testAPageOfAPlanIsReadThroughTheIndexOfItsPaths(): void
    {
        foreach ([JobPlanEntryRepository::PAGE_BY_PATH_SQL, JobPlanEntryRepository::PAGE_BELOW_SQL] as $sql) {
            $plan = $this->plan($sql);
            self::assertStringContainsString('SEARCH job_plan_entries USING INDEX idx_job_plan_entries_path (job_id=? AND (path_key,seq)>(?,?)', $plan, $plan);
            self::assertStringNotContainsString('TEMP B-TREE', $plan, $plan);
        }
    }

    public function testTheEntriesIntoAFolderAreReadThroughTheIndexOfTheirFolder(): void
    {
        $plan = $this->plan(JobPlanEntryRepository::INTO_SQL);

        self::assertStringContainsString('USING INDEX idx_job_plan_entries_to_folder (job_id=? AND to_folder_key=?)', $plan, $plan);
    }

    private function plan(string $sql): string
    {
        $result = $this->db->query('EXPLAIN QUERY PLAN ' . $sql);
        self::assertNotFalse($result, $this->db->lastErrorMsg());
        $lines = [];
        while (is_array($row = $result->fetchArray(SQLITE3_ASSOC))) {
            $lines[] = RowCast::string($row['detail'] ?? null);
        }

        return implode("\n", $lines);
    }
}
