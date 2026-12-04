<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\RuntimeSteps;

use App\Core\Database\Migration\RuntimeSteps\R82MediaServerFillTries;
use App\Core\Database\Schema\RuntimeDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\RowCast;
use PHPUnit\Framework\TestCase;

/**
 * The step creates the table that counts the scans which read nothing for an open first fill, it
 * starts empty, and a second run changes nothing.
 */
final class R82MediaServerFillTriesTest extends TestCase
{
    public function testTheStepCreatesTheTriesTableOnce(): void
    {
        $main = new SqliteConnection(':memory:');
        self::assertTrue($main->exec("ATTACH DATABASE ':memory:' AS runtime"));
        $step = new R82MediaServerFillTries();
        self::assertSame(82, $step->targetVersion());

        self::assertTrue($step->apply($main, new RuntimeDdlOperations(), self::createStub(LoggerInterface::class))->isSuccess());
        self::assertTrue($main->exec("INSERT INTO runtime.mediaserver_library_fill_tries VALUES (1, 2, 1, '2026-12-01 00:00:00')"));
        self::assertTrue($step->apply($main, new RuntimeDdlOperations(), self::createStub(LoggerInterface::class))->isSuccess());

        self::assertSame(1, $main->querySingle('SELECT COUNT(*) FROM runtime.mediaserver_library_fill_tries'), 'a second run keeps the rows');
        $columns = [];
        $info = $main->query('PRAGMA runtime.table_info(mediaserver_library_fill_tries)');
        self::assertNotFalse($info);
        while ($row = $info->fetchArray(SQLITE3_ASSOC)) {
            $columns[] = RowCast::string($row['name']);
        }
        $info->finalize();
        self::assertSame(['library_id', 'connection_id', 'tries', 'last_tried_at'], $columns);
        self::assertFalse(@$main->exec("INSERT INTO runtime.mediaserver_library_fill_tries VALUES (1, 2, 5, '2026-12-01 00:00:00')"), 'one row per library and connection');
        $main->close();
    }
}
