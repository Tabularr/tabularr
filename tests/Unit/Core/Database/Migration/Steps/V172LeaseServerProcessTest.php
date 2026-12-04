<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\Steps;

use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\Steps\V172LeaseServerProcess;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use PHPUnit\Framework\TestCase;

/** V172 adds the server columns to `process_leases`, keeps the held lease, and applying it twice changes nothing. */
final class V172LeaseServerProcessTest extends TestCase
{
    public function testItTargetsOneHundredSeventyTwo(): void
    {
        self::assertSame(172, (new V172LeaseServerProcess())->targetVersion());
    }

    public function testTheColumnsArriveNamingNoServerAndTheHolderStays(): void
    {
        $db = new SqliteConnection(':memory:');
        $logger = self::createStub(LoggerInterface::class);
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($db);
        $db->exec("CREATE TABLE process_leases (role TEXT PRIMARY KEY CHECK (role IN ('background')), instance_token TEXT NOT NULL DEFAULT '', holder_pid INTEGER NOT NULL DEFAULT 0, holder_host TEXT NOT NULL DEFAULT '', heartbeat_at TEXT)");
        $db->exec("INSERT INTO process_leases VALUES ('background', 'tok', 77, 'host', '2026-11-12 10:00:00')");
        $step = new V172LeaseServerProcess();

        self::assertTrue($step->apply($db, new SchemaDdlOperations($main, $logger), $logger)->isSuccess());
        self::assertTrue($step->apply($db, new SchemaDdlOperations($main, $logger), $logger)->isSuccess());

        $row = $db->querySingle("SELECT instance_token, holder_pid, server_pid, server_start_mark FROM process_leases WHERE role = 'background'", true);
        self::assertSame(['instance_token' => 'tok', 'holder_pid' => 77, 'server_pid' => 0, 'server_start_mark' => ''], $row);
        $db->close();
    }
}
