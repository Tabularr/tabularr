<?php

declare(strict_types=1);

namespace Tests\Integration\Core\Database;

use App\Core\Database\SqliteConnection;
use App\Core\Utils\RowCast;
use PHPUnit\Framework\TestCase;
use Tests\Support\Library\BootsTheAppOnItsOwnRoot;

/**
 * The connection that builds or migrates a database plans its first scan from the statistics
 * `sqlite_stat1` holds, not from the zero counts the build's own `ANALYZE` of empty tables left in
 * its memory. Those zeros made a scan of any partial index look free, and a first scan looked up
 * each file's move source by reading every live row of its size: 400,000 files took the walk
 * from about 14,000 files a minute to about 3,500 on two cores. See docs/PLANNER_STATISTICS.md
 * "Statistics a connection holds".
 */
final class FreshBuildPlansFromTrueStatisticsTest extends TestCase
{
    use BootsTheAppOnItsOwnRoot;

    private const string MOVE_SOURCE_LOOKUP = "SELECT mf.id FROM media_files mf
          INNER JOIN media_items mi ON mi.id = mf.media_item_id
          INNER JOIN media_titles mt ON mt.id = mi.media_title_id
         WHERE mf.deleted_at IS NULL AND mf.edge_hash = x'00' AND mf.file_size = 2048
         ORDER BY mf.id LIMIT 50";

    protected function tearDown(): void
    {
        $this->shutDownTheApp();
        parent::tearDown();
    }

    public function testTheConnectionThatBuiltTheDatabasePlansAFilesMoveSourceOnTheEdgeHashIndex(): void
    {
        $this->bootTheApp('fresh-build-plans');

        self::assertSame(0, $this->appDb()->querySingle('SELECT COUNT(*) FROM sqlite_stat1 WHERE CAST(stat AS INTEGER) = 0'), 'The build keeps no zero count.');
        self::assertStringContainsString('idx_media_files_edge_live', $this->plan($this->appDb()));
    }

    private function plan(SqliteConnection $db): string
    {
        $rows = $db->query('EXPLAIN QUERY PLAN ' . self::MOVE_SOURCE_LOOKUP);
        self::assertNotFalse($rows, $db->lastErrorMsg());
        $plan = [];
        while (($row = $rows->fetchArray(SQLITE3_ASSOC)) !== false) {
            $plan[] = RowCast::string($row['detail'] ?? null);
        }

        return implode(' | ', $plan);
    }
}
