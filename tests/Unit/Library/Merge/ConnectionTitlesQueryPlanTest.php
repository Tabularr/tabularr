<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Merge;

use App\Core\Utils\RowCast;
use App\Library\Merge\MediaTitleOwedMergeRepository;
use Tests\Support\LibraryMutationDatabaseTest;

/**
 * Pins the query plan of the read of a recorded connection's titles, see
 * {@see MediaTitleOwedMergeRepository::oweRecordedConnections()}: each source table is searched by
 * the connection, never read whole, with the statistics of a new database and with none, so the
 * read costs what the connection holds rather than what the library holds.
 */
final class ConnectionTitlesQueryPlanTest extends LibraryMutationDatabaseTest
{
    public function testEachSourceIsSearchedByTheConnection(): void
    {
        foreach (['the statistics of a new database' => false, 'no statistics' => true] as $case => $dropStatistics) {
            if ($dropStatistics) {
                self::assertTrue($this->db->exec('DELETE FROM sqlite_stat1') && $this->db->exec('ANALYZE sqlite_schema'), $this->db->lastErrorMsg());
                self::assertSame(0, $this->db->querySingle('SELECT COUNT(*) FROM sqlite_stat1'));
            }
            $plan = $this->plan(MediaTitleOwedMergeRepository::connectionTitlesSql());
            foreach (['metadataprovider_titles', 'mediamanager_titles', 'mediamanager_volumes', 'mediamanager_entries', 'mediaserver_titles', 'mediaserver_volumes', 'mediaserver_entries'] as $table) {
                self::assertMatchesRegularExpression('/SEARCH s USING (COVERING )?INDEX \S+ \(connection_id=\?/', $this->lineOf($plan, $table), $case . "\n" . $plan);
            }
            foreach (['SCAN s', 'SCAN v', 'SCAN e'] as $scan) {
                self::assertStringNotContainsString($scan, $plan, $case . "\n" . $plan);
            }
        }
    }

    public function testTheCheckForARecordedConnectionReadsOnlyTheRecords(): void
    {
        self::assertStringStartsWith('SEARCH scan_owed_work_items USING', trim($this->plan("SELECT written_seq, subject_id FROM scan_owed_work_items WHERE reason = 'connection-title-merges' ORDER BY written_seq, subject_id")));
    }

    /** The plan of each SELECT in turn, as one line per step with the table it reads named first. */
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

    /** The search step of the select whose source table is `$table`, which the plan names in its index. */
    private function lineOf(string $plan, string $table): string
    {
        foreach (explode("\n", $plan) as $line) {
            if (str_starts_with($line, 'SEARCH s ') && str_contains($line, $table)) {
                return $line;
            }
        }

        return '(no search of ' . $table . ')';
    }
}
