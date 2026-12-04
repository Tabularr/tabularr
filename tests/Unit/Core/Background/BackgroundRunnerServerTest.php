<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Background;

use App\Core\Background\BackgroundDuty;
use App\Core\Background\BackgroundLauncher;
use App\Core\Background\BackgroundRunner;
use App\Core\Cache\VersionedCache;
use App\Core\Database\ReplaceableDatabase;
use App\Core\Diagnostics\ProcessSupervisionReader;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Process\LeaseRole;
use App\Core\Process\ProcessLeaseRepository;
use App\Core\Process\ServerProcess;
use App\Core\Utils\ResultHandler;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Tests\Support\Logging\SpyLogger;

/**
 * Fences the runner's tie to the web server that launched it: a runner whose server has
 * ended exits before its next duty and releases the lease, and a recycle keeps the server.
 */
#[AllowMockObjectsWithoutExpectations]
final class BackgroundRunnerServerTest extends TestCase
{
    private const int RENEW_SECONDS = 30;

    private ProcessLeaseRepository&Stub $leases;
    private BackgroundLauncher&MockObject $launcher;
    private SpyLogger $logger;

    protected function setUp(): void
    {
        parent::setUp();
        $this->leases = self::createStub(ProcessLeaseRepository::class);
        $this->leases->method('release')->willReturn(Result::success());
        $this->launcher = $this->createMock(BackgroundLauncher::class);
        $this->logger = new SpyLogger();
    }

    protected function tearDown(): void
    {
        putenv(ServerProcess::PID_ENV);
        putenv(ServerProcess::START_MARK_ENV);
        putenv(BackgroundLauncher::LEASE_TOKEN_ENV);
        parent::tearDown();
    }

    /** The whole run: the lease is claimed for the server, and the first pass exits with no duty ticked. */
    public function testARunnerWhoseServerHasEndedExitsBeforeItsFirstDutyAndReleasesTheLease(): void
    {
        putenv(ServerProcess::PID_ENV . '=4242');
        putenv(ServerProcess::START_MARK_ENV . '=boot:17');
        putenv(BackgroundLauncher::LEASE_TOKEN_ENV . '=supervisor-handed');
        $claimedFor = [];
        $this->leases->method('claim')->willReturnCallback(
            function (LeaseRole $role, string $token, int $pid, string $host, int $stale, ?ServerProcess $server) use (&$claimedFor): Result {
                $claimedFor[] = $server;

                return Result::successWithBool(true);
            },
        );
        $released = [];
        $this->leases->method('release')->willReturnCallback(function (LeaseRole $role, string $token) use (&$released): Result {
            $released[] = $token;

            return Result::success();
        });
        $duty = new CountingDuty('scheduling');

        $exit = $this->makeRunner([$duty], isAlive: static fn(int $pid): bool => false)->run();

        self::assertSame(0, $exit);
        self::assertSame(0, $duty->ticks);
        self::assertSame(1, $duty->shutdowns);
        self::assertSame(['supervisor-handed'], $released);
        self::assertEquals([new ServerProcess(4242, 'boot:17')], $claimedFor);
        self::assertNotSame([], $this->logLines('pid 4242, has stopped'));
    }

    /** A server that still runs leaves the pass to its duties. */
    public function testARunnerWhoseServerRunsTicksItsDuties(): void
    {
        $duty = new CountingDuty('scheduling');
        $runner = $this->makeRunner([$duty], isAlive: static fn(int $pid): bool => true, startMarkOf: static fn(int $pid): string => 'boot:17');
        $this->setServer($runner, new ServerProcess(4242, 'boot:17'));

        self::assertNull($this->pass($runner, 1_000_000));
        self::assertSame(1, $duty->ticks);
    }

    /** A pid Windows or Linux gave to a later process reads as the server ending. */
    public function testAPidNowRunningAnotherProcessEndsTheRunner(): void
    {
        $duty = new CountingDuty('scheduling');
        $runner = $this->makeRunner([$duty], isAlive: static fn(int $pid): bool => true, startMarkOf: static fn(int $pid): string => 'boot:99');
        $this->setServer($runner, new ServerProcess(4242, 'boot:17'));

        self::assertSame(0, $this->pass($runner, 1_000_000));
        self::assertSame(0, $duty->ticks);
    }

    /** A runner no server started never probes and never ends on its own. */
    public function testARunnerOfNoServerNeverProbes(): void
    {
        $duty = new CountingDuty('scheduling');
        $runner = $this->makeRunner([$duty], isAlive: static fn(int $pid): never => self::fail('probed a runner of no server'));

        self::assertNull($this->pass($runner, 1_000_000));
        self::assertSame(1, $duty->ticks);
    }

    /** Where the cheap probe cannot answer, `tasklist` is asked once per renew interval. */
    public function testAnUnknownAnswerAsksBySpawningAtMostOncePerRenewInterval(): void
    {
        $now = 1_000_000;
        $spawned = 0;
        $alive = true;
        $duty = new CountingDuty('scheduling');
        $runner = $this->makeRunner(
            [$duty],
            clock: static function () use (&$now): int {
                return $now;
            },
            isAlive: static fn(int $pid): ?bool => null,
            isAliveBySpawning: static function (int $pid) use (&$spawned, &$alive): bool {
                $spawned++;

                return $alive;
            },
        );
        $this->setServer($runner, new ServerProcess(4242, ''));

        self::assertNull($this->pass($runner, $now));
        $now += self::RENEW_SECONDS - 1;
        $alive = false;
        self::assertNull($this->pass($runner, $now), 'a dead server waits for the next spawning probe');
        self::assertSame(1, $spawned);

        $now += 1;
        self::assertSame(0, $this->pass($runner, $now));
        self::assertSame(2, $spawned);
        self::assertSame(2, $duty->ticks);
    }

    /**
     * Where a start shows only to a program, as on macOS, the runner asks it once per renew
     * interval, and a pid given to a later process ends the runner at the next ask.
     */
    public function testAMarkReadOnlyBySpawningIsAskedOncePerRenewIntervalAndEndsTheRunner(): void
    {
        $now = 1_000_000;
        $reads = 0;
        $markNow = 'darwin:2026-Nov-12 06:08:25';
        $duty = new CountingDuty('scheduling');
        $runner = $this->makeRunner(
            [$duty],
            clock: static function () use (&$now): int {
                return $now;
            },
            isAlive: static fn(int $pid): bool => true,
            isAliveBySpawning: static fn(int $pid): bool => true,
            startMarkOf: static fn(int $pid): ?string => null,
            startMarkBySpawning: static function (int $pid) use (&$reads, &$markNow): string {
                $reads++;

                return $markNow;
            },
        );
        $this->setServer($runner, new ServerProcess(4242, 'darwin:2026-Nov-12 06:08:25'));

        self::assertNull($this->pass($runner, $now));
        $now += self::RENEW_SECONDS - 1;
        $markNow = 'darwin:2026-Nov-12 09:41:03';
        self::assertNull($this->pass($runner, $now), 'a reused pid waits for the next ask');
        self::assertSame(1, $reads);

        $now += 1;
        self::assertSame(0, $this->pass($runner, $now));
        self::assertSame(2, $reads);
        self::assertSame(2, $duty->ticks);
        self::assertNotSame([], $this->logLines('pid 4242, has stopped'));
    }

    /** A recycle starts a successor of the same server, so the successor ends with it too. */
    public function testARecycleHandsTheSameServerToTheSuccessor(): void
    {
        $server = new ServerProcess(4242, 'boot:17');
        $this->launcher->expects(self::once())->method('launch')->with(null, $server)->willReturn(Result::success());
        $this->leases->method('release')->willReturn(Result::success());
        $runner = $this->makeRunner(
            [new CountingDuty('scheduling')],
            isAlive: static fn(int $pid): bool => true,
            startMarkOf: static fn(int $pid): string => 'boot:17',
            memoryBytes: 512 * 1024 * 1024,
        );
        $this->setServer($runner, $server);

        self::assertSame(0, $this->pass($runner, 1_000_000));
    }

    /** A server that handed over its pid alone gets its start mark read by the runner at start. */
    public function testTheRunnerReadsTheMarkOfAServerThatHandedOverItsPidAlone(): void
    {
        putenv(ServerProcess::PID_ENV . '=4242');
        putenv(ServerProcess::START_MARK_ENV . '=');
        $claimedFor = [];
        $this->leases->method('claim')->willReturnCallback(
            function (LeaseRole $role, string $token, int $pid, string $host, int $stale, ?ServerProcess $server) use (&$claimedFor): Result {
                $claimedFor[] = $server;

                return Result::successWithBool(true);
            },
        );
        $this->leases->method('release')->willReturn(Result::success());
        $probes = 0;
        $isAlive = static function (int $pid) use (&$probes): bool {
            $probes++;

            return $probes === 1;
        };

        self::assertSame(0, $this->makeRunner([new CountingDuty('idle')], isAlive: $isAlive, startMarkBySpawning: static fn(int $pid): string => 'boot:7')->run());
        self::assertEquals([new ServerProcess(4242, 'boot:7')], $claimedFor);
    }

    //  Helpers

    /**
     * @param list<CountingDuty> $duties
     * @param ?\Closure(): int $clock
     * @param ?\Closure(int): ?bool $isAlive
     * @param ?\Closure(int): ?bool $isAliveBySpawning
     * @param ?\Closure(int): ?string $startMarkOf
     * @param ?\Closure(int): ?string $startMarkBySpawning
     */
    private function makeRunner(
        array $duties,
        ?\Closure $clock = null,
        ?\Closure $isAlive = null,
        ?\Closure $isAliveBySpawning = null,
        ?\Closure $startMarkOf = null,
        int $memoryBytes = 32 * 1024 * 1024,
        ?\Closure $startMarkBySpawning = null,
    ): BackgroundRunner {
        $monotonicClock = self::createStub(\App\Core\Utils\MonotonicClock::class);
        $monotonicClock->method('now')->willReturnCallback($clock ?? static fn(): int => 1_000_000);

        $runner = new BackgroundRunner(
            $monotonicClock,
            $this->leases,
            $this->launcher,
            new ProcessSupervisionReader('/nonexistent/cgroup'),
            self::createStub(VersionedCache::class),
            self::createStub(ReplaceableDatabase::class),
            self::createStub(\App\Core\Database\PendingSchemaMigration::class),
            new ResultHandler($this->logger),
            $this->logger,
            $duties,
            self::createStub(\App\Core\Events\EventFlusher::class),
            self::createStub(\App\Core\Events\EventRecorder::class),
            static fn(): int => $memoryBytes,
            $isAlive ?? static fn(int $pid): never => self::fail('unexpected probe'),
            $isAliveBySpawning ?? static fn(int $pid): never => self::fail('unexpected spawning probe'),
            $startMarkOf ?? static fn(int $pid): ?string => null,
            $startMarkBySpawning ?? static fn(int $pid): never => self::fail('unexpected spawning mark read'),
        );
        (new \ReflectionProperty(BackgroundRunner::class, 'leaseConfirmedAt'))->setValue($runner, 1_000_000);

        return $runner;
    }

    private function setServer(BackgroundRunner $runner, ServerProcess $server): void
    {
        (new \ReflectionProperty(BackgroundRunner::class, 'server'))->setValue($runner, $server);
    }

    private function pass(BackgroundRunner $runner, int $startedAt): ?int
    {
        $exit = (new \ReflectionMethod(BackgroundRunner::class, 'pass'))->invoke($runner, 'token', 1234, 'host', $startedAt);
        self::assertTrue($exit === null || is_int($exit));

        return $exit;
    }

    /** @return list<string> */
    private function logLines(string $needle): array
    {
        $lines = [];
        foreach ($this->logger->entries as $entry) {
            $message = $entry['message'];
            $text = is_string($message) ? $message : implode(' ', $message);
            if (str_contains($text, $needle)) {
                $lines[] = $text;
            }
        }

        return $lines;
    }
}

/** A duty that counts its ticks and shutdowns. */
final class CountingDuty implements BackgroundDuty
{
    public int $ticks = 0;
    public int $shutdowns = 0;

    public function __construct(private readonly string $name) {}

    public function name(): string
    {
        return $this->name;
    }

    public function tick(): Result
    {
        $this->ticks++;

        return Result::success('ok', LogLevel::Debug)->withCategory('CountingDuty');
    }

    public function secondsUntilNextTick(): int
    {
        return 0;
    }

    public function shutdown(): void
    {
        $this->shutdowns++;
    }
}
