<?php

declare(strict_types=1);

namespace App\Core\Background;

use App\Config\SettingsRegistry;
use App\Core\AppVersion;
use App\Core\Cache\VersionedCache;
use App\Core\Database\PendingSchemaMigration;
use App\Core\Database\ReplaceableDatabase;
use App\Core\Diagnostics\AppMemoryProbe;
use App\Core\Diagnostics\ProcessSupervisionReader;
use App\Core\Events\EventFlusher;
use App\Core\Events\EventRecorder;
use App\Core\Events\EventType;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\Result;
use App\Core\Process\LeaseRole;
use App\Core\Process\ProcessLeaseRepository;
use App\Core\Process\ServerProcess;
use App\Core\Utils\DbClock;
use App\Core\Utils\MonotonicClock;
use App\Core\Utils\ProcessUtils;
use App\Core\Utils\ResultHandler;
use Throwable;

/**
 * The app's one always-on background process. It holds the leader lease, paces the loop, and
 * runs each {@see BackgroundDuty} in turn.
 *
 * The duties share a process because a resident one costs memory whether or not it has work.
 * On 2026-08-22 an idle background process measured about 28 MB of private memory on Linux,
 * plus about 60 MB of frankenphp text it shares with the server, and about 68 MB on Windows.
 * Most duties here do a few database reads per tick and hand the work to a short-lived task
 * worker. A duty that does its work here, such as {@see \App\Tasks\System\MediaInfoDerivationDuty},
 * keeps each tick short and the memory a tick holds small, because a tick that raises what the
 * process holds past the memory cap below starts a new runner after every pass, and each duty
 * waits its first look again in the new one. Every duty needs the same scaffolding: a leader lease with
 * acquire retries, memory and uptime recycle caps, a `VersionedCache::beginRequest()` per
 * iteration, and a `reopenIfReplaced()` so a restore does not leave the loop writing into
 * the inode it replaced.
 *
 * A duty never ends the process. A duty with nothing to do, such as watching on a non-Linux
 * host or with no `inotify_enabled` path, goes dormant and names a backoff while the host
 * keeps ticking the others. Exiting would take its neighbors down with it.
 *
 * A duty is also wrapped against `Throwable`. That is the outermost frame of a daemon rather
 * than general exception handling, since errors in this app are {@see Result} values. An
 * escaping throwable becomes a logged failure and the loop continues.
 *
 * Exactly one runner runs at a time, enforced by the leader lease, and a process that loses
 * the lease exits. Its lifetime is bounded: it spawns a successor and exits when memory or
 * uptime crosses a cap, so no leak survives a generation, and when a duty asks for it through
 * {@see DutyThatRecyclesTheRunner}. Queue resume and the web tier's idle-memory release ride the
 * scheduling duty's tick, in {@see \App\Scheduling\SchedulingDuty}, and the runner gives its own
 * memory back through the last duty of a pass, {@see \App\Scheduling\RunnerMemoryReleaseDuty},
 * once it has been idle, which asks for the recycle when the runner holds noticeably more than
 * when it started.
 *
 * A duty runs only while this runner provably holds the lease. Before each duty the host
 * checks the runtime attachment, and renews the lease after a replacement or once
 * LEASE_RENEW_SECONDS have passed since it last did, so a runner that was held past
 * BACKGROUND_STALE_SECONDS, and may have been replaced, finds out before it fires anything
 * and exits. That holds whatever a duty does. No duty waits on a library
 * folder in this process, so in practice the lease stays fresh and no second runner starts.
 *
 * A runner belongs to the web server that launched it, named by {@see ServerProcess} in its
 * environment. Each pass first checks that server, and a runner whose server has ended
 * releases the lease and exits before its next duty, so it never outlives the server that
 * started it on a host where nothing else stops it.
 *
 * No duty runs while a package replaces the program or a database is compacted, which
 * {@see WorkPause} answers before each pass.
 */
class BackgroundRunner
{
    private const int LEASE_STALE_SECONDS = SettingsRegistry::BACKGROUND_STALE_SECONDS;

    /** Acquire-phase retries, which let a spawned successor wait out a predecessor's final release. */
    private const int ACQUIRE_ATTEMPTS = 4;
    private const int ACQUIRE_SLEEP_SECONDS = 2;

    /** How often the lease is renewed, at three times the headroom under BACKGROUND_STALE_SECONDS. */
    private const int LEASE_RENEW_SECONDS = 30;

    /**
     * The longest the host sleeps between passes.
     *
     * It is also how quickly a dormant duty notices that its preconditions changed, so a
     * library path gaining `inotify_enabled` starts being watched within this long.
     */
    private const int MAX_SLEEP_SECONDS = 30;

    /**
     * The planned-recycle caps, whichever is reached first: about 24 h of uptime, and a memory
     * ceiling. The memory ceiling is also held to three quarters of the PHP memory limit, see
     * {@see recycleAtBytes()}.
     */
    private const int MAX_UPTIME_SECONDS = 86400;
    private const int MAX_MEMORY_BYTES = 128 * 1024 * 1024;

    /** @var list<BackgroundDuty> */
    private readonly array $duties;

    /** When this runner last renewed its lease, by {@see now()}. */
    private float $leaseConfirmedAt = 0.0;

    /** When this runner last renewed its lease by the wall clock, which the others judge the heartbeat by. */
    private ?int $leaseConfirmedAtWall = null;

    /** @var \Closure(): int */
    private readonly \Closure $wallClock;

    /** @var \Closure(): int */
    private readonly \Closure $memoryBytes;

    /** @var \Closure(): ?int */
    private readonly \Closure $memoryLimitBytes;

    /** The web server this runner belongs to, or null when it was started by none. */
    private ?ServerProcess $server = null;

    /**
     * Whether the database was reopened since its schema was last compared with this build's.
     * A restore of a backup from an older version is the one thing that puts an older schema
     * in front of a running process, so nothing else asks.
     */
    private bool $schemaUnchecked = false;

    /** Whether the wait for the migration of a restored database has been logged. */
    private bool $migrationWaitNoted = false;

    /** Why the last pass waited, so the wait is logged once. */
    private ?WorkPauseReason $pauseNoted = null;

    /** Whether the last pass ran no duty, because it waited or could not prove the lease. */
    private bool $heldBack = false;

    /** When the server was last probed by starting a program, by {@see now()}. */
    private float $serverProbedBySpawningAt = -INF;

    /** @var \Closure(int): ?bool */
    private readonly \Closure $processIsAlive;

    /** @var \Closure(int): ?bool */
    private readonly \Closure $processIsAliveBySpawning;

    /** @var \Closure(int): ?string */
    private readonly \Closure $startMarkOf;

    /** @var \Closure(int): ?string */
    private readonly \Closure $startMarkBySpawning;

    /**
     * @param list<BackgroundDuty> $duties Ticked in the order given, every pass.
     * @param MonotonicClock $monotonicClock Measures lease renewal spacing and the process lifetime.
     * @param ?\Closure(): int $memoryBytes The memory the process holds, measured against the
     *        recycle cap. A test passes its own, because a test process that ran other suites
     *        first already holds more than the cap.
     * @param ?\Closure(int): ?bool $processIsAlive Probes the server's pid without starting a
     *        program, {@see ProcessUtils::isAliveWithoutSpawning()} by default.
     * @param ?\Closure(int): ?bool $processIsAliveBySpawning Answers when that probe cannot,
     *        {@see ProcessUtils::isAlive()} by default.
     * @param ?\Closure(int): ?string $startMarkOf {@see ProcessUtils::startMarkOf()} by default.
     * @param ?\Closure(int): ?string $startMarkBySpawning Reads the mark where that cannot,
     *        {@see ProcessUtils::startMarkBySpawning()} by default.
     * @param ?\Closure(): int $wallClock The time of day in seconds, `time()` by default.
     * @param ?\Closure(): ?int $memoryLimitBytes The PHP memory limit the process runs under,
     *        or null when it has none, read from `memory_limit` by default.
     * @param ?RunnerStartupWait $startupWait Records the runner's first start in this launch, which
     *        the startup wait counts from, once the lease is held. Null records nothing.
     * @param ?WorkPause $workPause Whether Tabularr starts no work now, which a pass waits for.
     */
    public function __construct(
        private readonly MonotonicClock $monotonicClock,
        private readonly ProcessLeaseRepository   $leaseRepository,
        private readonly BackgroundLauncher       $launcher,
        private readonly ProcessSupervisionReader $supervisionReader,
        private readonly VersionedCache           $cache,
        private readonly ReplaceableDatabase      $replaceableDatabase,
        private readonly PendingSchemaMigration   $pendingSchemaMigration,
        private readonly ResultHandler            $resultHandler,
        private readonly LoggerInterface          $logger,
        array                                     $duties,
        private readonly EventFlusher          $eventFlusher,
        private readonly EventRecorder         $eventRecorder,
        ?\Closure                              $memoryBytes = null,
        ?\Closure                              $processIsAlive = null,
        ?\Closure                              $processIsAliveBySpawning = null,
        ?\Closure                              $startMarkOf = null,
        ?\Closure                              $startMarkBySpawning = null,
        ?\Closure                              $wallClock = null,
        ?\Closure                              $memoryLimitBytes = null,
        private readonly ?RunnerStartupWait    $startupWait = null,
        private readonly ?WorkPause            $workPause = null,
    ) {
        $this->duties = $duties;
        $this->memoryBytes = $memoryBytes ?? static fn(): int => memory_get_usage(true);
        $this->processIsAlive = $processIsAlive ?? ProcessUtils::isAliveWithoutSpawning(...);
        $this->processIsAliveBySpawning = $processIsAliveBySpawning ?? ProcessUtils::isAlive(...);
        $this->startMarkOf = $startMarkOf ?? ProcessUtils::startMarkOf(...);
        $this->startMarkBySpawning = $startMarkBySpawning ?? ProcessUtils::startMarkBySpawning(...);
        $this->wallClock = $wallClock ?? static fn(): int => time();
        $this->memoryLimitBytes = $memoryLimitBytes ?? static fn(): ?int => AppMemoryProbe::parseMemoryLimit((string) ini_get('memory_limit'));
    }

    /** Runs until the lease is lost or a planned recycle, and returns the process exit code. */
    public function run(): int
    {
        $token = $this->resolveLeaseToken();
        $pid = getmypid() !== false ? getmypid() : 0;
        $host = gethostname() !== false ? gethostname() : 'unknown';
        // The mark is read now, while the server that just spawned this process still runs.
        $this->server = ServerProcess::fromEnvironment()?->withStartMarkRead($this->processIsAlive, $this->startMarkBySpawning);

        if (!$this->acquireLease($token, $pid, $host)) {
            $this->logger->debug('Another background runner holds the lease — exiting.', LogCategory::forClass(self::class));
            return 0;
        }

        // The process inherits the cgroup of whoever spawned it and never leaves it, so one
        // started from an interactive session, by hand or by a recycle descended from one,
        // sits in ssh.service and survives a restart of the app. It goes on serving the
        // deployment with the code it started with. Recording the owning unit next to the
        // pid makes that answerable from the log.
        $unit = $this->supervisionReader->owningUnit();
        $this->logger->debug(sprintf(
            'Leader acquired (version=%s commit=%s token=…%s pid=%d host=%s unit=%s server=%s duties=%s).',
            // Which build holds the lease. The process can outlive the deployment that
            // started it, and only a build identity says what code it is running.
            AppVersion::display(),
            AppVersion::commit(),
            // The tail rather than the head. A token handed over by the supervisor is
            // prefixed `supervisor-`, so its first 8 characters are the same on every
            // launch and tell two generations apart.
            substr($token, -8),
            $pid,
            $host,
            $unit,
            $this->server === null ? 'none' : (string) $this->server->pid,
            implode(',', array_map(static fn(BackgroundDuty $d): string => $d->name(), $this->duties)),
        ), LogCategory::forClass(self::class));

        // The startup wait counts from the first runner of the launch, so a successor keeps it.
        $waitEnds = $this->startupWait?->begin();
        if ($waitEnds !== null) {
            $this->logger->debug(sprintf(
                'The tasks Tabularr starts by itself wait until %s UTC, %d seconds after the background runner first started.',
                DbClock::fromTimestamp($waitEnds),
                SettingsRegistry::TASK_AFTER_STARTUP_DELAY_SECONDS,
            ), LogCategory::forClass(self::class));
        }

        // The one always-on process announcing itself. Its counterpart in the web bootstrap
        // covers the request side, so a restart of the whole installation is visible in the
        // event history.
        $this->eventRecorder->record(EventType::AppStarted, 'Background service started.');

        // Warning rather than info, because this startup fact has to survive a deployment
        // running at minimum_log_level=info. The process is otherwise indistinguishable
        // from a healthy one for as long as it lives.
        if ($this->supervisionReader->isInteractiveSession()) {
            $this->logger->warning(sprintf(
                'Started from a login session (unit=%s), not the Tabularr service. '
                . 'Restarting Tabularr cannot stop this process, and every recycle inherits the same '
                . 'session, so it keeps serving deployed code that never updates. Kill it '
                . '(pkill -f bin/background-runner.php) and let Tabularr relaunch one; never hand-start it.',
                $unit,
            ), LogCategory::forClass(self::class));
        }

        return $this->loop($token, $pid, $host);
    }

    /**
     * The token this generation holds the lease under, removed from the environment as it is
     * read.
     *
     * The supervisor claims the lease before it spawns this process and keeps that claim
     * across the spawn, so a second worker checking the lease during the boot sees a fresh
     * heartbeat and stands down. Claiming under the same token turns the first claim() into
     * the `instance_token = :token` branch, which wins at once instead of waiting the lease
     * out. A supervisor that released its claim when the spawn returned left a hole of
     * 163 ms on a production server, and a request landing inside it launched a second runner.
     *
     * The token is read once and then removed, because everything this process spawns
     * inherits its environment: the successor in {@see recycle()}, and every task worker.
     * Leaving it set would hand this token to the successor, which would claim on the
     * `instance_token = :token` branch and win while this process is still alive, and the
     * release() here a moment later would match that token and wipe the claim the successor
     * relies on. The next web request would read an unheld lease, call it stale, and spawn a
     * duplicate. A fresh token per generation keeps the recycle orderly, because the
     * successor waits out the final release through its acquire retries.
     */
    private function resolveLeaseToken(): string
    {
        $handedToken = getenv(BackgroundLauncher::LEASE_TOKEN_ENV);
        putenv(BackgroundLauncher::LEASE_TOKEN_ENV);

        return is_string($handedToken) && $handedToken !== '' ? $handedToken : bin2hex(random_bytes(16));
    }

    /**
     * Acquires the leader lease, retrying briefly so a just-spawned successor waits out a
     * predecessor's final release rather than exiting on the first miss.
     */
    private function acquireLease(string $token, int $pid, string $host): bool
    {
        for ($attempt = 1; $attempt <= self::ACQUIRE_ATTEMPTS; $attempt++) {
            $this->replaceableDatabase->reopenIfReplaced();
            if ($this->replaceableDatabase->runtimeAttachmentFailed()) {
                return false;
            }
            $claim = $this->leaseRepository->claim(LeaseRole::Background, $token, $pid, $host, self::LEASE_STALE_SECONDS, $this->server)
                ->log($this->resultHandler, __METHOD__);
            if ($claim->isSuccess() && $claim->getValue()) {
                return true;
            }
            if ($attempt < self::ACQUIRE_ATTEMPTS) {
                sleep(self::ACQUIRE_SLEEP_SECONDS);
            }
        }

        return false;
    }

    /** The main loop. It runs passes until one ends the process, sleeping between them. */
    private function loop(string $token, int $pid, string $host): int
    {
        $startedAt = $this->now();
        $this->leaseConfirmedAt = $startedAt;
        $this->leaseConfirmedAtWall = ($this->wallClock)();

        while (true) {
            $exitCode = $this->pass($token, $pid, $host, $startedAt);
            if ($exitCode !== null) {
                return $exitCode;
            }

            $sleepFor = $this->sleepSeconds();
            if ($sleepFor > 0) {
                sleep($sleepFor);
            }
        }
    }

    /**
     * One pass: every duty in turn while the lease holds, then the event flush and the
     * recycle caps. It returns the exit code when the process ends, and null to go on.
     */
    private function pass(#[\SensitiveParameter] string $token, int $pid, string $host, float $startedAt): ?int
    {
        $this->cache->beginRequest();
        // A restore can have replaced the database file since the last pass. This process
        // is detached and long-lived, so without the reopen it works against the inode the
        // restore left behind until it recycles. The call is safe between passes and never
        // made inside a duty.
        if ($this->replaceableDatabase->reopenIfReplaced()) {
            $this->leaseConfirmedAt = -INF;
            $this->schemaUnchecked = true;
        }
        $this->heldBack = false;

        $server = $this->server;
        if ($server !== null && $this->serverHasEnded($server)) {
            $this->logger->info(sprintf(
                'The server this background runner belongs to, pid %d, has stopped. The runner exits so the next server starts its own.',
                $server->pid,
            ), LogCategory::forClass(self::class));
            $this->shutdownDuties();
            $this->leaseRepository->release(LeaseRole::Background, $token)->log($this->resultHandler, __METHOD__);

            return 0;
        }

        if ($this->waitsForMigration()) {
            return null;
        }
        $pause = $this->pauseReason();
        if ($pause !== null) {
            // The renewal writes to the main database, which a compaction lets nobody do. The
            // supervisor starts no second runner while it lasts, so the lease may go stale.
            if ($pause !== WorkPauseReason::DatabaseCompaction && $this->confirmLease($token, $pid, $host) === false) {
                $this->logger->debug('Lease lost to another runner — exiting.', LogCategory::forClass(self::class));
                $this->shutdownDuties();

                return 0;
            }
            $this->heldBack = true;

            return null;
        }

        foreach ($this->duties as $duty) {
            $lease = $this->confirmLease($token, $pid, $host);
            if ($lease === false) {
                $this->logger->debug('Lease lost to another runner — exiting.', LogCategory::forClass(self::class));
                $this->shutdownDuties();

                return 0;
            }
            if ($lease === null) {
                $this->heldBack = true;
                break;
            }
            $this->tickGuarded($duty);
        }
        // Events stay buffered while the database is closed or runtime.db is not attached.
        if (!$this->replaceableDatabase->runtimeAttachmentFailed()) {
            $this->eventFlusher->flush();
        }

        if (($this->memoryBytes)() >= $this->recycleAtBytes()) {
            $this->logger->verbose('Memory cap reached — recycling.', LogCategory::forClass(self::class));
            return $this->recycle($token);
        }
        if (($this->now() - $startedAt) >= self::MAX_UPTIME_SECONDS) {
            $this->logger->verbose('Uptime cap reached — recycling.', LogCategory::forClass(self::class));
            return $this->recycle($token);
        }
        $asked = $this->recycleAskedByADuty();
        if ($asked !== null) {
            $this->logger->verbose(sprintf('%s — recycling.', $asked), LogCategory::forClass(self::class));
            return $this->recycle($token);
        }

        return null;
    }

    /**
     * Why this runner does no work now, or null when it may work. While a package replaces the
     * program, a duty could load half of each version, and while a database is compacted, its
     * writes would wait and then fail. The due schedules and everything else a duty would do wait
     * with it, and the first pass afterwards does them.
     */
    private function pauseReason(): ?WorkPauseReason
    {
        $reason = $this->workPause?->reason();
        if ($reason !== null && $reason !== $this->pauseNoted) {
            $this->logger->info($reason->runnerLine(), LogCategory::forClass(self::class));
        }
        $this->pauseNoted = $reason;

        return $reason;
    }

    /**
     * The reason the first duty that asks gives for a recycle after this pass, or null when none
     * asks. A pass held back before the end ran none of the later duties, so a duty asks only in
     * a pass that ran it.
     */
    private function recycleAskedByADuty(): ?string
    {
        foreach ($this->duties as $duty) {
            if ($duty instanceof DutyThatRecyclesTheRunner) {
                $reason = $duty->recycleReason();
                if ($reason !== null) {
                    return $reason;
                }
            }
        }

        return null;
    }

    /**
     * Whether the database a restore put in place is still at an older schema, which holds every
     * duty back until the migration runner has updated it.
     *
     * The claim of the lease and the duties run statements written for today's tables. Against
     * the tables of an older version they fail or, worse, succeed, so a schedule would start a
     * task on a database that is being rebuilt under it. The schema is compared only after a
     * reopen, so an ordinary pass asks nothing. The lease may go stale during a long migration,
     * and the runner the migration starts when it ends then takes it, which ends this one at
     * its next renewal.
     */
    private function waitsForMigration(): bool
    {
        if (!$this->schemaUnchecked) {
            return false;
        }
        if (!$this->pendingSchemaMigration->isPending()) {
            $this->schemaUnchecked = false;
            $this->migrationWaitNoted = false;

            return false;
        }
        if (!$this->migrationWaitNoted) {
            $this->migrationWaitNoted = true;
            $this->logger->info(
                'The restored database is being updated to the current schema, so background work waits until that has finished.',
                LogCategory::forClass(self::class),
            );
        }
        $this->heldBack = true;

        return true;
    }

    /**
     * Whether this runner holds the lease: true when it does, false when another runner has
     * taken it, and null when it cannot tell.
     *
     * The lease is renewed once LEASE_RENEW_SECONDS have passed since the last renewal. A
     * younger renewal answers without asking, because nobody can claim a lease renewed that
     * recently. A renewal the database refuses answers true while the last one is inside the
     * stale window and null after it, which holds the duties back until one goes through.
     *
     * Both clocks count. The steady clock leaves out a machine's sleep on Linux and macOS, and a
     * paused virtual machine's clocks stand still, while the others judge the heartbeat by the
     * wall clock, which a wake or a time sync moves on. So a runner that slept renews before its
     * next duty, and one replaced meanwhile finds out and exits.
     */
    private function confirmLease(#[\SensitiveParameter] string $token, int $pid, string $host): ?bool
    {
        if ($this->replaceableDatabase->reopenIfReplaced()) {
            $this->leaseConfirmedAt = -INF;
            $this->schemaUnchecked = true;
        }
        // A restore can land between two duties, and the rest of the pass then waits as a whole one does.
        if ($this->waitsForMigration()) {
            return null;
        }
        if ($this->replaceableDatabase->runtimeAttachmentFailed()) {
            return null;
        }
        $now = $this->now();
        $since = $this->sinceLeaseConfirmed($now);
        if ($since < self::LEASE_RENEW_SECONDS) {
            return true;
        }

        $renew = $this->leaseRepository->claim(LeaseRole::Background, $token, $pid, $host, self::LEASE_STALE_SECONDS, $this->server)
            ->log($this->resultHandler, __METHOD__);
        if ($renew->isFailure()) {
            return $since < self::LEASE_STALE_SECONDS ? true : null;
        }
        if (!$renew->getValue()) {
            return false;
        }
        $this->leaseConfirmedAt = $now;
        $this->leaseConfirmedAtWall = ($this->wallClock)();

        return true;
    }

    /**
     * The seconds since the last renewal, by whichever clock has moved further. A wall clock
     * set back counts as a renewal long ago.
     */
    private function sinceLeaseConfirmed(float $now): float
    {
        $byWall = $this->leaseConfirmedAtWall === null ? 0 : ($this->wallClock)() - $this->leaseConfirmedAtWall;

        return max($now - $this->leaseConfirmedAt, $byWall < 0 ? INF : (float) $byWall);
    }

    private function now(): float
    {
        return $this->monotonicClock->now();
    }

    /**
     * Whether the server this runner belongs to has ended, false while it runs or when no
     * probe can tell.
     *
     * The probes that start no program run every pass. A host where they cannot answer asks
     * the probes that do at most once per LEASE_RENEW_SECONDS: Windows without FFI asks
     * `tasklist`, which costs about 700 ms a call, and macOS asks `ps` for the start.
     */
    private function serverHasEnded(ServerProcess $server): bool
    {
        $ended = $server->hasEnded($this->processIsAlive, $this->startMarkOf);
        if ($ended !== null) {
            return $ended;
        }
        $now = $this->now();
        if (($now - $this->serverProbedBySpawningAt) < self::LEASE_RENEW_SECONDS) {
            return false;
        }
        $this->serverProbedBySpawningAt = $now;

        return $server->hasEnded($this->processIsAliveBySpawning, $this->startMarkBySpawning) === true;
    }

    /**
     * Ticks one duty, absorbing both a failure Result and an escaping throwable.
     *
     * It is a supervision boundary rather than general exception handling, as the class
     * docblock says. A duty that dies does not take its neighbor with it, and the loop does
     * not stop. The failure is logged and the next pass tries again.
     */
    private function tickGuarded(BackgroundDuty $duty): void
    {
        try {
            $duty->tick()->log($this->resultHandler, __METHOD__ . ':' . $duty->name());
        } catch (Throwable $throwable) {
            Result::runtimeFailure(sprintf(
                'Duty "%s" threw %s: %s',
                LogText::name($duty->name()),
                $throwable::class,
                $throwable->getMessage(),
            ))->withCategory(LogCategory::forClass(self::class))->log($this->resultHandler, __METHOD__);
        }
    }

    /**
     * How long to sleep before the next pass. It is the soonest any duty wants to run,
     * clamped so a duty can neither spin the loop nor stall the lease renewal.
     */
    private function sleepSeconds(): int
    {
        $soonest = self::MAX_SLEEP_SECONDS;
        foreach ($this->duties as $duty) {
            $soonest = min($soonest, max(0, $duty->secondsUntilNextTick()));
        }

        // A pass that ran no duty leaves each of them asking for a pass at once, and the loop
        // would turn as fast as the database refuses, logging every refusal.
        return $this->heldBack ? max(1, $soonest) : $soonest;
    }

    /**
     * The memory at which the runner recycles: {@see MAX_MEMORY_BYTES}, or three quarters of the
     * PHP memory limit when that is lower. The runner runs under PHP's default limit of 128 MB,
     * and a cap at the limit never fired, because PHP stops a process at its limit before the
     * pass ends, so the runner died without spawning its successor where it should have
     * recycled. It is compared with PHP's heap alone on every system, because that is what the
     * limit governs. The memory of the whole process is larger, 97 to 102 MB beside a heap of 75
     * to 77 MB on a Mac, so a cap measured against it would recycle a healthy runner at every pass.
     */
    private function recycleAtBytes(): int
    {
        $limit = ($this->memoryLimitBytes)();

        return $limit === null ? self::MAX_MEMORY_BYTES : min(self::MAX_MEMORY_BYTES, intdiv($limit * 3, 4));
    }

    /** Spawns a successor of the same server, releases the lease, and exits cleanly. */
    private function recycle(string $token): int
    {
        $this->shutdownDuties();
        $this->launcher->launch(null, $this->server)->log($this->resultHandler, __METHOD__);
        $this->leaseRepository->release(LeaseRole::Background, $token)->log($this->resultHandler, __METHOD__);

        return 0;
    }

    private function shutdownDuties(): void
    {
        foreach ($this->duties as $duty) {
            try {
                $duty->shutdown();
            } catch (Throwable $throwable) {
                Result::runtimeFailure(sprintf(
                    'Duty "%s" threw while shutting down: %s',
                    LogText::name($duty->name()),
                    $throwable->getMessage(),
                ))->withCategory(LogCategory::forClass(self::class))->log($this->resultHandler, __METHOD__);
            }
        }
    }
}
