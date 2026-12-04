<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Process;

use App\Core\Process\ProcessLeaseStatus;
use App\Core\Utils\DbClock;
use PHPUnit\Framework\TestCase;

/**
 * Covers {@see ProcessLeaseStatus}. The read model for one `process_leases` row,
 * shared by every {@see \App\Core\Process\LeaseRole} since v49.
 *
 * Pinned: fromRow() column mapping, heartbeatAgeSeconds() (null/unparseable → null, future
 * heartbeat clamps to 0, a past heartbeat measures elapsed seconds) and isStale() (a
 * never-heartbeated lease is always stale; otherwise stale at or past the threshold).
 */
final class ProcessLeaseStatusTest extends TestCase
{
    private static function lease(?string $heartbeatAt): ProcessLeaseStatus
    {
        return new ProcessLeaseStatus('tok', 123, 'host-a', $heartbeatAt);
    }

    public function testFromRowMapsColumns(): void
    {
        $status = ProcessLeaseStatus::fromRow([
            'instance_token' => 'tok-1',
            'holder_pid'     => 4321,
            'holder_host'    => 'box-b',
            'heartbeat_at'   => '2026-07-18 00:00:00',
        ]);

        self::assertSame('tok-1', $status->instanceToken);
        self::assertSame(4321, $status->holderPid);
        self::assertSame('box-b', $status->holderHost);
        self::assertSame('2026-07-18 00:00:00', $status->heartbeatAt);
    }

    public function testHeartbeatAgeIsNullWhenNeverHeartbeated(): void
    {
        self::assertNull(self::lease(null)->heartbeatAgeSeconds());
    }

    public function testHeartbeatAgeIsNullWhenUnparseable(): void
    {
        self::assertNull(self::lease('not-a-date')->heartbeatAgeSeconds());
    }

    public function testAFutureHeartbeatClampsToZero(): void
    {
        $future = DbClock::fromTimestamp(time() + 1000);

        self::assertSame(0, self::lease($future)->heartbeatAgeSeconds());
    }

    public function testAPastHeartbeatMeasuresElapsedSeconds(): void
    {
        $age = self::lease(DbClock::fromTimestamp(time() - 100))->heartbeatAgeSeconds();

        self::assertNotNull($age);
        self::assertGreaterThanOrEqual(100, $age);
        self::assertLessThanOrEqual(110, $age);
    }

    /**
     * The load-bearing case for a supervisor: a lease that has never heartbeated is a
     * lease with no live holder, so it must never read as "someone is running".
     */
    public function testANeverHeartbeatedLeaseIsAlwaysStale(): void
    {
        self::assertTrue(self::lease(null)->isStale(0));
        self::assertTrue(self::lease(null)->isStale(100000));
    }

    public function testStalenessIsInclusiveAtTheThreshold(): void
    {
        $status = self::lease(DbClock::fromTimestamp(time() - 100));
        $age = $status->heartbeatAgeSeconds();
        self::assertNotNull($age);

        self::assertTrue($status->isStale($age));
        self::assertFalse($status->isStale($age + 1));
    }
}
