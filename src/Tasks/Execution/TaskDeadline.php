<?php

declare(strict_types=1);

namespace App\Tasks\Execution;

use App\Config\SettingsRegistry;
use App\Core\Logging\LogCategory;
use App\Core\Models\FileStop;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Models\RunStop;
use App\Core\Models\WorkStop;
use App\Core\Process\CommandDeadline;
use App\Core\Utils\DurationFormatter;
use App\Core\Utils\MonotonicClock;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Tasks\Execution\Models\SystemTaskOutcome;
use App\Tasks\Execution\Models\TimeLimit;
use App\Tasks\Jobs\TaskJobLifecycleRepository;
use Override;

/**
 * Owns the file and run clocks, reset at every task run boundary, and the question whether Stop
 * was asked for the run, because all three end a run between two files and the loops that ask
 * one ask the others at the same place.
 *
 * Stop also ends the worker with a signal where the platform has one, and that signal can come
 * late or not at all: a run that the worker took after another, a signal lost at a restart, or
 * a platform that has none. {@see stopAsked()} is what stops the run then.
 *
 * The deadline stored on the job for {@see JobDeadlineDuty} is never earlier than the true one,
 * because the duty kills the worker past it. A file deadline is stored with
 * {@see SettingsRegistry::TASK_DEADLINE_PUBLISH_HEADROOM_SECONDS} of headroom, so the files
 * that start within that window need no write. A write per file would cost a finder task more
 * than its own work.
 */
class TaskDeadline implements CommandDeadline
{
    private ?float $runStart = null;
    private ?float $fileStart = null;
    private int $runLimit = 0;
    private int $fileLimit = 0;
    private bool $systemRun = false;
    private bool $runLimitApplied = false;
    /** @var \Closure(?int, ?string): bool|null */
    private ?\Closure $persist = null;
    /** The stored deadline as a reading of the clock, null when none is stored. */
    private ?int $publishedAt = null;
    private ?string $publishedReason = null;
    /** Whether the stored deadline is a file deadline earlier than the run's own. */
    private bool $publishedEarlyFileDeadline = false;
    /** The seconds between two reads of the job's Stop request, so a run of many small files reads it seldom. */
    private const float STOP_READ_INTERVAL_SECONDS = 1.0;
    /** @var \Closure(): bool|null Reads whether the bound job's row holds a Stop request. */
    private ?\Closure $readStop = null;
    private ?float $stopReadAt = null;
    private bool $stopAsked = false;

    public function __construct(private readonly MonotonicClock $clock) {}

    /** Binds persistence to the worker's current job. */
    public function bindJob(int $jobId, TaskJobLifecycleRepository $repository, ResultHandler $handler): void
    {
        $this->readsStopOf($jobId, $repository, $handler);
        $this->persist = static function (?int $at, ?string $reason) use ($jobId, $repository, $handler): bool {
            return $repository->updateDeadline($jobId, $at, $reason)->log($handler, __METHOD__)->isSuccess();
        };
    }

    /**
     * Binds only the read of the job's Stop request, for a run a person started in a console,
     * which reads Cancel between two groups as a worker's run does. It stores no deadline on the
     * job, because the duty that ends a worker past its deadline is for a task worker.
     */
    public function readsStopOf(int $jobId, TaskJobLifecycleRepository $repository, ResultHandler $handler): void
    {
        $this->releaseJob();
        $this->readStop = static function () use ($jobId, $repository, $handler): bool {
            $asked = $repository->isCancelRequested($jobId)->log($handler, __METHOD__);

            return $asked->isSuccess() && $asked->getValue() === true;
        };
    }

    /**
     * Whether Stop was asked for the bound job. The job's row is read at most once in
     * {@see STOP_READ_INTERVAL_SECONDS}, and a Stop that was read stays until the job is
     * released. A run with no job, and a row that cannot be read, are never a Stop.
     *
     * @phpstan-impure Another process stores the request.
     */
    public function stopAsked(): bool
    {
        if ($this->stopAsked || $this->readStop === null) {
            return $this->stopAsked;
        }
        $now = $this->clock->now();
        if ($this->stopReadAt !== null && $now - $this->stopReadAt < self::STOP_READ_INTERVAL_SECONDS) {
            return false;
        }
        $this->stopReadAt = $now;
        $this->stopAsked = ($this->readStop)();

        return $this->stopAsked;
    }

    /**
     * Whether the run already read a Stop through {@see stopAsked()}, without reading the job's row
     * again, so a Stop pressed after the run reached its last file is no stop of the run.
     */
    public function stopWasRead(): bool
    {
        return $this->stopAsked;
    }

    /** Clears the deadline and its job binding before the next job. */
    public function releaseJob(): void
    {
        $this->endRun();
        $this->persist = null;
        $this->readStop = null;
        $this->stopReadAt = null;
        $this->stopAsked = false;
        $this->publishedAt = null;
        $this->publishedReason = null;
        $this->publishedEarlyFileDeadline = false;
    }

    /** Starts a batch run whose command budget applies only inside files. */
    public function beginBatchRun(int $runLimitSeconds, int $fileLimitSeconds): void
    {
        $this->endRun();
        $this->runStart = $this->clock->now();
        $this->runLimit = max(0, $runLimitSeconds);
        $this->fileLimit = max(0, $fileLimitSeconds);
        $this->publish($this->runDeadlineAt(), TimeLimit::PerRun, false);
    }

    /** Starts a system run whose command budget applies throughout execution. */
    public function beginSystemRun(int $runLimitSeconds): void
    {
        $this->beginBatchRun($runLimitSeconds, 0);
        $this->systemRun = true;
    }

    public function beginFile(): void
    {
        $this->fileStart = $this->clock->now();
        $fileAt = $this->fileLimit > 0 ? $this->clockNow() + $this->fileLimit : null;
        $runAt = $this->runDeadlineAt();
        if ($fileAt === null || ($runAt !== null && $runAt <= $fileAt)) {
            return;
        }

        // The stored value may run up to the headroom past the true deadline, never before it.
        $stale = $this->publishedAt === null
            || $this->publishedAt < $fileAt
            || $this->publishedAt > $fileAt + SettingsRegistry::TASK_DEADLINE_PUBLISH_HEADROOM_SECONDS;
        if ($stale) {
            $at = $fileAt + SettingsRegistry::TASK_DEADLINE_PUBLISH_HEADROOM_SECONDS;
            $early = $runAt === null || $at < $runAt;
            $this->publish($early ? $at : $runAt, TimeLimit::PerFile, $early);
        }
    }

    /**
     * Ends the file clock. The stored file deadline stays while it is at least the headroom
     * away, which covers the short engine work before the next file.
     */
    public function endFile(): void
    {
        $this->fileStart = null;
        if ($this->publishedEarlyFileDeadline
            && $this->publishedAt < $this->clockNow() + SettingsRegistry::TASK_DEADLINE_PUBLISH_HEADROOM_SECONDS) {
            $this->publish($this->runDeadlineAt(), TimeLimit::PerRun, false);
        }
    }

    /**
     * Withdraws a stored file deadline after a batch of several files, because the engine
     * work that follows such a batch grows with its size.
     */
    public function endBatch(int $fileCount): void
    {
        if ($fileCount > 1 && $this->publishedEarlyFileDeadline) {
            $this->publish($this->runDeadlineAt(), TimeLimit::PerRun, false);
        }
    }

    /** Clears all state before the worker's next job. */
    public function endRun(): void
    {
        $this->runStart = null;
        $this->fileStart = null;
        $this->runLimit = 0;
        $this->fileLimit = 0;
        $this->systemRun = false;
        $this->runLimitApplied = false;
        $this->publish(null, TimeLimit::PerRun, false);
    }

    #[Override]
    public function secondsLeft(): ?float
    {
        if (!$this->systemRun && $this->fileStart === null) {
            return null;
        }

        $runLeft = $this->runSecondsLeft();
        $fileLeft = $this->fileSecondsLeft();
        if ($runLeft === null) {
            return $fileLeft;
        }
        return $fileLeft === null ? $runLeft : min($runLeft, $fileLeft);
    }

    /** The run wins a tie, as {@see reachedLimit()} has it. */
    #[Override]
    public function nextStop(): ?WorkStop
    {
        if ($this->secondsLeft() === null) {
            return null;
        }
        $runEndsAt = $this->runStart !== null && $this->runLimit > 0 ? $this->runStart + $this->runLimit : INF;
        $fileEndsAt = $this->fileStart !== null && $this->fileLimit > 0 ? $this->fileStart + $this->fileLimit : INF;

        return $runEndsAt <= $fileEndsAt ? RunStop::TimeLimit : FileStop::TimeLimit;
    }

    /**
     * What stops the work in hand now, or null while it may go on: a Stop a person pressed, or a
     * time limit that has passed. A read that asks this between two pieces gives its failure the answer.
     *
     * @phpstan-impure Another process stores a Stop, and elapsed time changes between reads.
     */
    public function stopNow(): ?WorkStop
    {
        if ($this->stopAsked()) {
            return RunStop::Stop;
        }

        return match ($this->reachedLimit()) {
            TimeLimit::PerRun => RunStop::TimeLimit,
            TimeLimit::PerFile => FileStop::TimeLimit,
            null => null,
        };
    }

    /** The run budget also bounds the engine's delay between files. */
    public function runSecondsLeft(): ?float
    {
        return $this->runStart !== null && $this->runLimit > 0
            ? max(0.0, $this->runLimit - ($this->clock->now() - $this->runStart))
            : null;
    }

    /** @phpstan-impure Elapsed time changes between reads. */
    public function fileLimitReached(): bool
    {
        return $this->fileSecondsLeft() === 0.0;
    }

    /** @phpstan-impure Elapsed time changes between reads. */
    public function runLimitReached(): bool
    {
        return $this->runSecondsLeft() === 0.0;
    }

    /** Identifies the earlier deadline, with the run winning a tie. */
    public function reachedLimit(): ?TimeLimit
    {
        if ($this->runLimitReached()) {
            if (!$this->fileLimitReached()
                || $this->runStart + $this->runLimit <= $this->fileStart + $this->fileLimit) {
                return TimeLimit::PerRun;
            }
        }
        return $this->fileLimitReached() ? TimeLimit::PerFile : null;
    }

    /**
     * Records that the run limit stopped or skipped a file. A run whose clock passed while no
     * file was left to stop still completes.
     */
    public function markRunLimitApplied(): void
    {
        $this->runLimitApplied = true;
    }

    public function runLimitApplied(): bool
    {
        return $this->runLimitApplied;
    }

    /**
     * The failure a system task returns at a step boundary once its run limit has passed,
     * or null while time is left.
     *
     * @phpstan-impure Elapsed time changes between reads.
     * @return Result<null>|null
     */
    public function runLimitFailure(): ?Result
    {
        if (!$this->runLimitReached()) {
            return null;
        }
        return Result::runtimeFailure($this->stopReason(TimeLimit::PerRun))->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The end of a system task's run that reached its Time Limit Per Run, for a task whose next run
     * goes on from the place this one reached, or null while time is left. The run ends as Canceled
     * with a line that says what it did and that the next run goes on, such as "Rebuild File Added
     * Dates stopped at its time limit of 30 minutes after the File Added date of 153,110 files
     * changed, and the next run goes on from there.", because nothing it did is lost. A task whose
     * next run starts over ends with {@see runLimitFailure()} instead.
     *
     * @param string $taskLabel The task's name, as Run Task shows it.
     * @param string $after What the run did, after "after", such as "it saved 12 posters", or ''
     *     for a line that says nothing of it.
     * @param string $more Sentences that follow the line, such as what the run did that `$after`
     *     cannot say, or ''.
     * @phpstan-impure Elapsed time changes between reads.
     * @return Result<SystemTaskOutcome>|null
     */
    public function runLimitStop(string $taskLabel, string $after = '', string $more = ''): ?Result
    {
        if (!$this->runLimitReached()) {
            return null;
        }
        $line = trim(self::runLimitLine($taskLabel, $this->runLimit, $after) . ' ' . $more);
        $outcome = new SystemTaskOutcome($line, stoppedAtTimeLimit: true);

        return Result::successWithObject($outcome, $outcome->terminalMessage(), LogLevel::Info)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The line of a run its time limit of `$seconds` stopped, whose next run goes on from there,
     * with what it did after "after" when `$after` says it.
     */
    public static function runLimitLine(string $taskLabel, int $seconds, string $after = ''): string
    {
        return NameMark::fromStars('*' . $taskLabel . '*') . ' stopped at its time limit of ' . DurationFormatter::words($seconds)
            . ($after === '' ? '' : ' after ' . $after) . ', and the next run goes on from there.';
    }

    /** The same stop sentence is used by files, system tasks and the backstop. */
    public function stopReason(TimeLimit $limit): string
    {
        $seconds = $limit === TimeLimit::PerRun ? $this->runLimit : $this->fileLimit;
        $scope = $limit === TimeLimit::PerRun ? 'run' : 'file';
        return 'Stopped after ' . DurationFormatter::words($seconds) . ', the time limit per ' . $scope . '.';
    }

    public function fileLimitSeconds(): int
    {
        return $this->fileLimit;
    }

    public function runLimitSeconds(): int
    {
        return $this->runLimit;
    }

    private function fileSecondsLeft(): ?float
    {
        return $this->fileStart !== null && $this->fileLimit > 0
            ? max(0.0, $this->fileLimit - ($this->clock->now() - $this->fileStart))
            : null;
    }

    /**
     * The clock in whole seconds, rounded up so a stored deadline is never earlier than the true
     * one. Every process reads the same clock, and no change of the time of day moves it.
     */
    private function clockNow(): int
    {
        return (int) ceil($this->clock->now());
    }

    /** The run deadline as a reading of the clock. */
    private function runDeadlineAt(): ?int
    {
        return $this->runStart !== null && $this->runLimit > 0 ? (int) ceil($this->runStart + $this->runLimit) : null;
    }

    /** Stores the deadline and the reason the backstop reports, skipping an unchanged pair. */
    private function publish(?int $at, TimeLimit $scope, bool $earlyFileDeadline): void
    {
        $reason = $at === null ? null : $this->stopReason($scope);
        if ($this->persist === null || ($at === $this->publishedAt && $reason === $this->publishedReason)) {
            return;
        }
        if (($this->persist)($at, $reason)) {
            $this->publishedAt = $at;
            $this->publishedReason = $reason;
            $this->publishedEarlyFileDeadline = $earlyFileDeadline;
        }
    }
}
