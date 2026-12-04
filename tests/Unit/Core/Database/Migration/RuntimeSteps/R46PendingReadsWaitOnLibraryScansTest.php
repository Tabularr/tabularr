<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\RuntimeSteps;

use App\Core\Database\Migration\RuntimeSteps\R46PendingReadsWaitOnLibraryScans;
use App\Core\Database\Schema\RuntimeDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use PHPUnit\Framework\TestCase;

/** Existing pending reads keep waiting on the clock, and a row may name a library to wait on. */
final class R46PendingReadsWaitOnLibraryScansTest extends TestCase
{
    public function testAddsTheLibraryWaitOnceAndPreservesTheClockRows(): void
    {
        $main = new SqliteConnection(':memory:');
        self::assertTrue($main->exec("ATTACH DATABASE ':memory:' AS runtime"));
        self::assertTrue($main->exec('CREATE TABLE runtime.mediaserver_pending_reads (
            connection_id INTEGER NOT NULL, media_file_id INTEGER NOT NULL, title_path TEXT NOT NULL,
            recorded_at TEXT NOT NULL, reads INTEGER NOT NULL DEFAULT 0, next_read_at TEXT NOT NULL,
            rescan_requested_at TEXT, app_change INTEGER NOT NULL DEFAULT 0 CHECK (app_change IN (0, 1)),
            PRIMARY KEY (connection_id, media_file_id)) WITHOUT ROWID'));
        self::assertTrue($main->exec("INSERT INTO runtime.mediaserver_pending_reads VALUES
            (2, 7, '/m/Show', '2026-11-15 00:00:00', 2, '2026-11-15 00:02:00', NULL, 1)"));
        $step = new R46PendingReadsWaitOnLibraryScans();
        $logger = self::createStub(LoggerInterface::class);

        self::assertSame(46, $step->targetVersion());
        self::assertTrue($step->apply($main, new RuntimeDdlOperations(), $logger)->isSuccess());
        self::assertTrue($step->apply($main, new RuntimeDdlOperations(), $logger)->isSuccess());
        self::assertSame(1, (int) $main->querySingle("SELECT COUNT(*) FROM runtime.mediaserver_pending_reads
            WHERE reads = 2 AND next_read_at = '2026-11-15 00:02:00' AND app_change = 1
                AND remote_library_id IS NULL AND library_mark IS NULL"));
        self::assertSame(1, (int) $main->querySingle("SELECT COUNT(*) FROM runtime.sqlite_master
            WHERE name = 'idx_mediaserver_pending_reads_library'"));
        $main->close();
    }
}
