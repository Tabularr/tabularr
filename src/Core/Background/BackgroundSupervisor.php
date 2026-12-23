<?php

declare(strict_types=1);

namespace App\Core\Background;

use App\Config\SettingsRegistry;
use App\Core\Database\Migration\OtherRootsCopy;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Models\ResultStatus;
use App\Core\Process\LeaseRole;
use App\Core\Process\ProcessLeaseRepository;
use App\Core\Process\ProcessLeaseStatus;
use App\Core\Process\ProcessSwitch;
use App\Core\Process\ServerProcess;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\DbClock;
use App\Core\Utils\DurationFormatter;
use App\Core\Utils\MonotonicClock;
use App\Core\Utils\NameMark;
use App\Core\Utils\ProcessUtils;
use App\Core\Utils\ResultHandler;

/**
 * Starts a background runner when the lease heartbeat is stale, when its holder has died on
 * this host, when the server its holder belongs to has ended, or when the runner it launched
 * last ended while it started, and does nothing while a live holder of a live server keeps the
 * lease fresh or a launched runner is still starting.
 *
 * The web worker boot and a throttled per-request backstop both call it. It reads one
 * indexed lease row, so the runner comes back after a crash with no deployment
 * configuration.
 *
 * There is always a process to start, because the scheduling duty needs one whatever the
 * host can watch. Whether a host can watch and whether any path has inotify enabled decide
 * whether the watch duty is dormant, inside the runner, in
 * {@see \App\Library\Watch\WatchDuty}.
 *
 * The per-instance throttle keeps the per-request path near-free. In FrankenPHP worker mode
 * this object is a singleton, so at most one lease read happens per
 * {@see SettingsRegistry::BACKGROUND_MIN_CHECK_INTERVAL_SECONDS} per worker. The pool holds
 * one instance per worker, so the throttle cannot stop two workers from launching the same
 * runner. {@see launchUnderClaim()} settles that with the lease row itself.
 */
class BackgroundSupervisor
{
    /** What a data root that opens another data root's shared database copy answers instead of launching a runner. */
    public const string OTHER_ROOTS_COPY_SUMMARY = 'This data root opens another data root\'s shared database copy, so the background runner on the copy is that data root\'s.';

    /**
     * How a silent outcome is described to a caller that reports one anyway, which today is
     * the startup banner.
     *
     * The words live here once, because they are both this class's log message for a forced
     * check and the banner's text for the silent unforced one. {@see summarize()} maps a
     * silent Result's status onto them: an empty-message Success is alive, and a NoOp is
     * already checked.
     */
    public const string ALIVE_SUMMARY = 'Background runner is alive (heartbeat fresh).';

    /**
     * The banner does not reach this in practice, because its call is the first supervisor
     * call of its execution, at worker boot or in a fresh process under a per-request model,
     * so the throttle never answers it.
     *
     * The name states the state rather than the mechanism, which also keeps it clear of
     * TunableConstOwnershipTest. "THROTTLED" contains the `TTL` token that fence scans for,
     * and this is a display string rather than a knob.
     */
    public const string ALREADY_CHECKED_SUMMARY = 'Already checked earlier in this process.';

    /**
     * The environment switch that stops this process from launching a background runner.
     *
     * It is an environment variable rather than a setting because it is a property of one
     * process's job rather than of the installation. The callers are harnesses that start a
     * web server they intend to kill: `tools/preview-server.php`, and the Playwright visual
     * suite in `playwright.config.mjs`. Without it the suite's fixture `php -S` spawns a
     * detached runner through {@see BackgroundLauncher} that inherits `TABULARR_DB_PATH`,
     * outlives the Windows process-tree kill, and holds the fixture database open so the next
     * run cannot reset it. A setting could not express that, because the setting lives in the
     * database the harness is about to delete.
     *
     * It is not for a real install. An install that switches it on has no scheduling, no
     * connection monitoring and no file watching, and nothing else restores them.
     */
    public const string DISABLED_ENV = ProcessSwitch::BackgroundRunner->value;

    /**
     * Reported rather than returned as silence, because an install that has the switch set
     * without meaning to has lost every scheduled task, and a startup banner saying nothing
     * is how that goes unnoticed.
     */
    public const string DISABLED_SUMMARY = 'Background runner disabled by ' . self::DISABLED_ENV . '.';

    /** How many runners in a row end while they start before the Events page says so. */
    private const int FAILED_STARTS_UNTIL_WARNING = 2;

    private ?float $lastCheckAt = null;

    /** The holder whose late heartbeat this process has already logged, so the wait is said once. */
    private ?int $lateHolderNoted = null;

    /**
     * @param ?\Closure(int): ?bool $processIsAlive Answers whether a pid on this host is
     *        alive, or null when it cannot without a subprocess. It is injectable so a test
     *        can name a dead holder, and defaults to
     *        {@see ProcessUtils::isAliveWithoutSpawning()}.
     * @param ?\Closure(int): ?string $startMarkOf Reads a pid's start mark, and defaults to
     *        {@see ProcessUtils::startMarkBySpawning()}, which starts `ps` on macOS only.
     * @param ?\Closure(): ?ServerProcess $currentServer Names the server this process is, and
     *        defaults to {@see ServerProcess::current()}.
     * @param RunnerLaunchRecord $launchRecord Names the runner process a claim of this class launched.
     * @param ?\Closure(int): bool $processIsAliveBySpawning Answers for a launched runner where
     *        $processIsAlive cannot, {@see ProcessUtils::isAlive()} by default.
     */
    public function __construct(
        private readonly MonotonicClock $monotonicClock,
        private readonly ProcessLeaseRepository $leaseRepository,
        private readonly BackgroundLauncher     $launcher,
        private readonly ResultHandler          $resultHandler,
        private readonly LoggerInterface        $logger,
        private readonly ?\Closure              $processIsAlive = null,
        private readonly ?\Closure              $startMarkOf = null,
        private readonly ?\Closure              $currentServer = null,
        private readonly RunnerLaunchRecord     $launchRecord = new RunnerLaunchRecord(),
        private readonly ?\Closure              $processIsAliveBySpawning = null,
        private readonly ?OtherRootsCopy        $otherRootsCopy = null,
        private readonly ?WorkPause             $workPause = null,
    ) {}

    /**
     * Puts words to what {@see ensureRunning()} decided, for a caller that reports an
     * outcome even when the log wanted none. Today that is the startup banner.
     *
     * A steady-state answer is returned with an empty message so it does not repeat on every
     * request, which would leave the banner printing `background=` and nothing after it. The
     * status distinguishes the two silent answers.
     *
     * @param Result<null> $result
     */
    public static function summarize(Result $result): string
    {
        $message = $result->getMessage();
        if ($message !== '') {
            return $message;
        }

        return $result->getStatus() === ResultStatus::NoOp
            ? self::ALREADY_CHECKED_SUMMARY
            : self::ALIVE_SUMMARY;
    }

    /**
     * Whether {@see DISABLED_ENV} switches the runner off for this process, as
     * {@see ProcessSwitch::isOff()} reads it.
     */
    public static function isDisabled(): bool
    {
        return ProcessSwitch::BackgroundRunner->isOff();
    }

    /**
     * Ensures a background runner is running, launching one when the lease is stale. It is
     * throttled per instance, so it is safe to call on every request.
     *
     * @return Result<null>
     */
    public function ensureRunning(bool $force = false): Result
    {
        if (self::isDisabled()) {
            // Ahead of the throttle, so the answer does not depend on how many times this
            // instance has been asked. Ahead of the lease read, so a harness pointed at a
            // database it is about to delete never opens it from here.
            return Result::noOp(self::DISABLED_SUMMARY, LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        $now = $this->monotonicClock->now();
        if (!$force && $this->lastCheckAt !== null && ($now - $this->lastCheckAt) < SettingsRegistry::BACKGROUND_MIN_CHECK_INTERVAL_SECONDS) {
            // Silent, because an empty-message NoOp reads as intentional silence to
            // {@see ResultHandler::log()}. The throttle is the steady state: a Media Table
            // page load makes about 50 requests, one per cover image, that reach this
            // backstop, and a line each fills the debug log with reports that nothing
            // happened. A caller that has to say something, such as the startup banner,
            // branches on the NoOp status rather than the message.
            return Result::noOp()->withCategory(LogCategory::forClass(self::class));
        }
        $this->lastCheckAt = $now;

        // A data root that opens another data root's shared database copy launches no runner, so
        // the copy's own data root is the one whose runner writes its heartbeat and runs its
        // schedules. After the throttle, so the steady state pays nothing for the two file checks.
        if ($this->otherRootsCopy?->applies() === true) {
            return Result::noOp(self::OTHER_ROOTS_COPY_SUMMARY, LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        // A compaction keeps the runner from renewing its lease, which then reads as stale while the
        // runner waits, and a runner started while a package replaces the program loads half of each
        // version. The next check after either starts one where none runs.
        if ($this->workPause?->reason() !== null) {
            return Result::success('', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        $leaseResult = $this->leaseRepository->read(LeaseRole::Background)->log($this->resultHandler, __METHOD__);
        if ($leaseResult->isFailure()) {
            return $leaseResult;
        }

        $lease = $leaseResult->getValue();
        $launch = $this->launchOf($lease);
        if ($launch !== null) {
            $answer = $this->answerForAStart($lease, $launch);
            if ($answer !== null) {
                return $answer;
            }
        }
        if ($lease->isStale(SettingsRegistry::BACKGROUND_STALE_SECONDS)) {
            $late = $this->lateButRunning($lease);
            if ($late === null) {
                return $this->launchUnderClaim(null);
            }
            if ($late < SettingsRegistry::BACKGROUND_UNRESPONSIVE_SECONDS) {
                return Result::success('', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
            }

            return $this->launchUnderClaim($lease, sprintf(
                'The background runner, pid %d, has not checked in for %s although it still runs, so a new runner starts and the old one ends when it next checks in.',
                $lease->holderPid,
                DurationFormatter::words($late),
            ));
        }

        if ($this->holderIsGone($lease)) {
            return $this->launchUnderClaim($lease);
        }

        $reason = $this->whyALiveHolderGivesWay($lease);
        if ($reason !== null) {
            return $this->launchUnderClaim($lease, $reason);
        }

        // A fresh heartbeat is the steady state, so an unforced check says nothing. The
        // per-request backstop is unforced, and an execution model that rebuilds the
        // container per request, such as `php -S` or FrankenPHP without workers, never
        // reaches the throttle above, so this branch is what runs on all 50 requests of
        // a Media Table page load. A forced check is somebody asking, as a
        // library-settings save does, which is rare and worth its line.
        return $force
            ? Result::success(self::ALIVE_SUMMARY, LogLevel::Debug)->withCategory(LogCategory::forClass(self::class))
            : Result::success('', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The recorded launch this lease was claimed for, or null when the lease stands for another,
     * as after a recycle, when its holder is on another host, or when nothing was recorded.
     *
     * A recorded clock ahead of this machine's was read before the machine last started.
     */
    private function launchOf(ProcessLeaseStatus $lease): ?RunnerLaunch
    {
        if ($lease->instanceToken === '' || !self::isOnThisHost($lease)) {
            return null;
        }
        $launch = $this->launchRecord->read();

        return $launch !== null && $launch->leaseToken === $lease->instanceToken && $launch->startedClock <= $this->monotonicClock->now() ? $launch : null;
    }

    /**
     * What to do about a runner that is still starting or that ended while it started, or null
     * when the launch is neither and the lease is judged as any other is.
     *
     * Until a launched runner takes the lease over, the lease names the process that launched it,
     * which says nothing about the runner. The launch record names the runner's own process:
     *
     *  - A runner that still runs is only slow to start, as with a large database on a slow disk or
     *    while Optimize Databases holds the database. No second runner starts beside it until
     *    {@see SettingsRegistry::BACKGROUND_UNRESPONSIVE_SECONDS} have passed.
     *  - A runner that ended while it started is replaced
     *    {@see SettingsRegistry::BACKGROUND_START_SECONDS} after its launch, and each such start in
     *    a row doubles the wait, so a runner that can never start is not launched again and again
     *    without a pause. A runner that took the lease over and ended within that time counts too.
     *
     * A server that has ended leaves the lease to the rules for that, which start a runner at once.
     *
     * @return ?Result<null>
     */
    private function answerForAStart(ProcessLeaseStatus $lease, RunnerLaunch $launch): ?Result
    {
        $tookOver = $lease->holderPid !== $launch->launcherPid;
        $ended = $tookOver ? $this->holderIsGone($lease) : $this->launchedRunnerHasEnded($launch);
        if ($ended === null || $tookOver && !$ended) {
            return null;
        }
        $gaveWay = $this->whyALiveHolderGivesWay($lease);
        if ($gaveWay !== null && (!$ended || $lease->server !== null)) {
            return null;
        }
        $age = (int) ($this->monotonicClock->now() - $launch->startedClock);
        $wait = Result::success('', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));

        if (!$ended) {
            if ($age < SettingsRegistry::BACKGROUND_UNRESPONSIVE_SECONDS) {
                $this->noteSlowStart($launch, $age);

                return $wait;
            }

            return $this->launchUnderClaim($lease, sprintf(
                'The background runner, pid %d, has been starting for %s and has not finished, so a new runner starts.',
                $launch->pid,
                DurationFormatter::words(self::wholeMinutes($age)),
            ));
        }

        if (!self::endedWhileStarting($lease, $launch)) {
            return null;
        }
        if ($age < self::waitAfterFailedStart($launch->failedStarts)) {
            return $wait;
        }

        return $this->launchUnderClaim($lease, failedStarts: $launch->failedStarts + 1, failedLaunch: $launch);
    }

    /**
     * Whether the process a launch started has ended, or null when nothing can tell, as for a
     * launch whose pid was never learned.
     */
    private function launchedRunnerHasEnded(RunnerLaunch $launch): ?bool
    {
        if ($launch->spawnError !== '') {
            return true;
        }
        if ($launch->pid < 1) {
            return null;
        }

        $runner = new ServerProcess($launch->pid, $launch->startMark);
        $startMarkOf = $this->startMarkOf ?? ProcessUtils::startMarkBySpawning(...);
        $ended = $runner->hasEnded($this->isAlive(), $startMarkOf);
        // The probe that starts a program is asked only about a launch old enough to act on.
        if ($ended === null && $this->monotonicClock->now() - $launch->startedClock >= SettingsRegistry::BACKGROUND_START_SECONDS) {
            return $runner->hasEnded($this->processIsAliveBySpawning ?? ProcessUtils::isAlive(...), $startMarkOf);
        }

        return $ended;
    }

    /** Whether a runner that has ended never took the lease over, or ended soon after it did. */
    private static function endedWhileStarting(ProcessLeaseStatus $lease, RunnerLaunch $launch): bool
    {
        $lastHeartbeat = $lease->heartbeatAt === null ? null : DbClock::parse($lease->heartbeatAt);

        return $lastHeartbeat === null || $lastHeartbeat - $launch->startedAt < SettingsRegistry::BACKGROUND_START_SECONDS;
    }

    /** The seconds between a launch that ended while it started and the next one, after `$failedStarts` such launches before it. */
    private static function waitAfterFailedStart(int $failedStarts): int
    {
        return min(SettingsRegistry::BACKGROUND_UNRESPONSIVE_SECONDS, SettingsRegistry::BACKGROUND_START_SECONDS << min(10, max(0, $failedStarts)));
    }

    /** Says once per runner that it is slow to start, which is why no schedule runs meanwhile. */
    private function noteSlowStart(RunnerLaunch $launch, int $age): void
    {
        if ($age < SettingsRegistry::BACKGROUND_STALE_SECONDS || $this->lateHolderNoted === $launch->pid) {
            return;
        }
        $this->lateHolderNoted = $launch->pid;
        $this->logger->info(sprintf(
            NameMark::fromStars('The background runner, pid %d, has been starting for %s and still runs, so no second runner starts. A start waits while *Optimize Databases* holds the database.'),
            $launch->pid,
            DurationFormatter::words(self::wholeMinutes($age)),
        ), LogCategory::forClass(self::class));
    }

    /** Whole minutes from one minute on, because a line says about how long something took. */
    private static function wholeMinutes(int $seconds): int
    {
        return $seconds >= 60 ? intdiv($seconds, 60) * 60 : $seconds;
    }

    /**
     * The seconds since the heartbeat of a stale lease whose holder still runs on this host, for
     * a server that has not ended, or null when the holder is gone, cannot be asked about, or
     * runs elsewhere.
     *
     * A runner cannot renew its lease while Optimize Databases vacuums the database, and every
     * request that reads the lease meanwhile would start a second runner beside it. On
     * 2026-11-27 the vacuum held the database for six minutes, and a request whose own write
     * waited behind it read the lease as stale and started one. The wait is said once per holder.
     */
    private function lateButRunning(ProcessLeaseStatus $lease): ?int
    {
        if ($lease->holderPid < 1 || !self::isOnThisHost($lease)) {
            return null;
        }
        $alive = $this->isAlive()($lease->holderPid);
        // Where no probe can tell, a runner that waited for a compaction gets the time to renew.
        if ($alive === false || $alive === null && $this->workPause?->compactionEndedWithin(SettingsRegistry::BACKGROUND_STALE_SECONDS) !== true) {
            return null;
        }
        if ($lease->server !== null && $lease->server->hasEnded($this->isAlive(), $this->startMarkOf ?? ProcessUtils::startMarkBySpawning(...)) === true) {
            return null;
        }
        $late = $lease->heartbeatAgeSeconds();
        if ($late === null) {
            return null;
        }
        $late = self::wholeMinutes($late);
        if ($this->lateHolderNoted !== $lease->holderPid) {
            $this->lateHolderNoted = $lease->holderPid;
            $this->logger->info(sprintf(
                NameMark::fromStars('The background runner, pid %d, has not checked in for %s, but it still runs, so no second runner starts. A runner cannot check in while *Optimize Databases* holds the database.'),
                $lease->holderPid,
                DurationFormatter::words($late),
            ), LogCategory::forClass(self::class));
        }

        return $late;
    }

    /**
     * Whether a lease with a fresh heartbeat is held by a process on this host that no
     * longer runs.
     *
     * A service restart kills the runner with its cgroup well inside
     * {@see SettingsRegistry::BACKGROUND_STALE_SECONDS}, and the boot check is the last one
     * until a web request arrives. A holder on another host, or a host that cannot probe
     * without a subprocess, keeps the heartbeat as the only evidence.
     */
    private function holderIsGone(ProcessLeaseStatus $lease): bool
    {
        if ($lease->holderPid < 1 || !self::isOnThisHost($lease)) {
            return false;
        }

        return $this->isAlive()($lease->holderPid) === false;
    }

    /**
     * Why a fresh lease of a live holder on this host passes to this server, or null when it
     * stands.
     *
     * A holder whose server has ended is a runner nothing stopped, as under a bare
     * `frankenphp run` or `php -S`, and it renews while running the code it started with. A
     * holder that names no server, as one started by hand or by a build before servers were
     * recorded, gives way to a check made by a server. A check from a process with no
     * server, and a holder on another host, leave the heartbeat as the only evidence.
     */
    private function whyALiveHolderGivesWay(ProcessLeaseStatus $lease): ?string
    {
        if ($lease->holderPid < 1 || !self::isOnThisHost($lease)) {
            return null;
        }

        $holderServer = $lease->server;
        if ($holderServer !== null) {
            $ended = $holderServer->hasEnded($this->isAlive(), $this->startMarkOf ?? ProcessUtils::startMarkBySpawning(...));

            return $ended !== true ? null : sprintf(
                'Background runner pid %d belongs to server pid %d, which has stopped. Starting a runner for this server.',
                $lease->holderPid,
                $holderServer->pid,
            );
        }

        $server = ($this->currentServer ?? ServerProcess::current(...))();

        return $server === null ? null : sprintf(
            'Background runner pid %d belongs to no server. Starting a runner for server pid %d.',
            $lease->holderPid,
            $server->pid,
        );
    }

    private static function isOnThisHost(ProcessLeaseStatus $lease): bool
    {
        $host = gethostname();

        return $host !== false && $lease->holderHost === $host;
    }

    /** @return \Closure(int): ?bool */
    private function isAlive(): \Closure
    {
        return $this->processIsAlive ?? ProcessUtils::isAliveWithoutSpawning(...);
    }

    /**
     * Wins the stale lease before spawning, so exactly one worker launches a runner.
     *
     * The throttle above is per instance, and FrankenPHP worker mode holds one instance per
     * worker. On a stale lease every worker in the pool reaches this point within the same
     * millisecond, and each would spawn.
     *
     * The lease row is the only state the workers share, and
     * {@see ProcessLeaseRepository::claim()} is an atomic UPDATE that one caller wins against
     * a stale heartbeat, so it is also the launch mutex. With $takenLease the claim is
     * {@see ProcessLeaseRepository::takeOver()} instead, a compare-and-swap on the row every
     * worker read, which one worker wins in the same way.
     *
     * The supervisor's claim records this server's own pid, which is alive, so a worker
     * reading the lease between the claim and the child's adoption stands down.
     *
     * The claim is held across the spawn and handed to the child through
     * {@see BackgroundLauncher::LEASE_TOKEN_ENV}. The child claims under it and wins on the
     * `instance_token = :token` branch at once, while any other worker reads a fresh
     * heartbeat and stands down. Releasing the claim when the spawn returned left a hole of
     * 163 ms on a production server on 2026-08-24, and a request landing inside it launched a
     * second runner. Each spawn could leak a descriptor into a process that never exits, and
     * {@see ProcessUtils::shellWithFdCleanup()} closes the inherited ones before the runner
     * starts.
     *
     * The lease is never released here, and the child owns it from the moment it starts
     * renewing. {@see RunnerLaunchRecord} keeps which process the claim launched, so a later
     * check replaces a child that ended before it took the lease over, as
     * {@see answerForAStart()} says.
     *
     * A takeover from a live runner leaves that runner running. One whose server has ended
     * finds it gone before its next duty and exits, and one that names no server finds the
     * lease lost at its next renewal. Such a takeover logs its reason at info.
     *
     * @param int $failedStarts How many launches in a row before this one ended while they started.
     * @param ?RunnerLaunch $failedLaunch The last of them, whose reason the log names.
     * @return Result<null>
     */
    private function launchUnderClaim(?ProcessLeaseStatus $takenLease, ?string $liveHolderReason = null, int $failedStarts = 0, ?RunnerLaunch $failedLaunch = null): Result
    {
        $token = 'supervisor-' . bin2hex(random_bytes(8));
        $pid = getmypid() !== false ? getmypid() : 0;
        $host = gethostname() !== false ? gethostname() : 'unknown';
        $server = ($this->currentServer ?? ServerProcess::current(...))();

        $claim = (
            $takenLease === null
            ? $this->leaseRepository->claim(LeaseRole::Background, $token, $pid, $host, SettingsRegistry::BACKGROUND_STALE_SECONDS, $server)
            : $this->leaseRepository->takeOver(LeaseRole::Background, $takenLease, $token, $pid, $host, $server)
        )->log($this->resultHandler, __METHOD__);
        if ($claim->isFailure()) {
            return Result::databaseFailure('Could not claim the lease to launch: ' . $claim->getMessage())->withCategory(LogCategory::forClass(self::class));
        }
        if (!$claim->getValue()) {
            return Result::success('Another worker is launching the runner.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        if ($liveHolderReason !== null) {
            // Info, because it names a runner that keeps running after its lease is taken,
            // which nothing but its own next pass ends.
            $this->logger->info($liveHolderReason, LogCategory::forClass(self::class));
        } elseif ($failedLaunch !== null) {
            $this->reportFailedStart($failedLaunch, $failedStarts);
        } else {
            $this->logger->debug(
                $takenLease === null
                    ? 'Background-runner lease is stale — launching a runner process.'
                    : sprintf('Background-runner lease holder pid %d is not running — launching a runner process.', $takenLease->holderPid),
                LogCategory::forClass(self::class),
            );
        }

        $launch = new RunnerLaunch(
            leaseToken  : $token,
            launcherPid : $pid,
            pid         : 0,
            startMark   : '',
            startedClock: $this->monotonicClock->now(),
            startedAt   : time(),
            failedStarts: $failedStarts,
            logOffset   : $this->launchRecord->logSize(),
        );
        // Written before the spawn too, so no check reads the launch before this one meanwhile.
        $this->launchRecord->write($launch);
        $spawned = $this->launcher->launch($token, $server, $liveHolderReason !== null);
        if ($spawned->isFailure()) {
            $this->launchRecord->write($launch->withOutcome(0, '', $spawned->getMessage()));

            // The first failure of a row of them is the one Events row, and the next ones go to the log.
            return Result::commandFailure($spawned->getMessage(), $failedStarts === 0 ? $spawned->getLogLevel() : LogLevel::Verbose)
                ->withCategory($spawned->getCategory() ?? LogCategory::forClass(self::class))
                ->log($this->resultHandler, __METHOD__);
        }
        $runnerPid = $spawned->getValue();
        $startMark = $runnerPid > 0 ? ($this->startMarkOf ?? ProcessUtils::startMarkBySpawning(...))($runnerPid) : null;
        $this->launchRecord->write($launch->withOutcome($runnerPid, $startMark ?? '', ''));

        return Result::success($spawned->getMessage(), $spawned->getLogLevel())
            ->withCategory($spawned->getCategory() ?? LogCategory::forClass(self::class))
            ->log($this->resultHandler, __METHOD__);
    }

    /**
     * Says that a runner ended while it started. The second time in a row is a warning, which is
     * the one Events row about it. A single time may be a machine that was short of memory for a
     * moment, and every later time says the same thing again, so those go to the log alone.
     */
    private function reportFailedStart(RunnerLaunch $failed, int $failedStarts): void
    {
        $reason = $this->launchRecord->reasonFor($failed);
        if ($failedStarts === self::FAILED_STARTS_UNTIL_WARNING && $failed->spawnError === '') {
            $this->logger->warning(
                'The background runner stops each time it starts, so no schedule runs, no connection is checked, and no folder is watched. Tabularr starts it again after a longer wait each time, up to '
                . DurationFormatter::words(SettingsRegistry::BACKGROUND_UNRESPONSIVE_SECONDS) . '. '
                . ($reason === ''
                    ? 'The runner wrote no reason to its log.'
                    : 'The runner wrote: ' . $reason),
                LogCategory::forClass(self::class),
            );

            return;
        }
        $this->logger->verbose(sprintf(
            'The background runner%s ended while it started, %s in a row, so a new one starts now.%s',
            $failed->pid > 0 ? ', pid ' . $failed->pid . ',' : '',
            CountFormatter::withNoun($failedStarts, 'time', 'times'),
            $reason === '' ? '' : ' The runner wrote: ' . $reason,
        ), LogCategory::forClass(self::class));
    }
}
