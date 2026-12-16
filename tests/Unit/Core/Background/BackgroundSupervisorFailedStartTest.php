<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Background;

use App\Config\SettingsRegistry;
use App\Core\Background\BackgroundLauncher;
use App\Core\Background\BackgroundSupervisor;
use App\Core\Background\RunnerLaunchRecord;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Process\LeaseRole;
use App\Core\Process\ProcessLeaseRepository;
use App\Core\Process\ProcessLeaseStatus;
use App\Core\Process\ServerProcess;
use App\Core\Utils\ResultHandler;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Tests\Support\Clock\SettableMonotonicClock;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Covers a background runner that {@see BackgroundSupervisor} launched and that has not taken the
 * lease over: one that ended is launched again after a wait that grows, and one that still runs is
 * only slow to start and gets no second runner beside it.
 *
 * Each test drives one server through its checks with a lease kept in memory, so a launch, the
 * claim it holds, and the check after it meet as they do in the app.
 */
final class BackgroundSupervisorFailedStartTest extends TestCase
{
    use CreatesTemporaryDirectories;

    /** The pid of the web server, which is this process, as it is for a check made by a web worker. */
    private int $serverPid;

    private string $runtimeDir = '';
    private SettableMonotonicClock $clock;
    private SpyLogger $logger;
    private ProcessLeaseStatus $lease;

    /** Seconds the time of day has moved since the test began, beside the steady clock. */
    private int $heartbeatAge = 0;

    /** @var list<int> The pids launched, in order. */
    private array $launched = [];

    /** @var list<int> The pids that run. */
    private array $running = [];

    /** @var ?BackgroundSupervisor The supervisor of the one web worker that checks. */
    private ?BackgroundSupervisor $supervisor = null;

    /** @var ?\Closure(int): string Reads a pid's start mark, or null for one that never changes. */
    private ?\Closure $startMarkOf = null;

    /** @var ?\Closure(int): bool Probes a pid with a program, on a host where nothing else can. */
    private ?\Closure $bySpawning = null;

    /** Why the next launches start no process, or null when they start one. */
    private ?string $spawnError = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->serverPid = (int) getmypid();
        $this->running = [$this->serverPid];
        $this->runtimeDir = $this->createTemporaryDirectory('failed-start');
        $this->clock = new SettableMonotonicClock();
        $this->logger = new SpyLogger();
        $this->lease = new ProcessLeaseStatus('', 0, '', null);
    }

    /**
     * A runner whose file is broken ends before it takes the lease over, and the lease then names
     * the server, which runs. Until 2026-12-15 no other runner started for 30 minutes.
     */
    public function testARunnerThatEndsWhileItStartsIsReplacedAfterAMinute(): void
    {
        $this->check();
        self::assertCount(1, $this->launched);
        $this->endTheRunner();

        $this->passTime(SettingsRegistry::BACKGROUND_START_SECONDS - 1);
        $this->check();
        self::assertCount(1, $this->launched, 'It has its minute first.');

        $this->passTime(1);
        $this->check();
        self::assertCount(2, $this->launched);
        self::assertSame([], $this->logger->messagesAt(LogLevel::Warning), 'One bad start may be a machine short of memory for a moment.');
    }

    /** A large database on a slow disk, or one that Optimize Databases holds, keeps a start going for minutes. */
    public function testARunnerThatIsOnlySlowToStartGetsNoSecondRunner(): void
    {
        $this->check();
        for ($minute = 1; $minute < 30; $minute++) {
            $this->passTime(60);
            $this->check();
        }

        self::assertCount(1, $this->launched);
        self::assertCount(1, $this->logger->messagesAt(LogLevel::Info), 'The wait is said once.');
        self::assertStringContainsString('has been starting for 2 minutes and still runs, so no second runner starts', $this->logger->messagesAt(LogLevel::Info)[0]);
    }

    public function testARunnerThatHasBeenStartingForHalfAnHourIsReplaced(): void
    {
        $this->check();
        $this->passTime(SettingsRegistry::BACKGROUND_UNRESPONSIVE_SECONDS);
        $this->check();

        self::assertCount(2, $this->launched);
        self::assertStringContainsString('has been starting for 30 minutes and has not finished', $this->logger->messagesAt(LogLevel::Info)[0]);
    }

    /** The pid of a runner that ended can belong to another process by the next check. */
    public function testAnotherProcessWithTheRunnersPidIsNotTheRunner(): void
    {
        $this->check();
        $this->passTime(60);
        $this->startMarkOf = static fn(int $pid): string => 'started later';
        $this->check();

        self::assertCount(2, $this->launched);
    }

    /** Each start in a row that fails doubles the wait, up to half an hour, and one line is a warning. */
    public function testARunnerThatNeverStartsIsLaunchedAfterALongerWaitEachTimeAndWarnsOnce(): void
    {
        $launchedAt = [];
        for ($minute = 0; $minute <= 130; $minute++) {
            $before = count($this->launched);
            $this->check();
            if (count($this->launched) > $before) {
                $launchedAt[] = $minute;
                file_put_contents($this->runtimeDir . '/background-runner.log', "PHP Parse error:  syntax error, unexpected token \"<\" in /opt/app/src/Broken.php on line 3\nsecond line\n", FILE_APPEND);
                $this->endTheRunner();
            }
            $this->passTime(60);
        }

        self::assertSame([0, 1, 3, 7, 15, 31, 61, 91, 121], $launchedAt);
        self::assertSame([
            'The background runner stops each time it starts, so no schedule runs, no connection is checked, and no folder is watched. '
            . 'Tabularr starts it again after a longer wait each time, up to 30 minutes. '
            . 'The runner wrote: PHP Parse error:  syntax error, unexpected token "<" in /opt/app/src/Broken.php on line 3',
        ], $this->logger->messagesAt(LogLevel::Warning));
    }

    /** What an earlier runner wrote to the log says nothing about this one. */
    public function testTheReasonIsWhatThisRunnerWrote(): void
    {
        file_put_contents($this->runtimeDir . '/background-runner.log', "PHP Fatal error:  an old one\n");
        foreach ([0, 60, 120] as $wait) {
            $this->passTime($wait);
            $this->check();
            $this->endTheRunner();
        }

        self::assertStringEndsWith('The runner wrote no reason to its log.', $this->logger->messagesAt(LogLevel::Warning)[0] ?? '');
    }

    /** A runner that took the lease over and ended at its first pass, each time, is a start that fails too. */
    public function testARunnerThatEndsRightAfterItTookTheLeaseWaitsLongerEachTime(): void
    {
        $launchedAt = [];
        for ($minute = 0; $minute <= 8; $minute++) {
            $before = count($this->launched);
            $this->check();
            if (count($this->launched) > $before) {
                $launchedAt[] = $minute;
                $this->takeTheLeaseOver();
                $this->endTheRunner();
            }
            $this->passTime(60);
        }

        self::assertSame([0, 1, 3, 7], $launchedAt);
        self::assertCount(1, $this->logger->messagesAt(LogLevel::Warning));
    }

    /** A runner that had been running ends for a reason of its own, and the next one starts at once and counts from nothing. */
    public function testARunnerThatHadStartedIsReplacedAtOnce(): void
    {
        $this->check();
        $this->endTheRunner();
        $this->passTime(60);
        $this->check();
        $this->takeTheLeaseOver();
        $this->passTime(600);
        $this->renewTheLease();
        $this->endTheRunner();
        $this->check();
        self::assertCount(3, $this->launched);

        $this->endTheRunner();
        $this->passTime(60);
        $this->check();
        self::assertCount(4, $this->launched, 'The wait is a minute again.');
        self::assertSame([], $this->logger->messagesAt(LogLevel::Warning));
    }

    /** A healthy runner is never replaced, however long ago it was launched. */
    public function testARunnerThatTookTheLeaseOverStays(): void
    {
        $this->check();
        $this->takeTheLeaseOver();
        for ($i = 0; $i < 60; $i++) {
            $this->passTime(60);
            $this->renewTheLease();
            $this->check();
        }

        self::assertCount(1, $this->launched);
    }

    /** A launch that starts no process is tried again in the same way, and its first failure is its one Events row. */
    public function testALaunchThatStartsNoProcessIsTriedAgainAfterAWait(): void
    {
        $this->spawnError = 'Could not spawn detached process: fork failed';
        $levels = [];
        for ($minute = 0; $minute <= 3; $minute++) {
            $level = $this->check();
            if ($level !== null) {
                $levels[] = $level;
            }
            $this->passTime(60);
        }

        self::assertSame([LogLevel::Error, LogLevel::Verbose, LogLevel::Verbose], $levels);
        self::assertSame([], $this->logger->messagesAt(LogLevel::Warning));
    }

    /** A host that cannot probe the pid without starting a program asks one that can, once the runner had its minute. */
    public function testAHostThatCannotProbeAsksAProgram(): void
    {
        $asked = 0;
        $this->bySpawning = function (int $pid) use (&$asked): bool {
            $asked++;

            return in_array($pid, $this->running, true);
        };
        $this->check();
        $this->check();
        self::assertSame(0, $asked);

        $this->passTime(60);
        $this->check();
        self::assertCount(1, $this->launched, 'It still runs.');
        $this->endTheRunner();
        $this->check();
        self::assertCount(2, $this->launched);
    }

    /** A server that starts finds the launch of one that has ended and starts its own runner at once. */
    public function testALaunchOfAServerThatHasEndedHoldsNothing(): void
    {
        $this->check();
        $this->lease = new ProcessLeaseStatus($this->lease->instanceToken, 999_999, $this->lease->holderHost, $this->lease->heartbeatAt, new ServerProcess(999_999, ''));
        $this->check();

        self::assertCount(2, $this->launched);
    }

    /**
     * A record that says nothing about this launch, because it is cut off, is another launch's, or
     * was written before this machine started again, leaves the lease to judge by itself: no second
     * runner beside one that may still start, and a new one after the half hour a silent holder gets.
     */
    #[TestWith(['cut off'])]
    #[TestWith(['gone'])]
    #[TestWith(['another launch'])]
    #[TestWith(['before a restart'])]
    public function testARecordThatSaysNothingLeavesTheLeaseToJudge(string $state): void
    {
        $this->check();
        $this->endTheRunner();
        $file = $this->runtimeDir . '/runner-launch.json';
        $written = (string) file_get_contents($file);
        match ($state) {
            'cut off'        => file_put_contents($file, substr($written, 0, 40)),
            'another launch' => file_put_contents($file, str_replace($this->lease->instanceToken, 'other-token', $written)),
            'before a restart' => file_put_contents($file, (string) preg_replace('/"started_clock":[0-9.]+/', '"started_clock":9999999.0', $written)),
            default          => unlink($file),
        };

        $this->passTime(SettingsRegistry::BACKGROUND_UNRESPONSIVE_SECONDS - 60);
        $this->check();
        self::assertCount(1, $this->launched);

        $this->passTime(60);
        $this->check();
        self::assertCount(2, $this->launched);
        self::assertSame([], $this->logger->messagesAt(LogLevel::Warning));
    }

    /** A record takes the place of the last one whole, so a launch cut short leaves no file beside it. */
    public function testTheRecordIsWrittenWholeAndLeavesNothingBeside(): void
    {
        $this->check();
        $this->endTheRunner();
        $this->passTime(60);
        $this->check();

        self::assertSame(['runner-launch.json'], array_values(array_diff((array) scandir($this->runtimeDir), ['.', '..'])));
        self::assertNotNull(new RunnerLaunchRecord($this->runtimeDir . '/runner-launch.json')->read());
    }

    /**
     * One check by the web worker, forced, so the throttle between two checks plays no part. It
     * returns the level of the failure when the launch failed, and null otherwise.
     */
    private function check(): ?LogLevel
    {
        $this->supervisor ??= $this->supervisor();
        $result = $this->supervisor->ensureRunning(true)->log(self::createStub(ResultHandler::class), __METHOD__);

        return $result->isFailure() ? $result->getLogLevel() : null;
    }

    private function supervisor(): BackgroundSupervisor
    {
        $leases = self::createStub(ProcessLeaseRepository::class);
        $leases->method('read')->willReturnCallback(fn(): Result => Result::successWithObject($this->leaseNow()));
        $take = function (string $token, int $pid, string $host, ?ServerProcess $server): Result {
            $this->lease = new ProcessLeaseStatus($token, $pid, $host, gmdate('Y-m-d H:i:s'), $server);
            $this->heartbeatAge = 0;

            return Result::successWithBool(true);
        };
        $leases->method('claim')->willReturnCallback(static fn(LeaseRole $role, string $token, int $pid, string $host, int $stale, ?ServerProcess $server): Result => $take($token, $pid, $host, $server));
        $leases->method('takeOver')->willReturnCallback(static fn(LeaseRole $role, ProcessLeaseStatus $held, string $token, int $pid, string $host, ?ServerProcess $server): Result => $take($token, $pid, $host, $server));
        $launcher = self::createStub(BackgroundLauncher::class);
        $launcher->method('launch')->willReturnCallback(function (): Result {
            if ($this->spawnError !== null) {
                return Result::commandFailure($this->spawnError);
            }
            $pid = 7001 + count($this->launched);
            $this->launched[] = $pid;
            $this->running[] = $pid;

            return Result::successWithInt($pid, 'launched');
        });

        return new BackgroundSupervisor(
            $this->clock,
            $leases,
            $launcher,
            self::createStub(ResultHandler::class),
            $this->logger,
            fn(int $pid): ?bool => $this->bySpawning !== null && $pid !== $this->serverPid ? null : in_array($pid, $this->running, true),
            fn(int $pid): string => $this->startMarkOf === null ? 'mark of ' . $pid : ($this->startMarkOf)($pid),
            fn(): ServerProcess => new ServerProcess($this->serverPid, 'mark of ' . $this->serverPid),
            new RunnerLaunchRecord($this->runtimeDir . '/runner-launch.json', $this->runtimeDir . '/background-runner.log'),
            fn(int $pid): bool => $this->bySpawning !== null && ($this->bySpawning)($pid),
        );
    }

    /** The lease as it reads now. The launch record takes the time of day itself, so the lease's heartbeat moves back instead. */
    private function leaseNow(): ProcessLeaseStatus
    {
        $heartbeat = $this->lease->heartbeatAt === null ? null : gmdate('Y-m-d H:i:s', (int) strtotime($this->lease->heartbeatAt . ' UTC') - $this->heartbeatAge);

        return new ProcessLeaseStatus($this->lease->instanceToken, $this->lease->holderPid, $this->lease->holderHost, $heartbeat, $this->lease->server);
    }

    private function passTime(int $seconds): void
    {
        $this->clock->advance($seconds);
        $this->heartbeatAge += $seconds;
    }

    private function takeTheLeaseOver(): void
    {
        $this->lease = new ProcessLeaseStatus($this->lease->instanceToken, (int) end($this->launched), $this->lease->holderHost, gmdate('Y-m-d H:i:s'), $this->lease->server);
        $this->heartbeatAge = 0;
    }

    /** The runner checks in, at the time the steady clock says has passed since its launch. */
    private function renewTheLease(): void
    {
        $record = new RunnerLaunchRecord($this->runtimeDir . '/runner-launch.json', $this->runtimeDir . '/background-runner.log');
        $launch = $record->read();
        self::assertNotNull($launch);
        $this->lease = new ProcessLeaseStatus(
            $this->lease->instanceToken,
            $this->lease->holderPid,
            $this->lease->holderHost,
            gmdate('Y-m-d H:i:s', $launch->startedAt + (int) ($this->clock->now() - $launch->startedClock)),
            $this->lease->server,
        );
        $this->heartbeatAge = 0;
    }

    private function endTheRunner(): void
    {
        $this->running = array_values(array_diff($this->running, [(int) end($this->launched)]));
    }
}
