<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\RuntimeSteps;

use App\Core\Database\Migration\RuntimeSteps\R83ScanOwedTitleReads;
use App\Core\Database\Schema\RuntimeDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\RowCast;
use PHPUnit\Framework\TestCase;

/**
 * The step creates the table of the title reads owed to the next Library Scan, it starts empty,
 * and a second run changes nothing.
 */
final class R83ScanOwedTitleReadsTest extends TestCase
{
    public function testTheStepCreatesTheOwedTitleReadTableOnce(): void
    {
        $main = new SqliteConnection(':memory:');
        self::assertTrue($main->exec("ATTACH DATABASE ':memory:' AS runtime"));
        $step = new R83ScanOwedTitleReads();
        self::assertSame(83, $step->targetVersion());

        self::assertTrue($step->apply($main, new RuntimeDdlOperations(), self::createStub(LoggerInterface::class))->isSuccess());
        self::assertTrue($main->exec("INSERT INTO runtime.scan_owed_title_reads VALUES ('/m/Artist/Album', 'audio', '2026-12-01 00:00:00')"));
        self::assertTrue($step->apply($main, new RuntimeDdlOperations(), self::createStub(LoggerInterface::class))->isSuccess());

        self::assertSame(1, $main->querySingle('SELECT COUNT(*) FROM runtime.scan_owed_title_reads'), 'a second run keeps the rows');
        $columns = [];
        $info = $main->query('PRAGMA runtime.table_info(scan_owed_title_reads)');
        self::assertNotFalse($info);
        while ($row = $info->fetchArray(SQLITE3_ASSOC)) {
            $columns[] = RowCast::string($row['name']);
        }
        $info->finalize();
        self::assertSame(['title_path', 'file_category', 'owed_at'], $columns);
        self::assertFalse(@$main->exec("INSERT INTO runtime.scan_owed_title_reads VALUES ('/m/Artist/Album', NULL, '2026-12-01 00:00:01')"), 'one row per title folder');
        $main->close();
    }
}
