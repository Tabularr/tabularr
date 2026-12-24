<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Background;

use App\Config\SettingsRegistry;
use App\Core\Background\BackgroundLauncher;
use App\Core\Background\BackgroundSupervisor;
use App\Core\Background\RunnerLaunchRecord;
use App\Core\Background\WorkPause;
use App\Core\Database\DatabaseCompaction;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Models\ResultStatus;
use App\Core\Process\LeaseRole;
use App\Core\Process\ProcessLeaseRepository;
use App\Core\Process\ProcessLeaseStatus;
use App\Core\Process\ProgramReplacement;
use App\Core\Process\ServerProcess;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use PHPUnit\Framework\TestCase;
use Tests\Support\Background\HeldWorkPause;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\Process\NoSuchProcess;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Fences {@see BackgroundSupervisor}. "is the background runner alive? if not, start
 * one", which runs on the web worker boot and as a throttled per-request backstop.
 *
 * What this class deliberately no longer decides
 *
 * As the watcher supervisor it short-circuited before even reading the lease when the
 * host could not watch, or when no library path had monitoring enabled. Those checks are
 * gone from here, and their absence is asserted below: the process it launches now also
 * runs scheduling, so it must start on a Windows box with no inotify and no watched
 * paths exactly as readily as on a fully-configured Linux server. "Can we watch?" became
 * a question about whether the WATCH DUTY is dormant, and it is answered inside the
 * runner (see WatchDutyTest).
 */
final class BackgroundSupervisorTest extends TestCase
{
    use CreatesTemporaryDirectories;

    /**
     *  The inversion the merge introduced, and the one a future change is most likely
     * to undo by reinstating a "nothing to watch" short-circuit here.
     *
     * There is no host on which the background runner should not exist. If this ever
     * starts skipping the launch, scheduling stops on every install that cannot watch
     * files, which is every Windows install. And nothing about it looks broken: the
     * app serves pages perfectly while no scheduled task ever fires again.
     */
    public function testAStaleLeaseLaunchesTheRunnerRegardlessOfAnyWatchCapability(): void
    {
        $launcher = $this->createMock(BackgroundLauncher::class);
        $launcher->expects(self::once())->method('launch')->willReturn(Result::successWithInt(NoSuchProcess::PID, 'launched'));

        self::assertTrue($this->supervisorWithLease($this->staleLease(), $launcher)->ensureRunning()->isSuccess());
    }

    /**
     * A data root with no shared-copy marker of its own, whose `db_dir` names a folder that holds
     * one, opens another data root's copy, so it launches no runner, whatever the lease says, and
     * only the copy's own data root runs one on the copy. The copy's own root launches one.
     */
    public function testARootThatOpensAnotherRootsCopyLaunchesNoRunner(): void
    {
        $copyFolder = $this->createTemporaryDirectory('shared-copy');
        $ownRoot = $this->createTemporaryDirectory('own-root');
        $otherRoot = $this->createTemporaryDirectory('other-root');
        foreach ([$copyFolder, $ownRoot] as $folder) {
            self::assertTrue(\App\Core\Database\Migration\SharedCopyGuard::writeMarker($folder, $ownRoot . '/checkout'));
        }
        $never = $this->createMock(BackgroundLauncher::class);
        $never->expects(self::never())->method('launch');
        $once = $this->createMock(BackgroundLauncher::class);
        $once->expects(self::once())->method('launch')->willReturn(Result::successWithInt(NoSuchProcess::PID, 'launched'));

        $held = $this->supervisorWithLease($this->staleLease(), $never, new \App\Core\Database\Migration\OtherRootsCopy($otherRoot, $copyFolder . '/tabularr.db'))->ensureRunning(force: true);
        $own = $this->supervisorWithLease($this->staleLease(), $once, new \App\Core\Database\Migration\OtherRootsCopy($ownRoot, $copyFolder . '/tabularr.db'))->ensureRunning(force: true);

        self::assertTrue($held->isNoOp(), $held->getMessage());
        self::assertSame('This data root opens another data root\'s shared database copy, so the background runner on the copy is that data root\'s.', $held->getMessage());
        self::assertTrue($own->isSuccess(), $own->getMessage());
    }

    public function testFreshLeaseDoesNotLaunch(): void
    {
        $launcher = $this->createMock(BackgroundLauncher::class);
        $launcher->expects(self::never())->method('launch');

        self::assertTrue($this->supervisorWithLease($this->freshLease(), $launcher)->ensureRunning()->isSuccess());
    }

    public function testSecondImmediateCallIsThrottled(): void
    {
        $lease = $this->createMock(ProcessLeaseRepository::class);
        // Read exactly once across two back-to-back calls: the second is throttled.
        $lease->expects(self::once())->method('read')
            ->willReturn(Result::successWithObject($this->freshLease()));

        $supervisor = $this->supervisorWith($lease, self::createStub(BackgroundLauncher::class));

        self::assertTrue($supervisor->ensureRunning()->isSuccess());

        // The throttled answer is a SILENT NoOp, not a Success carrying "Check
        // throttled.". This backstop runs on every request (~50 per Media Table page
        // load, one per cover image) and a line each made the debug log unreadable.
        // An empty message is what ResultHandler treats as intentional silence.
        $throttled = $supervisor->ensureRunning();
        self::assertSame(ResultStatus::NoOp, $throttled->getStatus());
        self::assertSame('', $throttled->getMessage());
    }

    /**
     * The forced check is what a library-settings save uses: the per-request supervisor
     * already ran before the route handler, so without the bypass a newly-enabled path
     * would wait out the throttle before anything looked at it.
     */
    public function testForcedCheckBypassesTheThrottle(): void
    {
        $lease = $this->createMock(ProcessLeaseRepository::class);
        $lease->expects(self::exactly(2))->method('read')
            ->willReturn(Result::successWithObject($this->freshLease()));

        $supervisor = $this->supervisorWith($lease, self::createStub(BackgroundLauncher::class));

        self::assertTrue($supervisor->ensureRunning()->isSuccess());
        self::assertTrue($supervisor->ensureRunning(true)->isSuccess());
    }

    //  the launch mutex

    /**
     * The bug this exists to stop. The throttle is per-instance and FrankenPHP runs a
     * POOL of workers, so on a stale lease every worker used to reach the launch in the
     * same millisecond and each spawned a process. Observed live as two "launched"
     * lines per launch, the loser exiting ~6s later having booted a database connection
     * for nothing. Losing the claim must mean spawning nothing at all.
     */
    public function testAWorkerThatLosesTheLaunchClaimDoesNotSpawnARunner(): void
    {
        $launcher = $this->createMock(BackgroundLauncher::class);
        $launcher->expects(self::never())->method('launch');

        $lease = $this->createMock(ProcessLeaseRepository::class);
        $lease->method('read')->willReturn(Result::successWithObject($this->staleLease()));
        // Another worker got there first: the atomic UPDATE changed no rows.
        $lease->method('claim')->willReturn(Result::successWithBool(false));
        // Nothing was claimed, so nothing may be released. Releasing here would hand
        // away the WINNER's lease and leave the runner it just spawned leaderless.
        $lease->expects(self::never())->method('release');

        self::assertTrue($this->supervisorWith($lease, $launcher)->ensureRunning()->isSuccess());
    }

    /**
     * The winner spawns under a HELD claim and hands that same token to the runner.
     *
     * Releasing here is what opened the 163 ms hole on 2026-08-24 that let a second
     * request spawn a duplicate runner; the token handover is what closes it.
     */
    public function testTheWinnerHoldsTheLeaseAndHandsItsTokenToTheRunner(): void
    {
        $claimedToken = null;
        $launchedWith = null;

        $lease = $this->createMock(ProcessLeaseRepository::class);
        $lease->method('read')->willReturn(Result::successWithObject($this->staleLease()));
        $lease->expects(self::once())->method('claim')
            ->willReturnCallback(function (LeaseRole $role, string $token) use (&$claimedToken): Result {
                $claimedToken = $token;
                return Result::successWithBool(true);
            });
        $lease->expects(self::never())->method('release');

        $launcher = $this->createMock(BackgroundLauncher::class);
        $launcher->expects(self::once())->method('launch')
            ->willReturnCallback(function (?string $token) use (&$launchedWith): Result {
                $launchedWith = $token;
                return Result::successWithInt(NoSuchProcess::PID, 'launched');
            });

        self::assertTrue($this->supervisorWith($lease, $launcher)->ensureRunning()->isSuccess());

        self::assertNotNull($claimedToken);
        self::assertSame(
            $claimedToken,
            $launchedWith,
            'The runner must be spawned with the token the lease was claimed under, or it cannot adopt the claim.',
        );
    }

    /**
     * A failed spawn keeps the lease rather than handing it back.
     *
     * This is the deliberate trade the token handover makes: the cost is that a spawn
     * which died delays the next attempt by one staleness window, instead of the old
     * behavior where releasing immediately let concurrent requests multiply launches.
     * A held lease expires on its own; a duplicate spawn is another process that never
     * exits.
     */
    public function testAFailedSpawnKeepsTheLeaseUntilItGoesStale(): void
    {
        $launcher = self::createStub(BackgroundLauncher::class);
        $launcher->method('launch')->willReturn(Result::commandFailure('proc_open refused'));

        $lease = $this->createMock(ProcessLeaseRepository::class);
        $lease->method('read')->willReturn(Result::successWithObject($this->staleLease()));
        $lease->method('claim')->willReturn(Result::successWithBool(true));
        $lease->expects(self::never())->method('release');

        self::assertTrue($this->supervisorWith($lease, $launcher)->ensureRunning()->isFailure());
    }

    /** A claim that could not even run is a failure, not a silent no-launch. */
    public function testAnUnusableLeaseTableIsReportedRatherThanSpawning(): void
    {
        $launcher = $this->createMock(BackgroundLauncher::class);
        $launcher->expects(self::never())->method('launch');

        $lease = self::createStub(ProcessLeaseRepository::class);
        $lease->method('read')->willReturn(Result::successWithObject($this->staleLease()));
        $lease->method('claim')->willReturn(Result::databaseFailure('process_leases is gone'));

        self::assertTrue($this->supervisorWith($lease, $launcher)->ensureRunning()->isFailure());
    }

    //  the APP_DISABLE_BACKGROUND_RUNNER gate

    /**
     * The gate the Playwright visual suite sets on its fixture `php -S`.
     *
     * It has to stop the launch BEFORE the lease read, not just before the spawn. The
     * caller's whole reason for setting it is that it is about to delete the database the
     * lease lives in, and a detached runner holding that file open is what made
     * `npm run test:visual` succeed once on a clean checkout and fail on every run after
     * (docs/TESTING.md "The visual suite"). So the repository is asserted untouched
     * rather than merely un-acted-on.
     */
    public function testTheDisableEnvStopsTheLaunchWithoutReadingTheLease(): void
    {
        putenv(BackgroundSupervisor::DISABLED_ENV . '=1');

        $launcher = $this->createMock(BackgroundLauncher::class);
        $launcher->expects(self::never())->method('launch');

        $lease = $this->createMock(ProcessLeaseRepository::class);
        $lease->expects(self::never())->method('read');
        $lease->expects(self::never())->method('claim');

        $result = $this->supervisorWith($lease, $launcher)->ensureRunning();

        self::assertSame(ResultStatus::NoOp, $result->getStatus());
        self::assertSame(BackgroundSupervisor::DISABLED_SUMMARY, $result->getMessage());
    }

    /** A forced check. A library-settings save. Obeys the gate too. */
    public function testTheDisableEnvAlsoStopsAForcedCheck(): void
    {
        putenv(BackgroundSupervisor::DISABLED_ENV . '=yes');

        $launcher = $this->createMock(BackgroundLauncher::class);
        $launcher->expects(self::never())->method('launch');

        $lease = $this->createMock(ProcessLeaseRepository::class);
        $lease->expects(self::never())->method('read');

        self::assertSame(
            ResultStatus::NoOp,
            $this->supervisorWith($lease, $launcher)->ensureRunning(true)->getStatus(),
        );
    }

    /**
     *  The half a guard test usually leaves out: the run that still DOES the thing.
     *
     * `0` and `false` are how a compose file or a launch script spells "leave it running",
     * and reading either as "this variable is present, so stop" would silently take
     * scheduling off an install whose author believed they had switched the gate off.
     *
     * @param string $value
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('offSpellings')]
    public function testAGateSpelledOffStillLaunchesTheRunner(string $value): void
    {
        putenv(BackgroundSupervisor::DISABLED_ENV . '=' . $value);

        $launcher = $this->createMock(BackgroundLauncher::class);
        $launcher->expects(self::once())->method('launch')->willReturn(Result::successWithInt(NoSuchProcess::PID, 'launched'));

        self::assertTrue($this->supervisorWithLease($this->staleLease(), $launcher)->ensureRunning()->isSuccess());
    }

    /** @return array<string, array{0: string}> */
    public static function offSpellings(): array
    {
        return [
            'unset-looking empty string' => [''],
            'zero'                       => ['0'],
            'false'                      => ['false'],
            'FALSE in caps'              => ['FALSE'],
            'padded zero'                => ['  0  '],
        ];
    }

    /**
     * The banner says it out loud. A NoOp is normally the supervisor's silence, and
     * {@see BackgroundSupervisor::summarize()} turns a silent one into "Already checked
     * earlier in this process.", which for a disabled install would be a lie that reads
     * like the steady state.
     */
    public function testTheStartupBannerNamesTheGateRatherThanReportingSilence(): void
    {
        putenv(BackgroundSupervisor::DISABLED_ENV . '=1');

        $summary = BackgroundSupervisor::summarize(
            $this->supervisorWith(
                self::createStub(ProcessLeaseRepository::class),
                self::createStub(BackgroundLauncher::class),
            )->ensureRunning(),
        );

        self::assertStringContainsString(BackgroundSupervisor::DISABLED_ENV, $summary);
        self::assertNotSame(BackgroundSupervisor::ALREADY_CHECKED_SUMMARY, $summary);
    }

    private string $runtimeDir = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->runtimeDir = $this->createTemporaryDirectory('supervisor');
    }

    protected function tearDown(): void
    {
        // putenv() with no '=' removes the variable from this process for good; leaving it
        // set would switch the gate on for every test that runs after this class in the
        // same process, and those all assert that a launch DID happen.
        putenv(BackgroundSupervisor::DISABLED_ENV);
        parent::tearDown();
    }

    /**
     *  Against `BackgroundSupervisor:179 Ternary`, which swaps the two arms and escaped.
     *
     * A fresh heartbeat is the steady state, and the class comment explains why the two
     * arms differ: under every execution model that rebuilds the container per request
     * the throttle above is never reached, so this branch is what runs on all ~50
     * requests of a Media Table page load. An unforced check must therefore say
     * NOTHING. An empty-message success is deliberate silence to ResultHandler::log().
     * while a forced one is somebody deliberately asking and is worth its line.
     *
     * Swapping the arms is invisible to every other test here (both are successes, and
     * nothing else reads the message), and it would either drown the debug log or make
     * the one caller that branches on the text go quiet.
     */
    public function testAFreshLeaseIsSilentUnlessTheCheckWasForced(): void
    {
        $launcher = $this->createMock(BackgroundLauncher::class);
        $launcher->expects(self::never())->method('launch');

        $unforced = $this->supervisorWithLease($this->freshLease(), $launcher)->ensureRunning();
        self::assertTrue($unforced->isSuccess());
        self::assertSame('', $unforced->getMessage(), 'the per-request backstop must not log on a fresh lease');

        $forced = $this->supervisorWithLease($this->freshLease(), $launcher)->ensureRunning(true);
        self::assertTrue($forced->isSuccess());
        self::assertSame(BackgroundSupervisor::ALIVE_SUMMARY, $forced->getMessage(), 'a deliberate check earns its line');
    }

    /**
     *  Against `BackgroundSupervisor:131 PublicVisibility`.
     *
     * `isDisabled()` is public and is the documented answer to "does the background
     * runner exist on this install?". Every other test reaches it through
     * `ensureRunning()`, which is why narrowing it to `protected` changed nothing any of
     * them could see. Asking it directly is both what kills that mutant and the cheapest
     * statement of the parsing rule: `0` and `false` mean off, so
     * `APP_DISABLE_BACKGROUND_RUNNER=0` in a compose file leaves the runner running.
     */
    public function testIsDisabledIsADirectlyAskablePredicate(): void
    {
        putenv(BackgroundSupervisor::DISABLED_ENV);
        self::assertFalse(BackgroundSupervisor::isDisabled(), 'unset means the runner exists');

        putenv(BackgroundSupervisor::DISABLED_ENV . '=0');
        self::assertFalse(BackgroundSupervisor::isDisabled(), '0 is off, not on');

        putenv(BackgroundSupervisor::DISABLED_ENV . '=1');
        self::assertTrue(BackgroundSupervisor::isDisabled());
    }

    //  a holder that died with a fresh heartbeat

    /**
     * A service restart kills the runner with its cgroup, and the boot check is the last one
     * until a web request arrives. A fresh heartbeat whose pid is gone on this host must
     * launch at boot rather than wait out the staleness window.
     */
    public function testAFreshLeaseHeldByADeadPidOnThisHostLaunchesUnderATakeover(): void
    {
        $holder = $this->freshLeaseOnThisHost(4242);
        $takenFrom = null;
        $takenWith = null;

        $lease = $this->createMock(ProcessLeaseRepository::class);
        $lease->method('read')->willReturn(Result::successWithObject($holder));
        // The heartbeat is fresh, so claim() cannot win and must not be the path.
        $lease->expects(self::never())->method('claim');
        $lease->expects(self::once())->method('takeOver')
            ->willReturnCallback(function (LeaseRole $role, ProcessLeaseStatus $observed, string $token) use (&$takenFrom, &$takenWith): Result {
                $takenFrom = $observed;
                $takenWith = $token;
                return Result::successWithBool(true);
            });

        $launchedWith = null;
        $launcher = $this->createMock(BackgroundLauncher::class);
        $launcher->expects(self::once())->method('launch')
            ->willReturnCallback(function (?string $token) use (&$launchedWith): Result {
                $launchedWith = $token;
                return Result::successWithInt(NoSuchProcess::PID, 'launched');
            });

        $probed = [];
        $supervisor = $this->supervisorWith($lease, $launcher, function (int $pid) use (&$probed): bool {
            $probed[] = $pid;
            return false;
        });

        self::assertTrue($supervisor->ensureRunning()->isSuccess());
        self::assertSame([4242], $probed);
        self::assertSame($holder, $takenFrom, 'the swap must compare against the row that was read');
        self::assertNotNull($takenWith);
        self::assertSame($takenWith, $launchedWith, 'the runner adopts the token the takeover recorded');
    }

    /** Every worker sees the same dead holder, and the ones that lose the swap spawn nothing. */
    public function testAWorkerThatLosesTheTakeoverDoesNotSpawn(): void
    {
        $launcher = $this->createMock(BackgroundLauncher::class);
        $launcher->expects(self::never())->method('launch');

        $lease = $this->createMock(ProcessLeaseRepository::class);
        $lease->method('read')->willReturn(Result::successWithObject($this->freshLeaseOnThisHost(4242)));
        $lease->method('takeOver')->willReturn(Result::successWithBool(false));
        $lease->expects(self::never())->method('release');

        $result = $this->supervisorWith($lease, $launcher, static fn(int $pid): bool => false)->ensureRunning();

        self::assertTrue($result->isSuccess());
        self::assertSame('Another worker is launching the runner.', $result->getMessage());
    }

    /**
     * Alive, unknown, and on another host all leave a fresh heartbeat in charge.
     *
     * The heartbeat is the test's own. PHPUnit runs a provider when it builds the suite, which is
     * more than 90 s before the test in a long process.
     *
     * @param ?bool $answer What the probe says about the holder's pid.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('holdersThatKeepTheLease')]
    public function testAFreshLeaseStandsUnlessItsHolderIsProvedDeadOnThisHost(int $pid, string $host, ?bool $answer): void
    {
        $holder = new ProcessLeaseStatus('tok', $pid, $host, gmdate('Y-m-d H:i:s'));
        $launcher = $this->createMock(BackgroundLauncher::class);
        $launcher->expects(self::never())->method('launch');

        $lease = $this->createMock(ProcessLeaseRepository::class);
        $lease->method('read')->willReturn(Result::successWithObject($holder));
        $lease->expects(self::never())->method('takeOver');
        $lease->expects(self::never())->method('claim');

        $result = $this->supervisorWith($lease, $launcher, static fn(int $pid): ?bool => $answer)->ensureRunning();

        self::assertTrue($result->isSuccess());
        self::assertSame('', $result->getMessage());
    }

    /** @return array<string, array{int, string, ?bool}> the holder's pid and host, and the probe's answer */
    public static function holdersThatKeepTheLease(): array
    {
        $here = (string) gethostname();

        return [
            'alive on this host'        => [4242, $here, true],
            'unknown on this host'      => [4242, $here, null],
            'dead pid on another host'  => [4242, $here . '-elsewhere', false],
            'no pid recorded'           => [0, $here, false],
        ];
    }

    /** The default probe answers for this process, which is the supervisor's own claim. */
    public function testTheDefaultProbeKeepsALeaseClaimedByThisProcess(): void
    {
        $launcher = $this->createMock(BackgroundLauncher::class);
        $launcher->expects(self::never())->method('launch');

        $supervisor = $this->supervisorWithLease($this->freshLeaseOnThisHost((int) getmypid()), $launcher);

        self::assertTrue($supervisor->ensureRunning()->isSuccess());
    }

    //  a live holder whose server has ended

    /**
     * A runner whose server died where nothing stopped it renews a fresh lease from a live
     * pid. The starting server takes it over, hands its own server to the new runner, and
     * says so at info.
     */
    public function testAFreshLeaseOfALiveHolderWhoseServerEndedIsTakenOverForThisServer(): void
    {
        $holder = new ProcessLeaseStatus('tok', 4242, (string) gethostname(), gmdate('Y-m-d H:i:s'), new ServerProcess(5151, 'boot:17'));
        $thisServer = new ServerProcess(6060, 'boot:18');
        $taken = null;

        $lease = $this->createMock(ProcessLeaseRepository::class);
        $lease->method('read')->willReturn(Result::successWithObject($holder));
        $lease->expects(self::never())->method('claim');
        $lease->expects(self::once())->method('takeOver')
            ->willReturnCallback(function (LeaseRole $role, ProcessLeaseStatus $observed, string $token, int $pid, string $host, ?ServerProcess $server) use (&$taken): Result {
                $taken = [$observed, $token, $server];

                return Result::successWithBool(true);
            });

        $launched = null;
        $launcher = $this->createMock(BackgroundLauncher::class);
        $launcher->expects(self::once())->method('launch')
            ->willReturnCallback(function (?string $token, ?ServerProcess $server, bool $replacesALiveRunner) use (&$launched): Result {
                $launched = [$token, $server, $replacesALiveRunner];

                return Result::successWithInt(NoSuchProcess::PID, 'launched');
            });

        $logger = new SpyLogger();
        $supervisor = $this->supervisorWith(
            $lease,
            $launcher,
            static fn(int $pid): bool => $pid === 4242,
            static fn(int $pid): ?string => null,
            static fn(): ServerProcess => $thisServer,
            $logger,
        );

        self::assertTrue($supervisor->ensureRunning()->isSuccess());
        self::assertNotNull($taken);
        self::assertSame($holder, $taken[0], 'the swap compares against the row that was read');
        self::assertSame($thisServer, $taken[2]);
        self::assertSame([$taken[1], $thisServer, true], $launched, 'the runner adopts the token, belongs to this server, and starts beside the live one');
        self::assertCount(1, $logger->messagesAt(LogLevel::Info));
        self::assertStringContainsString('server pid 5151, which has stopped', $logger->messagesAt(LogLevel::Info)[0]);
    }

    /**
     * A live server, a server nobody can probe, and a server on another host all leave a
     * fresh lease of a live holder in charge. A holder that names no server stays when the
     * check comes from a process with no server, or the holder is on another host.
     *
     * @param ?bool $serverAlive What the probe says about the server's pid.
     * @param ?ServerProcess $checker The server the checking process belongs to.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('serversThatKeepTheLease')]
    public function testAFreshLeaseStandsUnlessItsServerIsProvedEndedOnThisHost(string $host, ?ServerProcess $server, ?bool $serverAlive, ?string $markNow, ?ServerProcess $checker): void
    {
        $holder = new ProcessLeaseStatus('tok', 4242, $host, gmdate('Y-m-d H:i:s'), $server);
        $launcher = $this->createMock(BackgroundLauncher::class);
        $launcher->expects(self::never())->method('launch');

        $lease = $this->createMock(ProcessLeaseRepository::class);
        $lease->method('read')->willReturn(Result::successWithObject($holder));
        $lease->expects(self::never())->method('takeOver');

        $supervisor = $this->supervisorWith(
            $lease,
            $launcher,
            static fn(int $pid): ?bool => $pid === 4242 ? true : $serverAlive,
            static fn(int $pid): ?string => $markNow,
            static fn(): ?ServerProcess => $checker,
        );

        $result = $supervisor->ensureRunning();
        self::assertTrue($result->isSuccess());
        self::assertSame('', $result->getMessage());
    }

    /** @return array<string, array{string, ?ServerProcess, ?bool, ?string, ?ServerProcess}> the holder's host and server first */
    public static function serversThatKeepTheLease(): array
    {
        $here = (string) gethostname();
        $server = new ServerProcess(5151, 'boot:17');
        $checker = new ServerProcess(6060, 'boot:18');

        return [
            'server runs'                            => [$here, $server, true, 'boot:17', $checker],
            'server cannot be probed'                => [$here, $server, null, null, $checker],
            'server mark cannot be read'             => [$here, $server, true, null, $checker],
            'server ended on another host'           => [$here . '-elsewhere', $server, false, null, $checker],
            'no server, checked with no server'      => [$here, null, false, null, null],
            'no server, on another host'             => [$here . '-elsewhere', null, false, null, $checker],
        ];
    }

    /**
     * A live runner that names no server, as one from a build before servers were recorded,
     * gives way to a server's check, which takes the lease for a runner of its own.
     */
    public function testAFreshLeaseOfARunnerThatNamesNoServerIsTakenOverByAServer(): void
    {
        $holder = new ProcessLeaseStatus('tok', 4242, (string) gethostname(), gmdate('Y-m-d H:i:s'));
        $thisServer = new ServerProcess(6060, 'boot:18');
        $takenFor = null;

        $lease = $this->createMock(ProcessLeaseRepository::class);
        $lease->method('read')->willReturn(Result::successWithObject($holder));
        $lease->expects(self::never())->method('claim');
        $lease->expects(self::once())->method('takeOver')
            ->willReturnCallback(function (LeaseRole $role, ProcessLeaseStatus $observed, string $token, int $pid, string $host, ?ServerProcess $server) use (&$takenFor): Result {
                $takenFor = $server;

                return Result::successWithBool(true);
            });
        $launcher = $this->createMock(BackgroundLauncher::class);
        $launcher->expects(self::once())->method('launch')->with(self::isString(), $thisServer, true)->willReturn(Result::successWithInt(NoSuchProcess::PID, 'launched'));

        $logger = new SpyLogger();
        $supervisor = $this->supervisorWith(
            $lease,
            $launcher,
            static fn(int $pid): bool => true,
            static fn(int $pid): ?string => null,
            static fn(): ServerProcess => $thisServer,
            $logger,
        );

        self::assertTrue($supervisor->ensureRunning()->isSuccess());
        self::assertSame($thisServer, $takenFor);
        self::assertSame(
            ['Background runner pid 4242 belongs to no server. Starting a runner for server pid 6060.'],
            $logger->messagesAt(LogLevel::Info),
        );
    }

    /**
     * A runner cannot renew its lease while Optimize Databases vacuums the database, which took
     * six minutes on a library of more than 500,000 files. On 2026-11-27 a request read that lease as
     * stale and started a second runner beside the first, which still ran. A late heartbeat
     * whose holder still runs on this host, for a server that still runs, is waited out.
     */
    public function testALateHeartbeatOfARunnerThatStillRunsStartsNoSecondRunner(): void
    {
        $lease = $this->createMock(ProcessLeaseRepository::class);
        $lease->method('read')->willReturn(Result::successWithObject($this->leaseOnThisHost(4242, 600)));
        $lease->expects(self::never())->method('claim');
        $lease->expects(self::never())->method('takeOver');
        $launcher = $this->createMock(BackgroundLauncher::class);
        $launcher->expects(self::never())->method('launch');
        $logger = new SpyLogger();

        $supervisor = $this->supervisorWith($lease, $launcher, static fn(int $pid): bool => $pid === 4242, logger: $logger);

        self::assertTrue($supervisor->ensureRunning()->isSuccess());
        self::assertTrue($supervisor->ensureRunning(true)->isSuccess());
        self::assertSame(
            [NameMark::fromStars('The background runner, pid 4242, has not checked in for 10 minutes, but it still runs, so no second runner starts. A runner cannot check in while *Optimize Databases* holds the database.')],
            $logger->messagesAt(LogLevel::Info),
            'The wait is said once.',
        );
    }

    /** A holder that has not checked in for longer than any vacuum takes is replaced, and it ends at its next renewal. */
    public function testARunnerThatStaysSilentPastTheLongestWaitIsReplaced(): void
    {
        $holder = $this->leaseOnThisHost(4242, SettingsRegistry::BACKGROUND_UNRESPONSIVE_SECONDS + 60);
        $lease = $this->createMock(ProcessLeaseRepository::class);
        $lease->method('read')->willReturn(Result::successWithObject($holder));
        $lease->expects(self::never())->method('claim');
        $lease->expects(self::once())->method('takeOver')->with(LeaseRole::Background, $holder)->willReturn(Result::successWithBool(true));
        $launcher = $this->createMock(BackgroundLauncher::class);
        $launcher->expects(self::once())->method('launch')->with(self::isString(), null, true)->willReturn(Result::successWithInt(NoSuchProcess::PID, 'launched'));

        self::assertTrue($this->supervisorWith($lease, $launcher, static fn(int $pid): bool => true)->ensureRunning()->isSuccess());
    }

    /** A stale lease whose holder is gone, or cannot be asked about, still launches at once. */
    public function testAStaleLeaseOfAHolderThatIsGoneOrUnknownLaunchesAtOnce(): void
    {
        foreach ([false, null] as $answer) {
            $launcher = $this->createMock(BackgroundLauncher::class);
            $launcher->expects(self::once())->method('launch')->willReturn(Result::successWithInt(NoSuchProcess::PID, 'launched'));
            $lease = self::createStub(ProcessLeaseRepository::class);
            $lease->method('read')->willReturn(Result::successWithObject($this->leaseOnThisHost(4242, 600)));
            $lease->method('claim')->willReturn(Result::successWithBool(true));

            self::assertTrue($this->supervisorWith($lease, $launcher, static fn(int $pid): ?bool => $answer)->ensureRunning()->isSuccess());
        }
    }

    /** A launch on a stale lease records this server in the claim and hands it to the runner. */
    public function testAStaleLeaseIsClaimedForThisServer(): void
    {
        $thisServer = new ServerProcess(6060, 'boot:18');
        $claimedFor = null;
        $lease = $this->createMock(ProcessLeaseRepository::class);
        $lease->method('read')->willReturn(Result::successWithObject($this->staleLease()));
        $lease->expects(self::once())->method('claim')
            ->willReturnCallback(function (LeaseRole $role, string $token, int $pid, string $host, int $stale, ?ServerProcess $server) use (&$claimedFor): Result {
                $claimedFor = $server;

                return Result::successWithBool(true);
            });
        $launcher = $this->createMock(BackgroundLauncher::class);
        $launcher->expects(self::once())->method('launch')->with(self::isString(), $thisServer, false)->willReturn(Result::successWithInt(NoSuchProcess::PID, 'launched'));

        $supervisor = $this->supervisorWith($lease, $launcher, null, null, static fn(): ServerProcess => $thisServer);

        self::assertTrue($supervisor->ensureRunning()->isSuccess());
        self::assertSame($thisServer, $claimedFor);
    }

    //  Helpers

    /**
     * @param ?\Closure(int): ?bool $processIsAlive
     * @param ?\Closure(int): ?string $startMarkOf
     * @param ?\Closure(): ?ServerProcess $currentServer
     */
    private function supervisorWith(
        ProcessLeaseRepository $lease,
        BackgroundLauncher $launcher,
        ?\Closure $processIsAlive = null,
        ?\Closure $startMarkOf = null,
        ?\Closure $currentServer = null,
        ?LoggerInterface $logger = null,
        ?\App\Core\Database\Migration\OtherRootsCopy $otherRootsCopy = null,
        ?WorkPause $workPause = null,
    ): BackgroundSupervisor {
        return new BackgroundSupervisor(
            new \App\Core\Utils\SystemMonotonicClock(),
            $lease,
            $launcher,
            self::createStub(ResultHandler::class),
            $logger ?? self::createStub(LoggerInterface::class),
            $processIsAlive,
            $startMarkOf,
            $currentServer,
            new RunnerLaunchRecord($this->runtimeDir . '/runner-launch.json', $this->runtimeDir . '/background-runner.log'),
            otherRootsCopy: $otherRootsCopy,
            workPause: $workPause,
        );
    }

    private function freshLeaseOnThisHost(int $pid): ProcessLeaseStatus
    {
        return new ProcessLeaseStatus('tok', $pid, (string) gethostname(), gmdate('Y-m-d H:i:s'));
    }

    private function leaseOnThisHost(int $pid, int $secondsSinceHeartbeat): ProcessLeaseStatus
    {
        return new ProcessLeaseStatus('tok', $pid, (string) gethostname(), gmdate('Y-m-d H:i:s', time() - $secondsSinceHeartbeat));
    }

    private function supervisorWithLease(ProcessLeaseStatus $status, BackgroundLauncher $launcher, ?\App\Core\Database\Migration\OtherRootsCopy $otherRootsCopy = null): BackgroundSupervisor
    {
        $lease = self::createStub(ProcessLeaseRepository::class);
        $lease->method('read')->willReturn(Result::successWithObject($status));
        $lease->method('claim')->willReturn(Result::successWithBool(true));
        $lease->method('release')->willReturn(Result::success('released'));

        return $this->supervisorWith($lease, $launcher, otherRootsCopy: $otherRootsCopy);
    }

    private function staleLease(): ProcessLeaseStatus
    {
        // Heartbeat well past the 90s staleness window.
        return new ProcessLeaseStatus('tok', 1, 'host', gmdate('Y-m-d H:i:s', time() - 3600));
    }

    /**
     * A stale lease starts no second runner while a database is compacted, which is what made it
     * stale, nor while a package replaces the program. Afterwards a runner starts where none runs.
     */
    public function testNoRunnerStartsWhileTabularrStartsNoWork(): void
    {
        $lease = self::createStub(ProcessLeaseRepository::class);
        $lease->method('read')->willReturn(Result::successWithObject($this->leaseOnThisHost(4242, 3600)));
        $lease->method('claim')->willReturn(Result::successWithBool(true));
        $launches = 0;
        $launcher = self::createStub(BackgroundLauncher::class);
        $launcher->method('launch')->willReturnCallback(static function () use (&$launches): Result {
            $launches++;

            return Result::successWithInt(NoSuchProcess::PID);
        });
        [$compacting, $holder] = HeldWorkPause::compacting($this->runtimeDir);
        foreach ([$compacting, HeldWorkPause::replacing($this->runtimeDir)] as $pause) {
            self::assertTrue($this->supervisorWith($lease, $launcher, static fn(int $pid): bool => false, workPause: $pause)->ensureRunning(force: true)->isSuccess());
        }
        self::assertSame(0, $launches);

        $holder->end();
        self::assertTrue($this->supervisorWith($lease, $launcher, static fn(int $pid): bool => false, workPause: $compacting)->ensureRunning(force: true)->isSuccess());
        self::assertSame(1, $launches);
    }

    /**
     * Where no probe can tell whether the holder runs, a runner that waited for a compaction gets the
     * time to renew its lease before a second one starts beside it.
     */
    public function testARunnerThatWaitedForACompactionIsNotReplacedWhereNothingCanTellThatItRuns(): void
    {
        $lease = self::createStub(ProcessLeaseRepository::class);
        $lease->method('read')->willReturn(Result::successWithObject($this->leaseOnThisHost(4242, 300)));
        $lease->method('claim')->willReturn(Result::successWithBool(true));
        $launcher = $this->createMock(BackgroundLauncher::class);
        $launcher->expects(self::once())->method('launch')->willReturn(Result::successWithInt(NoSuchProcess::PID));
        $unknown = static fn(int $pid): ?bool => null;
        $lock = $this->runtimeDir . '/ended.lock';
        $pause = new WorkPause(new DatabaseCompaction($lock), new ProgramReplacement($this->runtimeDir . '/no-sign', onLinux: true));
        touch($lock);
        self::assertTrue($this->supervisorWith($lease, $launcher, $unknown, workPause: $pause)->ensureRunning(force: true)->isSuccess());

        touch($lock, time() - 3600);
        self::assertTrue($this->supervisorWith($lease, $launcher, $unknown, workPause: $pause)->ensureRunning(force: true)->isSuccess());
    }

    /** A supervisor checks leases again at the monotonic throttle boundary. */
    public function testLeaseReadThrottleUsesMonotonicElapsedTime(): void
    {
        $clock = new \Tests\Support\Clock\SettableMonotonicClock(0.0);
        $lease = $this->createMock(ProcessLeaseRepository::class);
        $lease->expects(self::exactly(2))->method('read')->willReturn(Result::successWithObject($this->freshLease()));
        $launcher = $this->createMock(BackgroundLauncher::class);
        $launcher->expects(self::never())->method('launch');
        $supervisor = new BackgroundSupervisor(
            $clock,
            $lease,
            $launcher,
            self::createStub(ResultHandler::class),
            self::createStub(LoggerInterface::class),
        );
        self::assertTrue($supervisor->ensureRunning()->isSuccess());
        $clock->advance(\App\Config\SettingsRegistry::BACKGROUND_MIN_CHECK_INTERVAL_SECONDS - 0.25);
        self::assertTrue($supervisor->ensureRunning()->isNoOp());
        $clock->advance(0.25);
        self::assertTrue($supervisor->ensureRunning()->isSuccess());
    }

    private function freshLease(): ProcessLeaseStatus
    {
        return new ProcessLeaseStatus('tok', 1, 'host', gmdate('Y-m-d H:i:s', time()));
    }
}
