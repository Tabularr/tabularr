<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\RuntimeSteps;

use App\Core\Database\Migration\RuntimeSteps\R48MediaServerScanFills;
use App\Core\Database\Schema\RuntimeDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use PHPUnit\Framework\TestCase;

/**
 * Every library that holds a live file is recorded as settled once, existing pending reads gain
 * an empty scan stamp and no first fill, and the answers table starts empty.
 */
final class R48MediaServerScanFillsTest extends TestCase
{
    public function testRecordsTheLibrariesWithLiveFilesOnceAndPreservesThePendingReads(): void
    {
        $main = new SqliteConnection(':memory:');
        self::assertTrue($main->exec("ATTACH DATABASE ':memory:' AS runtime"));
        self::assertTrue($main->exec('CREATE TABLE libraries (id INTEGER PRIMARY KEY, name TEXT NOT NULL)'));
        self::assertTrue($main->exec('CREATE TABLE media_files (id INTEGER PRIMARY KEY, library_id INTEGER, deleted_at TEXT)'));
        self::assertTrue($main->exec("INSERT INTO libraries VALUES (1, 'Movies'), (2, 'Empty'), (3, 'Gone')"));
        self::assertTrue($main->exec("INSERT INTO media_files VALUES (10, 1, NULL), (11, 3, '2026-11-01 00:00:00')"));
        self::assertTrue($main->exec('CREATE TABLE runtime.mediaserver_pending_reads (
            connection_id INTEGER NOT NULL, media_file_id INTEGER NOT NULL, title_path TEXT NOT NULL,
            recorded_at TEXT NOT NULL, reads INTEGER NOT NULL DEFAULT 0, next_read_at TEXT NOT NULL,
            rescan_requested_at TEXT, app_change INTEGER NOT NULL DEFAULT 0, remote_library_id TEXT, library_mark TEXT,
            PRIMARY KEY (connection_id, media_file_id)) WITHOUT ROWID'));
        self::assertTrue($main->exec("INSERT INTO runtime.mediaserver_pending_reads VALUES
            (2, 10, '/m/Movie', '2026-11-15 00:00:00', 1, '2026-11-15 00:02:00', NULL, 0, 'lib', 'mark-1')"));
        $step = new R48MediaServerScanFills();
        $logger = self::createStub(LoggerInterface::class);

        self::assertSame(48, $step->targetVersion());
        self::assertTrue($step->apply($main, new RuntimeDdlOperations(), $logger)->isSuccess());
        self::assertTrue($main->exec('DELETE FROM runtime.mediaserver_library_fills'));
        self::assertTrue($step->apply($main, new RuntimeDdlOperations(), $logger)->isSuccess());

        self::assertSame(0, (int) $main->querySingle('SELECT COUNT(*) FROM runtime.mediaserver_library_fills'), 'a second run seeds nothing');
        self::assertSame(1, (int) $main->querySingle("SELECT COUNT(*) FROM runtime.mediaserver_pending_reads
            WHERE reads = 1 AND library_mark = 'mark-1' AND scan_mark IS NULL AND first_fill = 0"));
        self::assertSame(0, (int) $main->querySingle('SELECT COUNT(*) FROM runtime.mediaserver_title_absences'));
        $main->close();
    }

    public function testTheFirstRunRecordsOnlyTheLibrariesHoldingALiveFile(): void
    {
        $main = new SqliteConnection(':memory:');
        self::assertTrue($main->exec("ATTACH DATABASE ':memory:' AS runtime"));
        self::assertTrue($main->exec('CREATE TABLE libraries (id INTEGER PRIMARY KEY, name TEXT NOT NULL)'));
        self::assertTrue($main->exec('CREATE TABLE media_files (id INTEGER PRIMARY KEY, library_id INTEGER, deleted_at TEXT)'));
        self::assertTrue($main->exec("INSERT INTO libraries VALUES (1, 'Movies'), (2, 'Empty'), (3, 'Gone')"));
        self::assertTrue($main->exec("INSERT INTO media_files VALUES (10, 1, NULL), (11, 3, '2026-11-01 00:00:00')"));

        self::assertTrue((new R48MediaServerScanFills())->apply($main, new RuntimeDdlOperations(), self::createStub(LoggerInterface::class))->isSuccess());

        self::assertSame(1, (int) $main->querySingle('SELECT library_id FROM runtime.mediaserver_library_fills'));
        self::assertSame(1, (int) $main->querySingle('SELECT COUNT(*) FROM runtime.mediaserver_library_fills WHERE open_since IS NULL'));
        $main->close();
    }
}
