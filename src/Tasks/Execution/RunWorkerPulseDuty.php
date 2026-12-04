<?php

declare(strict_types=1);

namespace App\Tasks\Execution;

use App\Config\SettingsRegistry;
use App\Core\Background\BackgroundDuty;
use App\Core\Logging\LiveLogSink;
use App\Core\Models\Result;
use App\Core\Process\ProcessIdentity;
use App\Core\Process\ProcessPresence;
use App\Core\Utils\DbClock;
use App\Core\Utils\MonotonicClock;
use App\Core\Utils\ProcessUtils;
use App\Core\Utils\ResultHandler;
use App\Realtime\Mercure\Events\TaskWorkerEvent;
use App\Realtime\Mercure\MercurePublisher;
use App\Tasks\Execution\Support\ClosingRunUpdate;
use App\Tasks\Jobs\RunWorkerPulse;
use App\Tasks\Jobs\TaskJobRepository;
use Override;

/**
 * Tells an open Task Dashboard, every {@see SettingsRegistry::RUN_WORKER_PULSE_SECONDS},
 * whether each running run's worker is still working, so a card whose line has not changed
 * for a while can say that its run still works or that it may be stuck.
 *
 * It runs in the background runner, because a worker that is stopped, killed, or waiting on
 * something that never answers cannot say so itself, and the Task Dashboard asks the server
 * nothing while it is open. The answer for each run comes from its stored worker, read with
 * {@see ProcessIdentity::presence()} and, on Linux, whether it is stopped, and from the later of two times: when the run last
 * wrote its row, and when a process of the run last logged a line, at any level, which
 * {@see LiveLogSink::activeFile()} keeps. {@see RunWorkerPulse} turns them into the state the
 * card shows. A pulse changes no row, and the hub drops it when no page listens.
 *
 * Each pass also gives one closing progress event, with the state its row ended in, through
 * {@see ClosingRunUpdate}, to every run that ended since the pass before it and to every run
 * the last pass pulsed that has ended since. The reaper that ends a run whose worker is gone
 * publishes one itself, and a run its worker ended has had its own, so this one is for an
 * update the hub did not take or the page missed, and a second one changes nothing, as a
 * reconnecting page replays the last one too. A run shorter than one pass is never pulsed, so
 * without the runs that ended since the last pass its card would stay at Running.
 */
final class RunWorkerPulseDuty implements BackgroundDuty
{
    /** The most runs one pass closes, the newest first, so a pass after a long pause stays short. */
    private const int MOST_CLOSED_PER_PASS = 500;

    private ?float $lastTick = null;

    /** @var list<int> the runs the last pass pulsed */
    private array $pulsed = [];

    /** When the last pass began, as a naive-UTC time, or null before the first. */
    private ?string $lastPassAt = null;

    /** @var list<int> the runs the last pass closed, which a run that ended in the second of that pass would otherwise get again */
    private array $closed = [];

    /**
     * @param ?\Closure(ProcessIdentity): ProcessPresence $presenceOf Reads a worker's process, for a test.
     * @param ?\Closure(): int $now The time now in seconds since the epoch, for a test.
     * @param ?\Closure(int): bool $stoppedOf Whether a pid's process is stopped, for a test.
     */
    public function __construct(
        private readonly TaskJobRepository $jobs,
        private readonly LiveLogSink $liveLog,
        private readonly MercurePublisher $publisher,
        private readonly ClosingRunUpdate $closingUpdates,
        private readonly MonotonicClock $clock,
        private readonly ResultHandler $handler,
        private readonly ?\Closure $presenceOf = null,
        private readonly ?\Closure $now = null,
        private readonly ?\Closure $stoppedOf = null,
    ) {}

    #[Override]
    public function name(): string
    {
        return 'run-worker-pulse';
    }

    #[Override]
    public function secondsUntilNextTick(): int
    {
        return $this->lastTick === null ? 0
            : max(0, (int) ceil(SettingsRegistry::RUN_WORKER_PULSE_SECONDS - ($this->clock->now() - $this->lastTick)));
    }

    /** @return Result<null> */
    #[Override]
    public function tick(): Result
    {
        if ($this->secondsUntilNextTick() > 0) {
            return Result::noOp();
        }
        $this->lastTick = $this->clock->now();

        $started = $this->jobs->startedRunWorkers()->log($this->handler, __METHOD__);
        if ($started->isFailure()) {
            return $started;
        }
        $now = $this->now !== null ? ($this->now)() : time();
        $presenceOf = $this->presenceOf ?? static fn(ProcessIdentity $worker): ProcessPresence => $worker->presence();
        $stoppedOf = $this->stoppedOf ?? ProcessUtils::isStopped(...);
        $pulsed = [];
        foreach ($started->getValue() as $run) {
            $pulsed[] = $run->jobId;
            $presence = $presenceOf($run->worker);
            $stopped = $presence === ProcessPresence::Running && $stoppedOf($run->worker->pid);
            $pulse = RunWorkerPulse::read($run->jobId, $presence, $this->lastActiveAt($run->jobId, $run->updatedAt), $now, $stopped);
            $this->publisher->publishTaskWorker(TaskWorkerEvent::make($pulse->jobId, $pulse->state, $pulse->quietSeconds))
                ->log($this->handler, __METHOD__);
        }
        $closing = array_values(array_unique([...array_diff($this->pulsed, $pulsed), ...$this->endedSinceLastPass($now)]));
        foreach (array_diff($closing, $this->closed) as $jobId) {
            $this->closingUpdates->publish($jobId);
        }
        $this->pulsed = $pulsed;
        $this->closed = $closing;
        $this->lastPassAt = DbClock::fromTimestamp($now);

        return Result::success();
    }

    /**
     * The runs that ended since the last pass began. The first pass looks back one pulse, so a
     * run that ended while the background runner started is closed too.
     *
     * @return list<int>
     */
    private function endedSinceLastPass(int $now): array
    {
        $since = $this->lastPassAt ?? DbClock::fromTimestamp($now - SettingsRegistry::RUN_WORKER_PULSE_SECONDS);
        $ended = $this->jobs->runsEndedSince($since, self::MOST_CLOSED_PER_PASS)->log($this->handler, __METHOD__);

        return $ended->isSuccess() ? $ended->getValue() : [];
    }

    #[Override]
    public function shutdown(): void {}

    /** The later of when the run last wrote its row and when a process of it last logged a line, or 0 when neither can be read. */
    private function lastActiveAt(int $jobId, string $updatedAt): int
    {
        $file = $this->liveLog->activeFile($jobId);
        clearstatcache(true, $file);
        $logged = @filemtime($file);

        return max($updatedAt !== '' ? (DbClock::parse($updatedAt) ?? 0) : 0, $logged === false ? 0 : $logged);
    }
}
