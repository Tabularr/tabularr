<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\RuntimeSteps;

use App\Core\Database\Migration\RuntimeSteps\R62UnusedCacheIndex;
use App\Core\Database\Schema\RuntimeDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\RowCast;
use PHPUnit\Framework\TestCase;

/** The mkvmerge cache loses its second index, keeps its rows, and a read by path still seeks. */
final class R62UnusedCacheIndexTest extends TestCase
{
    public function testTheIndexGoesAndTheCacheStillSeeksByPath(): void
    {
        $main = new SqliteConnection(':memory:');
        self::assertTrue($main->exec("ATTACH DATABASE ':memory:' AS runtime"));
        self::assertTrue($main->exec('CREATE TABLE runtime.cache_mkvmerge_entries (id INTEGER PRIMARY KEY AUTOINCREMENT, path TEXT NOT NULL UNIQUE,
            modified INTEGER NOT NULL, filesize INTEGER NOT NULL, payload_json TEXT NOT NULL);
            CREATE INDEX runtime.idx_cache_mkvmerge_entries_lookup ON cache_mkvmerge_entries(path, modified, filesize);
            INSERT INTO runtime.cache_mkvmerge_entries (path, modified, filesize, payload_json) VALUES (\'/tv/a.mkv\', 5, 7, \'{}\')'));
        $step = new R62UnusedCacheIndex();
        self::assertSame(62, $step->targetVersion());

        self::assertTrue($step->apply($main, new RuntimeDdlOperations(), self::createStub(LoggerInterface::class))->isSuccess());
        self::assertTrue($step->apply($main, new RuntimeDdlOperations(), self::createStub(LoggerInterface::class))->isSuccess());

        self::assertSame(0, $main->querySingle("SELECT COUNT(*) FROM runtime.sqlite_master WHERE name = 'idx_cache_mkvmerge_entries_lookup'"));
        self::assertSame(1, $main->querySingle('SELECT COUNT(*) FROM runtime.cache_mkvmerge_entries'));
        $plan = $main->querySingle("EXPLAIN QUERY PLAN SELECT payload_json FROM runtime.cache_mkvmerge_entries WHERE path = '/tv/a.mkv' AND modified = 5 AND filesize = 7", true);
        self::assertIsArray($plan);
        self::assertStringContainsString('sqlite_autoindex_cache_mkvmerge_entries_1 (path=?)', RowCast::string($plan['detail']));
        $main->close();
    }
}
