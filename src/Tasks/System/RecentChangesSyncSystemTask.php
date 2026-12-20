<?php

declare(strict_types=1);

namespace App\Tasks\System;

use App\Config\SettingsRegistry;
use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\ResultHandler;
use App\Library\RecentChanges\RecentChangesOutcome;
use App\Library\RecentChanges\RecentChangesSync;
use App\Scheduling\ScheduleRepository;
use App\Scheduling\ScheduleSeeder;
use App\Tasks\Contracts\ReadsConnections;
use App\Tasks\Execution\Context\TaskExecutionContext;
use App\Tasks\Execution\Contracts\ExecutableTask;
use App\Tasks\Execution\Models\SystemTaskCount;
use App\Tasks\Execution\Models\SystemTaskOutcome;
use App\Tasks\Execution\Models\TaskOutcome;
use App\Tasks\Execution\Support\TaskOptionApplier;
use App\Tasks\Execution\Support\TaskProgressReporter;
use App\Tasks\Execution\TaskDeadline;
use App\Tasks\Execution\TaskRunOptions;
use Override;

/**
 * Delegates Get Recent Changes from Managers and Servers to {@see RecentChangesSync}, and says what it found.
 *
 * The run asks its time limit and Stop before each connection and before it reads titles
 * again, and puts each step on its row at once and how far the step has come at the
 * reporter's spacing. A run that stops fails, so the worker names the time
 * limit, or records the Stop, as it ends the run, and the scans waiting behind it start.
 */
#[ReadsConnections(through: [\App\Library\RecentChanges\RecentChangesSync::class])]
final class RecentChangesSyncSystemTask implements ExecutableTask
{
    public function __construct(
        private readonly RecentChangesSync $sync,
        private readonly TaskDeadline $deadline,
        private readonly TaskRunOptions $taskRunOptions,
        private readonly TaskOptionApplier $optionApplier,
        private readonly ResultHandler $resultHandler,
        private readonly ScheduleRepository $schedules,
    ) {}

    /** @return Result<null> */
    #[Override]
    public function validate(TaskExecutionContext $context): Result
    {
        return Result::success();
    }

    /** @return Result<TaskOutcome|null> */
    #[Override]
    public function execute(TaskExecutionContext $context, TaskProgressReporter $reporter): Result
    {
        $applied = $this->optionApplier->apply([], $context->getConfig())->log($this->resultHandler, __METHOD__);
        if ($applied->isFailure()) {
            return $applied;
        }
        // A run the connection monitor starts for a connection owed a read reads that connection alone.
        $only = trim(Cast::toString($this->taskRunOptions->get('only_connection', SettingsRegistry::SYSTEM_RECENT_CHANGES_ONLY_CONNECTION)));
        $outcome = $this->sync->run(
            null,
            fn(): bool => !$this->deadline->runLimitReached() && !$this->deadline->stopAsked(),
            static function (string $line, bool $opensStep = false) use ($reporter): void {
                // A step's opening sentence goes out at once, because the step may then wait a
                // minute on its first page, and a dropped sentence leaves the line before it.
                if ($opensStep) {
                    $reporter->forceNextStageFlush();
                }
                $reporter->emit('running', 10, $line);
            },
            $only,
        );
        $outcome->scheduleOff = $this->scheduleIsOff();
        $closing = new SystemTaskOutcome($outcome->sentence(), $outcome->didWork() || $outcome->hasErrors(), $outcome->hasErrors(), count: self::countOf($outcome), onlyUnavailableConnections: $outcome->hasErrors() && $this->sync->namesOnlyUnavailable($outcome));
        $message = $closing->terminalMessage();
        if ($outcome->stopped) {
            return Result::runtimeFailure($message)->withCategory(LogCategory::forClass(self::class));
        }

        return Result::successWithObject(
            $closing,
            $message,
            $outcome->didWork() ? LogLevel::Verbose : LogLevel::Debug,
        );
    }

    /**
     * Whether the schedule of the task is off, so that no run comes after this one. A schedule that cannot
     * be read counts as on, which the line said before it read the schedule.
     */
    private function scheduleIsOff(): bool
    {
        $found = $this->schedules->getBySystemKey(ScheduleSeeder::RECENT_CHANGES)->log($this->resultHandler, __METHOD__);

        return $found->isSuccess() && !$found->getValue()->enabled;
    }

    /**
     * The run's count, which the results bar shows: the connections it checked, as "2 connections
     * checked", and where none had a change, "No changes needed" beside it, or null for a run that
     * read no connection. A server whose libraries were read once says so in
     * its own sentence, which "No changes needed" would contradict, so that run counts nothing.
     */
    public static function countOf(RecentChangesOutcome $outcome): ?SystemTaskCount
    {
        if ($outcome->connections === 0) {
            return null;
        }
        if ($outcome->changes > 0 || $outcome->librariesRead !== []) {
            return SystemTaskCount::all($outcome->connections, 'connection', 'connections', 'checked');
        }

        return new SystemTaskCount(0, $outcome->connections, 'connection', 'connections', 'changed');
    }
}
