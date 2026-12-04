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
use App\Core\Process\ProcessLeaseStatus;
use App\Core\Process\ServerProcess;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;

/**
 * The leader lease: exactly one holder per role, arbitrated by a single atomic
 * UPDATE. Two racing processes must never both believe they won it. A second live
 * background runner would double-enqueue every scheduled task.
 *
 *  There is exactly ONE role since v67, when the scheduler and watcher merged into a
 * single process. The two cross-role isolation tests that used to live here. Proving
 * a claim or a release on one role left the other's row alone were retired with the
 * second role, because the CHECK constraint now permits no other value to construct
 * them from. If a second role is ever added, restore them: they fenced the
 * `WHERE role = :role` predicate, whose absence would let one holder silently evict
 * another on every heartbeat.
 */
final class ProcessLeaseRepositoryTest extends TestCase
{
    use AssertsResults;
    private SqliteConnection $db;

    protected function setUp(): void
    {
        $this->db = new SqliteConnection(':memory:');
        // The real DDL, not a hand-copy. The CHECK constraint on `role` is part of
        // what is under test.
        $this->db->exec(CurrentSchema::processLeasesDdl());
        $this->db->exec(CurrentSchema::processLeasesSeedSql());
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    /**
     * Still a provider with one case: every arbitration rule below is a property of
     * the role, not of a particular one, and a second role should re-run all of them.
     *
     * @return iterable<string, array{LeaseRole}>
     */
    public static function roles(): iterable
    {
        yield 'background' => [LeaseRole::Background];
    }

    #[DataProvider('roles')]
    public function testFirstClaimSucceedsAndReadReflectsHolder(LeaseRole $role): void
    {
        $repo = $this->createRepository();
        $claim = $repo->claim($role, 'token-a', 111, 'host-a', 90, null);
        self::assertTrue($claim->isSuccess());
        self::assertTrue($claim->getValue());

        $lease = $repo->read($role)->getValue();
        self::assertSame('token-a', $lease->instanceToken);
        self::assertSame(111, $lease->holderPid);
        self::assertSame('host-a', $lease->holderHost);
        self::assertNotNull($lease->heartbeatAt);
    }

    #[DataProvider('roles')]
    public function testSecondClaimantCannotTakeAFreshLease(LeaseRole $role): void
    {
        $repo = $this->createRepository();
        self::assertTrue($repo->claim($role, 'token-a', 111, 'host-a', 90, null)->getValue());

        // B tries while A's heartbeat is fresh. Must lose.
        self::assertFalse($repo->claim($role, 'token-b', 222, 'host-b', 90, null)->getValue());
    }

    #[DataProvider('roles')]
    public function testHolderCanRenewItsOwnLease(LeaseRole $role): void
    {
        $repo = $this->createRepository();
        self::assertTrue($repo->claim($role, 'token-a', 111, 'host-a', 90, null)->getValue());
        // Renewal by the same token always succeeds.
        self::assertTrue($repo->claim($role, 'token-a', 111, 'host-a', 90, null)->getValue());
    }

    #[DataProvider('roles')]
    public function testStaleLeaseCanBeTakenOver(LeaseRole $role): void
    {
        $repo = $this->createRepository();
        self::assertTrue($repo->claim($role, 'token-a', 111, 'host-a', 90, null)->getValue());

        // Age A's heartbeat well past the staleness window.
        $old = gmdate('Y-m-d H:i:s', time() - 3600);
        $this->db->exec("UPDATE process_leases SET heartbeat_at = '{$old}' WHERE role = '{$role->value}'");

        self::assertTrue(
            $repo->claim($role, 'token-b', 222, 'host-b', 90, null)->getValue(),
            'B should take over a stale lease',
        );
        self::assertSame('token-b', $repo->read($role)->getValue()->instanceToken);
    }

    /**
     * A holder that died while the clock ran ahead left a heartbeat in the future. A clock
     * set right must not keep that lease fresh until it catches up.
     */
    #[DataProvider('roles')]
    public function testALeaseWhoseHeartbeatIsFartherAheadThanTheWindowCanBeTakenOver(LeaseRole $role): void
    {
        $repo = $this->createRepository();
        self::assertTrue($repo->claim($role, 'token-a', 111, 'host-a', 90, null)->getValue());
        $ahead = gmdate('Y-m-d H:i:s', time() + 365 * 86_400);
        $this->db->exec("UPDATE process_leases SET heartbeat_at = '{$ahead}' WHERE role = '{$role->value}'");

        self::assertTrue($repo->read($role)->getValue()->isStale(90));
        self::assertTrue($repo->claim($role, 'token-b', 222, 'host-b', 90, null)->getValue());
    }

    /** A heartbeat a few seconds ahead is a clock that differs a little, and the lease holds. */
    #[DataProvider('roles')]
    public function testALeaseWhoseHeartbeatIsALittleAheadHolds(LeaseRole $role): void
    {
        $repo = $this->createRepository();
        self::assertTrue($repo->claim($role, 'token-a', 111, 'host-a', 90, null)->getValue());
        $ahead = gmdate('Y-m-d H:i:s', time() + 30);
        $this->db->exec("UPDATE process_leases SET heartbeat_at = '{$ahead}' WHERE role = '{$role->value}'");

        self::assertFalse($repo->read($role)->getValue()->isStale(90));
        self::assertFalse($repo->claim($role, 'token-b', 222, 'host-b', 90, null)->getValue());
    }

    #[DataProvider('roles')]
    public function testReleaseOnlyClearsWhenHeldBySameToken(LeaseRole $role): void
    {
        $repo = $this->createRepository();
        self::assertTrue($repo->claim($role, 'token-a', 111, 'host-a', 90, null)->getValue());

        // A different token cannot release A's lease.
        self::assertTrue($repo->release($role, 'token-b')->isSuccess());
        self::assertSame('token-a', $repo->read($role)->getValue()->instanceToken);

        // The real holder can.
        self::assertTrue($repo->release($role, 'token-a')->isSuccess());
        self::assertSame('', $repo->read($role)->getValue()->instanceToken);
    }

    /**
     * A takeover replaces a fresh lease when the row still holds what was read, which is
     * how the supervisor relaunches a runner that died with the service.
     */
    #[DataProvider('roles')]
    public function testTakeOverReplacesAFreshLeaseThatStillHoldsWhatWasRead(LeaseRole $role): void
    {
        $repo = $this->createRepository();
        self::assertTrue($repo->claim($role, 'token-a', 111, 'host-a', 90, null)->getValue());
        $observed = $repo->read($role)->getValue();

        self::assertTrue($repo->takeOver($role, $observed, 'token-b', 222, 'host-a', null)->getValue());

        $lease = $repo->read($role)->getValue();
        self::assertSame('token-b', $lease->instanceToken);
        self::assertSame(222, $lease->holderPid);
        self::assertSame('host-a', $lease->holderHost);
    }

    /** Two workers that read the same dead holder race the swap, and the second loses. */
    #[DataProvider('roles')]
    public function testOnlyOneTakeOverWinsFromTheSameObservedHolder(LeaseRole $role): void
    {
        $repo = $this->createRepository();
        self::assertTrue($repo->claim($role, 'token-a', 111, 'host-a', 90, null)->getValue());
        $observed = $repo->read($role)->getValue();

        self::assertTrue($repo->takeOver($role, $observed, 'token-b', 222, 'host-a', null)->getValue());
        self::assertFalse($repo->takeOver($role, $observed, 'token-c', 333, 'host-a', null)->getValue());
        self::assertSame('token-b', $repo->read($role)->getValue()->instanceToken);
    }

    /**
     * Each column of the observed row is part of the comparison. A holder that renewed
     * after the read moved its heartbeat, and keeps its lease.
     *
     * @param array{token?: string, pid?: int, host?: string, heartbeat?: string} $drift
     */
    #[DataProvider('observedRowDrift')]
    public function testTakeOverLosesWhenTheRowChangedSinceTheRead(array $drift): void
    {
        $role = LeaseRole::Background;
        $repo = $this->createRepository();
        self::assertTrue($repo->claim($role, 'token-a', 111, 'host-a', 90, null)->getValue());
        $read = $repo->read($role)->getValue();

        $observed = new ProcessLeaseStatus(
            $drift['token'] ?? $read->instanceToken,
            $drift['pid'] ?? $read->holderPid,
            $drift['host'] ?? $read->holderHost,
            $drift['heartbeat'] ?? $read->heartbeatAt,
        );

        self::assertFalse($repo->takeOver($role, $observed, 'token-b', 222, 'host-a', null)->getValue());
        self::assertSame('token-a', $repo->read($role)->getValue()->instanceToken);
    }

    /** @return iterable<string, array{array{token?: string, pid?: int, host?: string, heartbeat?: string}}> */
    public static function observedRowDrift(): iterable
    {
        yield 'token' => [['token' => 'token-z']];
        yield 'pid' => [['pid' => 999]];
        yield 'host' => [['host' => 'host-z']];
        yield 'heartbeat' => [['heartbeat' => '2000-01-01 00:00:00']];
    }

    /** A claim records the server its holder belongs to, and the read hands it back. */
    public function testAClaimRecordsTheHoldersServer(): void
    {
        $repo = $this->createRepository();
        self::assertTrue($repo->claim(LeaseRole::Background, 'token-a', 111, 'host-a', 90, new ServerProcess(4242, 'boot:17'))->getValue());

        self::assertEquals(new ServerProcess(4242, 'boot:17'), $repo->read(LeaseRole::Background)->getValue()->server);
    }

    /** A claim of no server records none, so a lease from a hand-started runner reads as before. */
    public function testAClaimOfNoServerRecordsNone(): void
    {
        $repo = $this->createRepository();
        self::assertTrue($repo->claim(LeaseRole::Background, 'token-a', 111, 'host-a', 90, new ServerProcess(4242, 'boot:17'))->getValue());
        self::assertTrue($repo->claim(LeaseRole::Background, 'token-a', 111, 'host-a', 90, null)->getValue());

        self::assertNull($repo->read(LeaseRole::Background)->getValue()->server);
    }

    /** A takeover replaces the orphaned holder's server with the taker's. */
    public function testATakeOverRecordsTheTakersServer(): void
    {
        $repo = $this->createRepository();
        self::assertTrue($repo->claim(LeaseRole::Background, 'token-a', 111, 'host-a', 90, new ServerProcess(4242, 'boot:17'))->getValue());
        $observed = $repo->read(LeaseRole::Background)->getValue();

        self::assertTrue($repo->takeOver(LeaseRole::Background, $observed, 'token-b', 222, 'host-a', new ServerProcess(5151, 'boot:18'))->getValue());

        self::assertEquals(new ServerProcess(5151, 'boot:18'), $repo->read(LeaseRole::Background)->getValue()->server);
    }

    /** A release forgets the server with the holder. */
    public function testAReleaseClearsTheServer(): void
    {
        $repo = $this->createRepository();
        self::assertTrue($repo->claim(LeaseRole::Background, 'token-a', 111, 'host-a', 90, new ServerProcess(4242, 'boot:17'))->getValue());
        self::assertTrue($repo->release(LeaseRole::Background, 'token-a')->isSuccess());

        $row = $this->db->querySingle("SELECT server_pid, server_start_mark FROM process_leases WHERE role = 'background'", true);
        self::assertSame(['server_pid' => 0, 'server_start_mark' => ''], $row);
    }

    /** An unseeded role reads as an empty lease rather than failing. */
    public function testReadOfAnUnseededRoleIsAnEmptyLease(): void
    {
        $this->db->exec("DELETE FROM process_leases WHERE role = 'background'");

        $lease = $this->createRepository()->read(LeaseRole::Background)->getValue();
        self::assertSame('', $lease->instanceToken);
        self::assertSame(0, $lease->holderPid);
        self::assertNull($lease->heartbeatAt);
    }

    /** @return iterable<string, array{string}> */
    public static function writeOperations(): iterable
    {
        yield 'claim' => ['claim'];
        yield 'takeover' => ['takeOver'];
        yield 'release' => ['release'];
    }

    /** A refused write preserves every column of the live holder. */
    #[DataProvider('writeOperations')]
    public function testRefusedLeaseWritesKeepTheLiveHolder(string $operation): void
    {
        $repo = $this->createRepository();
        $pid = getmypid();
        if ($pid === false) {
            self::fail('The test process has no process id.');
        }
        self::assertSucceeded($repo->claim(LeaseRole::Background, 'live-token', $pid, 'test-host', 90, null));
        $before = $repo->read(LeaseRole::Background)->getValue();
        $this->db->exec('PRAGMA query_only = ON');
        try {
            $result = match ($operation) {
                'claim' => $repo->claim(LeaseRole::Background, 'live-token', $pid, 'test-host', 90, null),
                'takeOver' => $repo->takeOver(LeaseRole::Background, $before, 'new-token', $pid, 'test-host', null),
                'release' => $repo->release(LeaseRole::Background, 'live-token'),
                default => self::fail('Unknown lease write operation.'),
            };
            self::assertTrue($result->isDatabaseFailure());
            self::assertEquals($before, $repo->read(LeaseRole::Background)->getValue());
        } finally {
            $this->db->exec('PRAGMA query_only = OFF');
        }
    }

    /** A missing table refuses lease writes before execution. */
    #[DataProvider('writeOperations')]
    public function testMissingLeaseTableReportsPreparationFailures(string $operation): void
    {
        $this->db->exec('DROP TABLE process_leases');
        $repo = $this->createRepository();
        $result = match ($operation) {
            'claim' => $repo->claim(LeaseRole::Background, 'token', 1, 'test-host', 90, null),
            'takeOver' => $repo->takeOver(LeaseRole::Background, new ProcessLeaseStatus('', 0, '', null), 'token', 1, 'test-host', null),
            'release' => $repo->release(LeaseRole::Background, 'token'),
            default => self::fail('Unknown lease write operation.'),
        };
        self::assertTrue($result->isDatabaseFailure());
    }

    public function testMissingLeaseTableReportsReadFailure(): void
    {
        $this->db->exec('DROP TABLE process_leases');
        self::assertTrue($this->createRepository()->read(LeaseRole::Background)->isDatabaseFailure());
    }

    public function testFreshLeaseHeldByThisProcessRejectsACompetitorAndStaleLeaseAllowsIt(): void
    {
        $repo = $this->createRepository();
        $pid = getmypid();
        if ($pid === false) {
            self::fail('The test process has no process id.');
        }
        self::assertSucceeded($repo->claim(LeaseRole::Background, 'live-token', $pid, 'test-host', 90, null));
        $fresh = $repo->claim(LeaseRole::Background, 'competitor', $pid, 'test-host', 90, null);
        self::assertSame([true, false, 'live-token'], [
            $fresh->isSuccess(), $fresh->getValue(), $repo->read(LeaseRole::Background)->getValue()->instanceToken,
        ]);
        $this->db->exec("UPDATE process_leases SET heartbeat_at = '2000-01-01 00:00:00'");
        $stale = $repo->claim(LeaseRole::Background, 'competitor', $pid, 'test-host', 90, null);
        self::assertSame([true, true, 'competitor'], [
            $stale->isSuccess(), $stale->getValue(), $repo->read(LeaseRole::Background)->getValue()->instanceToken,
        ]);
    }

    private function createRepository(): ProcessLeaseRepository
    {
        $libraryDb = self::createStub(MainDatabase::class);
        $libraryDb->method('getDb')->willReturn($this->db);

        return new ProcessLeaseRepository(
            $libraryDb,
            new SqliteRunnerFactory(),
            self::createStub(LoggerInterface::class),
        );
    }
}
