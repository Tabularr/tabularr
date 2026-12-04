<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Background;

use App\Core\Background\BackgroundDuty;
use App\Core\Background\BackgroundLauncher;
use App\Core\Background\BackgroundRunner;
use App\Core\Cache\VersionedCache;
use App\Core\Database\ReplaceableDatabase;
use App\Core\Diagnostics\ProcessSupervisionReader;
use App\Core\Events\EventFlusher;
use App\Core\Events\EventRecorder;
use App\Core\Models\Result;
use App\Core\Process\ProcessLeaseRepository;
use App\Core\Utils\MonotonicClock;
use App\Core\Utils\ResultHandler;
use PHPUnit\Framework\TestCase;
use Tests\Support\Logging\SpyLogger;

/** A changed runtime attachment invalidates leadership before the next duty. */
final class RuntimeReplacementRunnerTest extends TestCase
{
    public function testReplacementBetweenDutiesRequiresANewClaim(): void
    {
        $database = $this->createMock(ReplaceableDatabase::class);
        $database->expects(self::exactly(3))->method('reopenIfReplaced')->willReturn(false, false, true);
        $leases = $this->createMock(ProcessLeaseRepository::class);
        $leases->expects(self::once())->method('claim')->willReturn(Result::successWithBool(false));
        $first = $this->createMock(BackgroundDuty::class);
        $first->expects(self::once())->method('tick')->willReturn(Result::success());
        $second = $this->createMock(BackgroundDuty::class);
        $second->expects(self::never())->method('tick');

        self::assertSame(0, $this->pass($database, $leases, [$first, $second]));
    }

    public function testFailedReattachmentRunsNoDutyOrLeaseClaim(): void
    {
        $database = new class implements ReplaceableDatabase {
            public function reopenIfReplaced(): bool
            {
                return true;
            }

            public function runtimeAttachmentFailed(): bool
            {
                return true;
            }
        };
        $leases = $this->createMock(ProcessLeaseRepository::class);
        $leases->expects(self::never())->method('claim');
        $duty = $this->createMock(BackgroundDuty::class);
        $duty->expects(self::never())->method('tick');

        self::assertNull($this->pass($database, $leases, [$duty]));
    }

    public function testFailedClaimAfterReplacementCannotUseTheOldConfirmation(): void
    {
        $database = self::createStub(ReplaceableDatabase::class);
        $database->method('reopenIfReplaced')->willReturn(true);
        $leases = $this->createMock(ProcessLeaseRepository::class);
        $leases->expects(self::once())->method('claim')->willReturn(Result::databaseFailure('unavailable'));
        $duty = $this->createMock(BackgroundDuty::class);
        $duty->expects(self::never())->method('tick');

        self::assertNull($this->pass($database, $leases, [$duty]));
    }

    /** @param list<BackgroundDuty> $duties */
    private function pass(ReplaceableDatabase $database, ProcessLeaseRepository $leases, array $duties): mixed
    {
        $clock = self::createStub(MonotonicClock::class);
        $clock->method('now')->willReturn(100.0);
        $logger = new SpyLogger();
        $runner = new BackgroundRunner(
            $clock,
            $leases,
            self::createStub(BackgroundLauncher::class),
            new ProcessSupervisionReader('/nonexistent/cgroup'),
            self::createStub(VersionedCache::class),
            $database,
            self::createStub(\App\Core\Database\PendingSchemaMigration::class),
            new ResultHandler($logger),
            $logger,
            $duties,
            self::createStub(EventFlusher::class),
            self::createStub(EventRecorder::class),
            static fn(): int => 0,
        );
        (new \ReflectionProperty($runner, 'leaseConfirmedAt'))->setValue($runner, 100.0);

        return (new \ReflectionMethod($runner, 'pass'))->invoke($runner, 'old-token', 287, 'fixture', 100.0);
    }
}
