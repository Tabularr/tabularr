<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Background;

use App\Config\SettingsRegistry;
use App\Core\Background\BackgroundDuty;
use App\Core\Background\BackgroundLauncher;
use App\Core\Background\BackgroundRunner;
use App\Core\Background\DutyThatRecyclesTheRunner;
use App\Core\Cache\VersionedCache;
use App\Core\Database\ReplaceableDatabase;
use App\Core\Diagnostics\ProcessSupervisionReader;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Process\LeaseRole;
use App\Core\Process\ProcessLeaseRepository;
use App\Core\Utils\ResultHandler;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use RuntimeException;
use Tests\Support\Logging\SpyLogger;

/**
 * Fences {@see BackgroundRunner}: the process host that replaced the separate scheduler
 * and watcher daemons.
 *
 * `run()` ends in a `while (true)`, so the loop is not driven end to end here. What is
 * fenced is everything around it. Lease acquisition, the retry budget, and above all
 * the isolation between duties, which is the property that makes hosting two things in
 * one process safe. Every one of these fails silently in production: the process stays
 * up and looks healthy while doing less than it should.
 */
#[AllowMockObjectsWithoutExpectations]
final class BackgroundRunnerTest extends TestCase
{
    use \Tests\Support\Temp\CreatesTemporaryDirectories;

    private ProcessLeaseRepository&Stub $leases;
    private BackgroundLauncher&MockObject $launcher;
    private SpyLogger $logger;

    protected function setUp(): void
    {
        parent::setUp();

        $this->leases = self::createStub(ProcessLeaseRepository::class);
        $this->launcher = $this->createMock(BackgroundLauncher::class);
        $this->logger = new SpyLogger();
    }

    //  duty isolation: the whole point of the merge

    /**
     *  One duty throwing must not stop the other from being ticked.
     *
     * This is the risk the merge introduced and the reason the host wraps each duty. As
     * separate processes, a watcher that died took only watching with it; in one process
     * an escaping throwable would end scheduling too. Silently, since the runner is
     * detached and nobody is reading its stdout. The failure is translated to a logged
     * Result and the neighbor still runs.
     */
    public function testAThrowingDutyDoesNotPreventTheOtherFromTicking(): void
    {
        $exploding = new FakeDuty('exploding', throw: true);
        $healthy = new FakeDuty('healthy');

        $this->tickOnce([$exploding, $healthy]);

        self::assertSame(1, $healthy->ticks, 'The healthy duty must still be ticked after its neighbor threw.');
        self::assertNotSame([], $this->logLines('threw'), 'The throwable must be reported, not swallowed.');
    }

    /** A duty returning a failure Result is logged and equally non-fatal. */
    public function testAFailingDutyIsLoggedAndTheLoopContinues(): void
    {
        $failing = new FakeDuty('failing', fail: true);
        $healthy = new FakeDuty('healthy');

        $this->tickOnce([$failing, $healthy]);

        self::assertSame(1, $healthy->ticks);
    }

    /** Every duty is ticked once per pass, in the order the host was given them. */
    public function testEveryDutyIsTickedOncePerPass(): void
    {
        $first = new FakeDuty('first');
        $second = new FakeDuty('second');

        $this->tickOnce([$first, $second]);

        self::assertSame(1, $first->ticks);
        self::assertSame(1, $second->ticks);
    }

    //  pacing

    /**
     * The host sleeps for the SOONEST duty, never the latest. A dormant duty naming a
     * 15-minute backoff must not delay a scheduling pass that wants to run in 30s.
     */
    public function testTheLoopSleepsForTheSoonestDutyNotTheLatest(): void
    {
        $runner = $this->makeRunner([new FakeDuty('dormant', nextTick: 900), new FakeDuty('eager', nextTick: 5)]);

        self::assertSame(5, $this->invoke($runner, 'sleepSeconds'));
    }

    /** A duty that already blocked (0) makes the host come straight back. */
    public function testADutyThatPacedItselfYieldsNoSleep(): void
    {
        $runner = $this->makeRunner([new FakeDuty('blocked', nextTick: 0), new FakeDuty('dormant', nextTick: 900)]);

        self::assertSame(0, $this->invoke($runner, 'sleepSeconds'));
    }

    /**
     * The sleep is capped even when every duty is dormant, so the lease is still renewed
     * and a dormant duty's preconditions are still re-checked. Without the cap a watch
     * duty backing off for 15 minutes would take the lease down with it.
     */
    public function testTheSleepIsCappedSoTheLeaseIsStillRenewed(): void
    {
        $runner = $this->makeRunner([new FakeDuty('dormant', nextTick: 86400)]);
        $sleep = $this->invoke($runner, 'sleepSeconds');

        self::assertSame($this->constant('MAX_SLEEP_SECONDS'), $sleep);
        self::assertLessThan(
            $this->constant('LEASE_RENEW_SECONDS') + 1,
            $sleep,
            'Sleeping longer than the renew interval would let the lease lapse mid-run.',
        );
    }

    /** A negative answer from a duty cannot make the host busy-spin or sleep backwards. */
    public function testANegativeNextTickIsClampedToZero(): void
    {
        $runner = $this->makeRunner([new FakeDuty('confused', nextTick: -50)]);

        self::assertSame(0, $this->invoke($runner, 'sleepSeconds'));
    }

    //  lease acquisition

    /**
     * Losing the lease race is normal (the supervisor may double-launch) and must be a
     * silent, successful exit. Never a second concurrent runner.
     *
     * This also fences the retry budget, and deliberately so: the run costs the full
     * ACQUIRE_ATTEMPTS × ACQUIRE_SLEEP_SECONDS wait, so it may as well prove what it is
     * paying for. A successor spawned by a recycling predecessor needs those retries to
     * wait out the predecessor's final release; dropping to a single attempt would make
     * every planned recycle lose its own replacement, and all background work would just
     * stop after 24h of uptime with nothing in the log to explain it.
     */
    public function testASecondRunnerRetriesTheFullBudgetThenExitsZero(): void
    {
        $attempts = 0;
        $this->leases->method('claim')->willReturnCallback(function () use (&$attempts): Result {
            $attempts++;

            return Result::successWithBool(false);
        });
        $duty = new FakeDuty('never-run');
        $this->launcher->expects(self::never())->method('launch');

        self::assertSame(0, $this->makeRunner([$duty])->run());
        self::assertSame($this->constant('ACQUIRE_ATTEMPTS'), $attempts, 'The successor must exhaust its retry budget before conceding.');
        self::assertSame(0, $duty->ticks, 'A runner that never won the lease must not do any work.');
        self::assertNotSame([], $this->logLines('Another background runner holds the lease'));
    }

    /**
     *  Against both `BackgroundRunner:211` LogicalAnd mutants, which escaped because
     * every run() test above hands `claim()` a SUCCESS carrying `false`.
     *
     * `if ($claim->isSuccess() && $claim->getValue())` has two ways to be false, and they
     * are not the same event. "Somebody else holds it" is a success carrying `false`;
     * "the lease table could not be read" is a failure. Against a success-carrying-false
     * the negated mutants happen to agree with the original. `!isSuccess()` is false, so
     * they retry too, which is why the retry test next door cannot see them. Against a
     * FAILURE they diverge: `!$claim->isSuccess() && !$claim->getValue()` is true, so the
     * mutant reads a database error as a WON lease and the runner appoints itself leader.
     *
     * That is the failure mode this pins. Two runners ticking every duty at once is the
     * thing the lease exists to prevent, and a database that is merely unreadable for a
     * moment must not be the way to get there.
     */
    public function testAClaimThatFAILEDIsNotAWonLease(): void
    {
        $attempts = 0;
        $this->leases->method('claim')->willReturnCallback(function () use (&$attempts): Result {
            $attempts++;

            return Result::databaseFailure('lease table is unreadable');
        });
        $duty = new FakeDuty('never-run');
        $this->launcher->expects(self::never())->method('launch');

        self::assertSame(0, $this->makeRunner([$duty])->run(), 'a runner that could not claim exits cleanly');
        self::assertSame(0, $duty->ticks, 'a failed claim must never be mistaken for leadership');
        self::assertSame(
            $this->constant('ACQUIRE_ATTEMPTS'),
            $attempts,
            'a failure is retried on the same budget as a lost race — it may be transient',
        );
    }

    /**
     * The lease is claimed under the merged role, and under the token the launcher handed
     * over. The two things about the claim that must be true of the real run() path.
     *
     * Driven end to end rather than through {@see BackgroundRunner::resolveLeaseToken()},
     * because the wiring is the point: resolving the right token and then claiming under
     * a different one would satisfy the focused tests below and still lock the runner out
     * of its own lease. This test already pays the full acquire budget to prove the retry
     * behavior next door, so the assertion rides along for free.
     */
    public function testTheLeaseIsClaimedUnderTheBackgroundRoleAndTheHandedOverToken(): void
    {
        $handed = 'supervisor-0123456789abcdef';
        putenv(BackgroundLauncher::LEASE_TOKEN_ENV . '=' . $handed);

        try {
            $seen = [];
            $this->leases->method('claim')->willReturnCallback(
                function (LeaseRole $role, string $token) use (&$seen): Result {
                    $seen[] = [$role, $token];

                    return Result::successWithBool(false);
                },
            );

            $this->makeRunner([new FakeDuty('idle')])->run();

            self::assertNotSame([], $seen);
            foreach ($seen as [$role, $token]) {
                self::assertSame(LeaseRole::Background, $role);
                self::assertSame($handed, $token, 'A token other than the one handed over cannot win the held claim.');
            }
        } finally {
            putenv(BackgroundLauncher::LEASE_TOKEN_ENV);
        }
    }

    /**
     * The runner adopts the token its launcher handed over, rather than minting one.
     *
     * That hand-over is what lets the supervisor HOLD its claim across the spawn instead
     * of releasing it into a race. Mint a fresh token here and the supervisor's
     * still-fresh heartbeat locks the runner out of its own lease.
     */
    public function testTheRunnerAdoptsTheTokenItWasHandedOver(): void
    {
        $handed = 'supervisor-0123456789abcdef';
        putenv(BackgroundLauncher::LEASE_TOKEN_ENV . '=' . $handed);

        try {
            self::assertSame($handed, $this->resolveLeaseToken());
        } finally {
            putenv(BackgroundLauncher::LEASE_TOKEN_ENV);
        }
    }

    /** With nothing handed over. A hand-started runner. It still mints its own token. */
    public function testTheRunnerMintsATokenWhenNoneWasHandedOver(): void
    {
        putenv(BackgroundLauncher::LEASE_TOKEN_ENV);

        self::assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $this->resolveLeaseToken());
    }

    /**
     *  The handed-over token is CONSUMED: read once, then removed from this process's
     * environment so nothing spawned later can inherit it.
     *
     * Everything this runner starts. The successor in `recycle()`, every task worker.
     * inherits its environment. Leaving the variable set hands this generation's token to
     * the next one, and for the successor that is actively destructive: it claims on the
     * `instance_token = :token` branch and wins while its predecessor is still alive, and
     * the predecessor's `release()` a moment later matches the same token and wipes the
     * claim out from under it. The next web request reads an unheld lease, calls it
     * stale, and spawns a duplicate runner, which is the exact race the hand-over was
     * introduced to close, arriving from the other end.
     */
    public function testTheHandedOverTokenIsRemovedFromTheEnvironmentSoNoChildInheritsIt(): void
    {
        putenv(BackgroundLauncher::LEASE_TOKEN_ENV . '=supervisor-0123456789abcdef');

        try {
            $this->resolveLeaseToken();

            self::assertFalse(
                getenv(BackgroundLauncher::LEASE_TOKEN_ENV),
                'The token is still in the environment — the successor this runner spawns will adopt it.',
            );
        } finally {
            putenv(BackgroundLauncher::LEASE_TOKEN_ENV);
        }
    }

    //  lease timing constants

    /**
     * The renew interval must sit well under the staleness window, or the lease expires
     * between renewals and the runner hands its own leadership to a successor mid-run.
     * producing a permanent spawn/exit cycle rather than an outage anyone would notice.
     */
    public function testTheLeaseIsRenewedWellBeforeItGoesStale(): void
    {
        $renew = $this->constant('LEASE_RENEW_SECONDS');
        $stale = SettingsRegistry::BACKGROUND_STALE_SECONDS;

        self::assertLessThanOrEqual(
            (int) ($stale / 3),
            $renew,
            sprintf('Renewing every %ds under a %ds staleness window leaves no headroom.', $renew, $stale),
        );
    }

    /**
     * The acquire retry budget must be shorter than the staleness window too: a
     * successor waits out its predecessor's final release, and waiting longer than the
     * lease lives would let a third process claim it in between.
     */
    public function testTheAcquireRetryBudgetStaysInsideTheStalenessWindow(): void
    {
        $budget = ($this->constant('ACQUIRE_ATTEMPTS') - 1) * $this->constant('ACQUIRE_SLEEP_SECONDS');

        self::assertLessThan(SettingsRegistry::BACKGROUND_STALE_SECONDS, $budget);
    }

    //  the lease before each duty

    /**
     * A runner held past the stale window, whose lease another runner took meanwhile, exits
     * before its next duty rather than firing schedules beside the new leader. This holds
     * whatever held it, which is what keeps one runner firing schedules when a share answers
     * again and every runner it held resumes at once.
     */
    public function testARunnerHeldPastTheStaleWindowExitsBeforeItsNextDuty(): void
    {
        $now = 1_000_000;
        $claims = [];
        $this->leases->method('claim')->willReturnCallback(function () use (&$claims, &$now): Result {
            $claims[] = $now;

            return Result::successWithBool(false);
        });
        $holding = new FakeDuty('watch', onTick: function () use (&$now): void {
            $now += SettingsRegistry::BACKGROUND_STALE_SECONDS + 30;
        });
        $scheduling = new FakeDuty('scheduling');
        $runner = $this->makeRunner([$holding, $scheduling], static function () use (&$now): int {
            return $now;
        });
        $this->setLeaseConfirmedAt($runner, $now);

        self::assertSame(0, $this->pass($runner, $now));
        self::assertSame(1, $holding->ticks);
        self::assertSame(0, $scheduling->ticks, 'a runner that lost its lease fires nothing');
        self::assertSame(1, $holding->shutdowns);
        self::assertCount(1, $claims, 'the loss was found by the renewal before the next duty');
        self::assertNotSame([], $this->logLines('Lease lost'));
    }

    /**
     * A pass ends in a recycle once the process holds the memory cap, and reads the memory
     * from the runner's own reader, so the test process's own size decides nothing.
     */
    public function testAPassAtTheMemoryCapRecyclesTheRunner(): void
    {
        $now = 1_000_000;
        $this->launcher->expects(self::once())->method('launch')->willReturn(Result::success());
        $released = 0;
        $this->leases->method('release')->willReturnCallback(function () use (&$released): Result {
            $released++;

            return Result::success();
        });
        $duty = new FakeDuty('scheduling');
        $runner = $this->makeRunner([$duty], static fn(): int => $now, memoryBytes: $this->constant('MAX_MEMORY_BYTES'));
        $this->setLeaseConfirmedAt($runner, $now);

        self::assertSame(0, $this->pass($runner, $now));
        self::assertSame(1, $duty->shutdowns);
        self::assertSame(1, $released, 'the recycled runner hands its lease to the successor');
        self::assertNotSame([], $this->logLines('Memory cap reached'));
    }

    /**
     * A duty that asks for a recycle, as the runner's memory release does when an idle runner
     * holds noticeably more than when it started, ends the pass in the same recycle the caps
     * use: every duty shuts down, the successor is launched, and the lease is handed over. A
     * pass in which no duty asks goes on.
     */
    public function testADutyThatAsksForARecycleEndsThePassInTheRecycle(): void
    {
        $now = 1_000_000;
        $this->launcher->expects(self::once())->method('launch')->willReturn(Result::success());
        $released = 0;
        $this->leases->method('release')->willReturnCallback(function () use (&$released): Result {
            $released++;

            return Result::success();
        });
        $scheduling = new FakeDuty('scheduling');
        $release = new RecyclingFakeDuty();
        $runner = $this->makeRunner([$scheduling, $release], static fn(): int => $now);
        $this->setLeaseConfirmedAt($runner, $now);

        self::assertNull($this->pass($runner, $now), 'a pass in which no duty asks goes on');
        self::assertSame(0, $released);

        $release->reason = 'Idle release: the background runner restarts to give its memory back';
        self::assertSame(0, $this->pass($runner, $now));
        self::assertSame(2, $scheduling->ticks, 'every duty of the pass ran before the recycle');
        self::assertSame(1, $scheduling->shutdowns);
        self::assertSame(1, $release->shutdowns);
        self::assertSame(1, $released, 'the recycled runner hands its lease to the successor');
        self::assertNotSame([], $this->logLines('restarts to give its memory back — recycling'));
    }

    /**
     * A runner that holds the lease records its start for the startup wait before its first pass,
     * so a duty that finds work in that pass already waits for the end of the wait. A successor in
     * the same launch keeps the start, which {@see \Tests\Unit\Core\Background\RunnerStartupWaitTest} fences.
     */
    public function testARunnerThatHoldsTheLeaseRecordsItsStartForTheStartupWait(): void
    {
        $path = $this->createTemporaryDirectory('runner-start') . '/' . \App\Core\Background\RunnerStartupWait::FILE_NAME;
        $now = 1_800_000_000;
        $clock = new \Tests\Support\Clock\SettableMonotonicClock();
        $wait = new \App\Core\Background\RunnerStartupWait($path, 'launch-a', static fn(): int => $now, $clock);
        $this->leases->method('claim')->willReturn(Result::successWithBool(true));
        $this->leases->method('release')->willReturn(Result::success());
        $this->launcher->method('launch')->willReturn(Result::success());
        $recycle = new RecyclingFakeDuty();
        $recycle->reason = 'The test ends the loop';
        $askedDuringTheFirstPass = null;
        $probe = new FakeDuty('probe', onTick: static function () use ($wait, &$askedDuringTheFirstPass): void {
            $askedDuringTheFirstPass ??= $wait->secondsLeft();
        });

        self::assertSame(0, $this->makeRunner([$probe, $recycle], startupWait: $wait)->run());
        self::assertSame(\App\Config\SettingsRegistry::TASK_AFTER_STARTUP_DELAY_SECONDS, $askedDuringTheFirstPass);
        $clock->advance(60);
        $successor = new \App\Core\Background\RunnerStartupWait($path, 'launch-a', static fn(): int => $now + 60, $clock);
        $successor->begin();
        self::assertSame(\App\Config\SettingsRegistry::TASK_AFTER_STARTUP_DELAY_SECONDS - 60, $successor->secondsLeft(), 'The start is on file for the successor.');
    }

    /**
     * The recycle cap sits at three quarters of the PHP memory limit the runner runs under,
     * because a cap at the limit never fires: PHP stops the process at the limit first, and the
     * runner, which runs under PHP's default of 128 MB, stopped that way on a large library
     * without spawning its successor. An unlimited process keeps the fixed cap.
     */
    public function testTheMemoryCapSitsUnderThePhpMemoryLimit(): void
    {
        $now = 1_000_000;
        $this->launcher->expects(self::once())->method('launch')->willReturn(Result::success());
        $this->leases->method('release')->willReturn(Result::success());
        $limited = $this->makeRunner([new FakeDuty('scheduling')], static fn(): int => $now, memoryBytes: 97 * 1048576, memoryLimitBytes: 128 * 1048576);
        $this->setLeaseConfirmedAt($limited, $now);

        self::assertSame(0, $this->pass($limited, $now), 'a runner past three quarters of its limit recycles');
        self::assertNotSame([], $this->logLines('Memory cap reached'));

        $unlimited = $this->makeRunner([new FakeDuty('scheduling')], static fn(): int => $now, memoryBytes: 97 * 1048576, memoryLimitBytes: null);
        $this->setLeaseConfirmedAt($unlimited, $now);
        self::assertNull($this->pass($unlimited, $now), 'an unlimited runner recycles at the fixed cap');
    }

    /** A lease renewed recently is not asked about again before every duty. */
    public function testAFreshLeaseIsNotRenewedBeforeEveryDuty(): void
    {
        $now = 1_000_000;
        $claims = 0;
        $this->leases->method('claim')->willReturnCallback(function () use (&$claims): Result {
            $claims++;

            return Result::successWithBool(true);
        });
        $first = new FakeDuty('first');
        $second = new FakeDuty('second');
        $runner = $this->makeRunner([$first, $second], static fn(): int => $now);
        $this->setLeaseConfirmedAt($runner, $now - 5);

        self::assertNull($this->pass($runner, $now));
        self::assertSame(0, $claims);
        self::assertSame(1, $second->ticks);
    }

    /** A pass that comes LEASE_RENEW_SECONDS after the last renewal renews before its first duty. */
    public function testALeaseOlderThanTheRenewIntervalIsRenewedBeforeTheFirstDuty(): void
    {
        $now = 1_000_000;
        $order = [];
        $this->leases->method('claim')->willReturnCallback(function () use (&$order): Result {
            $order[] = 'claim';

            return Result::successWithBool(true);
        });
        $duty = new FakeDuty('scheduling', onTick: function () use (&$order): void {
            $order[] = 'tick';
        });
        $runner = $this->makeRunner([$duty], static fn(): int => $now);
        $this->setLeaseConfirmedAt($runner, $now - $this->constant('LEASE_RENEW_SECONDS'));

        self::assertNull($this->pass($runner, $now));
        self::assertSame(['claim', 'tick'], $order);
    }

    /**
     * A runner whose machine slept, or whose virtual machine was paused, finds its steady clock
     * barely moved while the wall clock, which the others judge the heartbeat by, moved on. It
     * renews before its next duty, and one that was replaced meanwhile fires nothing and exits.
     */
    public function testARunnerThatSleptRenewsBeforeItsNextDutyAndExitsWhenReplaced(): void
    {
        $now = 1_000_000;
        $claims = 0;
        $this->leases->method('claim')->willReturnCallback(function () use (&$claims): Result {
            $claims++;

            return Result::successWithBool(false);
        });
        $duty = new FakeDuty('scheduling');
        $wall = 1_800_000_000;
        $runner = $this->makeRunner([$duty], static fn(): int => $now, wallClock: static function () use (&$wall): int {
            return $wall;
        });
        $this->setLeaseConfirmedAt($runner, $now - 5);
        (new \ReflectionProperty(BackgroundRunner::class, 'leaseConfirmedAtWall'))->setValue($runner, $wall);
        $wall += 600;

        self::assertNotNull($this->pass($runner, $now));
        self::assertSame(1, $claims, 'the lease is asked about after the sleep');
        self::assertSame(0, $duty->ticks, 'a replaced runner fires nothing');
    }

    /** A wall clock set back counts as a renewal long ago, because the others then read the heartbeat as ahead. */
    public function testAWallClockSetBackRenewsTheLease(): void
    {
        $now = 1_000_000;
        $claims = 0;
        $this->leases->method('claim')->willReturnCallback(function () use (&$claims): Result {
            $claims++;

            return Result::successWithBool(true);
        });
        $duty = new FakeDuty('scheduling');
        $wall = 1_800_000_000;
        $runner = $this->makeRunner([$duty], static fn(): int => $now, wallClock: static function () use (&$wall): int {
            return $wall;
        });
        $this->setLeaseConfirmedAt($runner, $now - 5);
        (new \ReflectionProperty(BackgroundRunner::class, 'leaseConfirmedAtWall'))->setValue($runner, $wall);
        $wall -= 3600;

        self::assertNull($this->pass($runner, $now));
        self::assertSame(1, $claims);
        self::assertSame(1, $duty->ticks);
    }

    /**
     * A renewal the database refuses keeps the duties running while the last renewal is
     * inside the stale window, and holds them back after it, because nobody can tell then
     * whether another runner holds the lease.
     */
    public function testARefusedRenewalHoldsTheDutiesBackOnlyPastTheStaleWindow(): void
    {
        $now = 1_000_000;
        $this->leases->method('claim')->willReturn(Result::databaseFailure('database is locked'));
        $duty = new FakeDuty('scheduling');
        $runner = $this->makeRunner([$duty], static function () use (&$now): int {
            return $now;
        });
        $this->setLeaseConfirmedAt($runner, $now - 40);

        self::assertNull($this->pass($runner, $now));
        self::assertSame(1, $duty->ticks);

        $now += SettingsRegistry::BACKGROUND_STALE_SECONDS;
        self::assertNull($this->pass($runner, $now));
        self::assertSame(1, $duty->ticks, 'not ticked while the lease cannot be proved');
    }

    /**
     * A restore of a backup from an older version puts a database at an older schema in front
     * of this process, and the migration runner updates it. Until it has, the claim of the
     * lease and every duty would run statements written for today's tables against the older
     * ones, so the runner asks nothing of the database and waits.
     */
    public function testNoDutyRunsWhileTheReopenedDatabaseIsBehindTheSchema(): void
    {
        $database = self::createStub(ReplaceableDatabase::class);
        $reopens = 0;
        $database->method('reopenIfReplaced')->willReturnCallback(static function () use (&$reopens): bool {
            return ++$reopens === 1;
        });
        $pending = true;
        $migration = self::createStub(\App\Core\Database\PendingSchemaMigration::class);
        $migration->method('isPending')->willReturnCallback(static function () use (&$pending): bool {
            return $pending;
        });
        $claims = 0;
        $this->leases->method('claim')->willReturnCallback(static function () use (&$claims): Result {
            $claims++;

            return Result::successWithBool(true, 'claimed')->withCategory('test');
        });
        $duty = new FakeDuty('scheduling');
        $now = 1_000_000;
        $runner = $this->makeRunner([$duty], static fn(): int => $now, database: $database, migration: $migration);

        self::assertNull($this->pass($runner, $now));
        self::assertNull($this->pass($runner, $now));
        self::assertSame(0, $duty->ticks, 'no duty while the database is being updated');
        self::assertSame(0, $claims, 'no claim on tables of an older shape');
        self::assertGreaterThanOrEqual(1, $this->invoke($runner, 'sleepSeconds'), 'the wait is paced');
        self::assertCount(1, $this->logLines('background work waits'), 'said once, not every pass');

        $pending = false;
        self::assertNull($this->pass($runner, $now));
        self::assertSame(1, $duty->ticks);
        self::assertSame(1, $claims);
    }

    /**
     * A pass that could not prove the lease ran no duty, so every duty still asks for a pass at
     * once. Without a pause the loop turns as fast as the database refuses, and each turn logs
     * the refusal, which fills a log by hundreds of lines a second while a disk is full.
     */
    public function testAPassThatCouldNotProveTheLeaseIsFollowedByAPause(): void
    {
        $now = 1_000_000;
        $this->leases->method('claim')->willReturn(Result::databaseFailure('database or disk is full'));
        $runner = $this->makeRunner([new FakeDuty('scheduling')], static function () use (&$now): int {
            return $now;
        });
        $this->setLeaseConfirmedAt($runner, $now - SettingsRegistry::BACKGROUND_STALE_SECONDS - 1);

        self::assertNull($this->pass($runner, $now));

        self::assertGreaterThanOrEqual(1, $this->invoke($runner, 'sleepSeconds'));
    }

    //  Helpers

    /**
     * Call the token resolution on its own, without driving the loop.
     *
     * Through the private method rather than through `run()`, because a runner that is
     * allowed to lose its lease spends the full ACQUIRE_ATTEMPTS × ACQUIRE_SLEEP_SECONDS
     * budget of real `sleep()` doing so. These tests are about the resolution rules;
     * that the resolved token is the one actually claimed under is proved end to end by
     * testTheLeaseIsClaimedUnderTheBackgroundRoleAndTheHandedOverToken(), which pays the
     * budget once for everything that needs it.
     */
    private function resolveLeaseToken(): string
    {
        $token = (new \ReflectionMethod(BackgroundRunner::class, 'resolveLeaseToken'))
            ->invoke($this->makeRunner([new FakeDuty('idle')]));
        self::assertIsString($token);

        return $token;
    }

    /**
     * @param list<BackgroundDuty> $duties
     * @param ?\Closure(): int $clock
     * @param int $memoryBytes What the runner reads as its process's memory. It is fixed,
     *        because this process holds past the recycle cap after other suites ran in it.
     */
    private function makeRunner(
        array $duties,
        ?\Closure $clock = null,
        int $memoryBytes = 32 * 1024 * 1024,
        ?\Closure $wallClock = null,
        ?ReplaceableDatabase $database = null,
        ?\App\Core\Database\PendingSchemaMigration $migration = null,
        ?int $memoryLimitBytes = 1024 * 1048576,
        ?\App\Core\Background\RunnerStartupWait $startupWait = null,
        ?\App\Core\Background\WorkPause $workPause = null,
    ): BackgroundRunner {
        $monotonicClock = self::createStub(\App\Core\Utils\MonotonicClock::class);
        $monotonicClock->method('now')->willReturnCallback($clock ?? (new \App\Core\Utils\SystemMonotonicClock())->now(...));

        return new BackgroundRunner(
            $monotonicClock,
            $this->leases,
            $this->launcher,
            // Real instance pointed at nothing: the reader is final by design (it is a
            // pure /proc read) and these tests never exercise the startup log line.
            new ProcessSupervisionReader('/nonexistent/cgroup'),
            self::createStub(VersionedCache::class),
            $database ?? self::createStub(ReplaceableDatabase::class),
            $migration ?? self::createStub(\App\Core\Database\PendingSchemaMigration::class),
            new ResultHandler($this->logger),
            $this->logger,
            $duties,
            self::createStub(\App\Core\Events\EventFlusher::class),
            self::createStub(\App\Core\Events\EventRecorder::class),
            static fn(): int => $memoryBytes,
            wallClock: $wallClock,
            memoryLimitBytes: static fn(): ?int => $memoryLimitBytes,
            startupWait: $startupWait,
            workPause: $workPause,
        );
    }

    /**
     * While a database is compacted the runner writes nothing and stays the runner, although its
     * lease goes stale, and the first pass afterwards renews the lease and runs the duties.
     */
    public function testACompactionHoldsEveryDutyBackAndTheRunnerGoesOnAfterIt(): void
    {
        [$pause, $holder] = \Tests\Support\Background\HeldWorkPause::compacting($this->createTemporaryDirectory('runner-pause'));
        $duty = new FakeDuty('counting');
        $claims = 0;
        $this->leases->method('claim')->willReturnCallback(static function () use (&$claims): Result {
            $claims++;

            return Result::successWithBool(true);
        });
        $runner = $this->makeRunner([$duty], workPause: $pause);
        $this->setLeaseConfirmedAt($runner, -10_000);

        self::assertNull($this->pass($runner, (int) (hrtime(true) / 1e9)));
        self::assertNull($this->pass($runner, (int) (hrtime(true) / 1e9)));
        self::assertSame(0, $duty->ticks);
        self::assertCount(1, array_filter($this->logger->messagesAt(LogLevel::Info), static fn(string $line): bool => str_contains($line, 'background work waits until that has finished')));

        self::assertSame(0, $claims, 'the lease is not asked for while nobody can write');

        $holder->end();
        self::assertNull($this->pass($runner, (int) (hrtime(true) / 1e9)));
        self::assertSame([1, 1], [$duty->ticks, $claims]);
    }

    /** While a package replaces the program no duty runs, and the lease is still renewed, so no second runner starts. */
    public function testAReplacementOfTheProgramHoldsEveryDutyBackAndRenewsTheLease(): void
    {
        $duty = new FakeDuty('counting');
        $claims = 0;
        $this->leases->method('claim')->willReturnCallback(static function () use (&$claims): Result {
            $claims++;

            return Result::successWithBool(true);
        });
        $runner = $this->makeRunner([$duty], workPause: \Tests\Support\Background\HeldWorkPause::replacing($this->createTemporaryDirectory('runner-pause')));
        $this->setLeaseConfirmedAt($runner, -10_000);

        self::assertNull($this->pass($runner, (int) (hrtime(true) / 1e9)));

        self::assertSame([0, 1], [$duty->ticks, $claims]);
    }

    /** One pass of the loop, without entering it, for a runner that started at `$startedAt`. */
    private function pass(BackgroundRunner $runner, int $startedAt): ?int
    {
        $exit = (new \ReflectionMethod(BackgroundRunner::class, 'pass'))->invoke($runner, 'token', 1234, 'host', $startedAt);
        self::assertTrue($exit === null || is_int($exit));

        return $exit;
    }

    private function setLeaseConfirmedAt(BackgroundRunner $runner, int $at): void
    {
        (new \ReflectionProperty(BackgroundRunner::class, 'leaseConfirmedAt'))->setValue($runner, $at);
    }

    /**
     * Drive exactly one guarded tick of each duty, without entering the endless loop.
     *
     * @param list<BackgroundDuty> $duties
     */
    private function tickOnce(array $duties): void
    {
        $runner = $this->makeRunner($duties);
        $method = new \ReflectionMethod(BackgroundRunner::class, 'tickGuarded');
        foreach ($duties as $duty) {
            $method->invoke($runner, $duty);
        }
    }

    private function invoke(BackgroundRunner $runner, string $name): int
    {
        $value = (new \ReflectionMethod(BackgroundRunner::class, $name))->invoke($runner);
        self::assertIsInt($value);

        return $value;
    }

    private function constant(string $name): int
    {
        $value = (new ReflectionClass(BackgroundRunner::class))->getConstant($name);
        self::assertIsInt($value, $name . ' should be an int constant.');

        return $value;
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

/** A duty that records its ticks and can be told to misbehave. */
final class FakeDuty implements BackgroundDuty
{
    public int $ticks = 0;
    public int $shutdowns = 0;

    public function __construct(
        private readonly string $name,
        private readonly bool $throw = false,
        private readonly bool $fail = false,
        private readonly int $nextTick = 0,
        private readonly ?\Closure $onTick = null,
    ) {}

    public function name(): string
    {
        return $this->name;
    }

    public function tick(): Result
    {
        $this->ticks++;
        if ($this->onTick !== null) {
            ($this->onTick)();
        }
        if ($this->throw) {
            throw new RuntimeException('duty exploded');
        }

        return $this->fail
            ? Result::runtimeFailure('failed', LogLevel::Debug)->withCategory('FakeDuty')
            : Result::success('ok', LogLevel::Debug)->withCategory('FakeDuty');
    }

    public function secondsUntilNextTick(): int
    {
        return $this->nextTick;
    }

    public function shutdown(): void
    {
        $this->shutdowns++;
    }
}

/** A duty that asks the runner to recycle once its reason is set. */
final class RecyclingFakeDuty implements BackgroundDuty, DutyThatRecyclesTheRunner
{
    public ?string $reason = null;
    public int $shutdowns = 0;

    public function name(): string
    {
        return 'runner-memory-release';
    }

    public function tick(): Result
    {
        return Result::noOp();
    }

    public function secondsUntilNextTick(): int
    {
        return 10;
    }

    public function shutdown(): void
    {
        $this->shutdowns++;
    }

    public function recycleReason(): ?string
    {
        return $this->reason;
    }
}
