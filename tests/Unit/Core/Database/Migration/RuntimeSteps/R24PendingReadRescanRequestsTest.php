<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\RuntimeSteps;

use App\Core\Database\Migration\RuntimeSteps\R24PendingReadRescanRequests;
use App\Core\Database\Schema\RuntimeDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use PHPUnit\Framework\TestCase;

/** Adds the rescan request time to the pending reads and keeps every waiting row. */
final class R24PendingReadRescanRequestsTest extends TestCase
{
    public function testAddsTheColumnOnceAndKeepsTheRows(): void
    {
        $main = new SqliteConnection(':memory:');
        self::assertTrue($main->exec("ATTACH DATABASE ':memory:' AS runtime"));
        self::assertTrue($main->exec('CREATE TABLE runtime.mediaserver_pending_reads (
                connection_id INTEGER NOT NULL, media_file_id INTEGER NOT NULL, title_path TEXT NOT NULL,
                recorded_at TEXT NOT NULL, reads INTEGER NOT NULL DEFAULT 0, next_read_at TEXT NOT NULL,
                PRIMARY KEY (connection_id, media_file_id)) WITHOUT ROWID'));
        self::assertTrue($main->exec("INSERT INTO runtime.mediaserver_pending_reads VALUES (2, 7, '/m/Show', '2026-10-16 00:00:00', 1, '2026-10-16 00:02:00')"));

        $step = new R24PendingReadRescanRequests();
        $logger = self::createStub(LoggerInterface::class);
        self::assertSame(24, $step->targetVersion());
        self::assertTrue($step->apply($main, new RuntimeDdlOperations(), $logger)->isSuccess());
        self::assertTrue($step->apply($main, new RuntimeDdlOperations(), $logger)->isSuccess(), 'A second run is a no-op.');

        self::assertTrue((new RuntimeDdlOperations())->columnExists($main, 'mediaserver_pending_reads', 'rescan_requested_at'));
        self::assertSame(1, (int) $main->querySingle('SELECT COUNT(*) FROM runtime.mediaserver_pending_reads WHERE rescan_requested_at IS NULL AND reads = 1'));
    }
}
