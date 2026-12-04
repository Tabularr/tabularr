<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\RuntimeSteps;

use App\Core\Database\Migration\RuntimeSteps\R26PendingReadOrigins;
use App\Core\Database\Schema\RuntimeDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use PHPUnit\Framework\TestCase;

/** Existing pending reads keep their schedule and start with discovery origin. */
final class R26PendingReadOriginsTest extends TestCase
{
    public function testAddsTheOriginOnceAndPreservesTheWaitingRows(): void
    {
        $main = new SqliteConnection(':memory:');
        self::assertTrue($main->exec("ATTACH DATABASE ':memory:' AS runtime"));
        self::assertTrue($main->exec('CREATE TABLE runtime.mediaserver_pending_reads (
            connection_id INTEGER NOT NULL, media_file_id INTEGER NOT NULL, title_path TEXT NOT NULL,
            recorded_at TEXT NOT NULL, reads INTEGER NOT NULL DEFAULT 0, next_read_at TEXT NOT NULL,
            rescan_requested_at TEXT, PRIMARY KEY (connection_id, media_file_id)) WITHOUT ROWID'));
        self::assertTrue($main->exec("INSERT INTO runtime.mediaserver_pending_reads VALUES
            (2, 7, '/m/Show', '2026-10-16 00:00:00', 2, '2026-10-16 00:02:00', '2026-10-16 00:01:00')"));
        $step = new R26PendingReadOrigins();
        $logger = self::createStub(LoggerInterface::class);

        self::assertSame(26, $step->targetVersion());
        self::assertTrue($step->apply($main, new RuntimeDdlOperations(), $logger)->isSuccess());
        self::assertTrue($step->apply($main, new RuntimeDdlOperations(), $logger)->isSuccess());
        self::assertSame(1, (int) $main->querySingle("SELECT COUNT(*) FROM runtime.mediaserver_pending_reads
            WHERE app_change = 0 AND reads = 2 AND next_read_at = '2026-10-16 00:02:00'
                AND rescan_requested_at = '2026-10-16 00:01:00'"));
        $main->close();
    }
}
