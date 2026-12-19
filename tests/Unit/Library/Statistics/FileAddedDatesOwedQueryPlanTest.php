<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Statistics;

use App\Core\Database\Schema\CurrentSchema;
use App\Library\Statistics\FileAddedDatesOwed;
use Tests\Support\LibraryMutationDatabaseTest;

/**
 * Pins the query plans of {@see FileAddedDatesOwed}: a batch finds its files through the index of
 * `mediaserver_files` on the file, never by reading every row of the table, so each batch holds
 * the write lock for a range of files whatever the size of the library, and the check whether any
 * connection owes file dates reads the small table of owed connections alone.
 */
final class FileAddedDatesOwedQueryPlanTest extends LibraryMutationDatabaseTest
{
    public function testABatchReadsItsFilesThroughTheIndexOnTheFile(): void
    {
        $sql = CurrentSchema::fileServerAddedDatesSql(FileAddedDatesOwed::FILES_IN_RANGE);
        $plan = $this->plan($sql);

        self::assertStringContainsString('USING INDEX idx_mediaserver_files_media_file (media_file_id>? AND media_file_id<?)', $plan, $plan);
        self::assertStringNotContainsString('SCAN mediaserver_files', $plan, $plan);

        $delete = $this->plan('DELETE FROM media_file_server_added_dates WHERE ' . FileAddedDatesOwed::FILES_IN_RANGE
            . ' AND media_file_id NOT IN (SELECT media_file_id FROM (' . $sql . '))');
        self::assertStringNotContainsString('SCAN mediaserver_files', $delete, $delete);
        self::assertStringNotContainsString('SCAN media_file_server_added_dates', $delete, $delete);
    }

    public function testTheCheckForOwedDatesReadsOnlyTheOwedConnections(): void
    {
        self::assertStringStartsWith('SEARCH scan_owed_work_items USING COVERING INDEX', trim($this->plan("SELECT 1 FROM scan_owed_work_items WHERE reason = 'file-added-dates'")));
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
