<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Process;

use App\Core\Database\MainDatabase;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Process\LeaseRole;
use App\Core\Process\ProcessLeaseRepository;
use App\Core\Utils\DbClock;
use PHPUnit\Framework\TestCase;

final class ProcessLeaseRepositoryBoundaryTest extends TestCase
{
    public function testATakeoverReplacesTheHeartbeatAsWellAsTheHolder(): void
    {
        $db = new SqliteConnection(':memory:');
        try {
            $db->exec(CurrentSchema::processLeasesDdl());
            $db->exec(CurrentSchema::processLeasesSeedSql());
            $db->exec("UPDATE process_leases SET instance_token = 'old', holder_pid = 1, holder_host = 'old-host', heartbeat_at = '2000-01-01 00:00:00'");
            $mainDatabase = self::createStub(MainDatabase::class);
            $mainDatabase->method('getDb')->willReturn($db);
            $repository = new ProcessLeaseRepository($mainDatabase, new SqliteRunnerFactory(), self::createStub(LoggerInterface::class));
            $observed = $repository->read(LeaseRole::Background)->getValue();
            $started = DbClock::now();

            self::assertTrue($repository->takeOver(LeaseRole::Background, $observed, 'new', 2, 'new-host', null)->getValue());
            $holder = $repository->read(LeaseRole::Background)->getValue();
            self::assertSame('new', $holder->instanceToken);
            self::assertSame(2, $holder->holderPid);
            self::assertSame('new-host', $holder->holderHost);
            self::assertNotNull($holder->heartbeatAt);
            self::assertGreaterThanOrEqual($started, $holder->heartbeatAt);
            self::assertLessThanOrEqual(DbClock::now(), $holder->heartbeatAt);
        } finally {
            $db->close();
        }
    }
}
