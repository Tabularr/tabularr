<?php

declare(strict_types=1);

namespace App\Tasks\System;

use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\NameMark;
use App\Library\Statistics\FileAddedDatesOwed;
use App\Tasks\Execution\Context\TaskExecutionContext;
use App\Tasks\Execution\Contracts\ExecutableTask;
use App\Tasks\Execution\Models\SystemTaskCount;
use App\Tasks\Execution\Models\SystemTaskOutcome;
use App\Tasks\Execution\Models\TaskOutcome;
use App\Tasks\Execution\Support\TaskProgressReporter;
use App\Tasks\Execution\TaskDeadline;
use Override;

/**
 * Gives the files of each media server connection that was turned on or off, or deleted, their
 * File Added date again from the media servers in use, through {@see FileAddedDatesOwed}, which
 * dates a range of file IDs at a time and keeps its place in the owed work ledger.
 *
 * A save that turns a connection on or off, deletes it, marks it missing, or brings it back
 * queues the run through {@see RebuildFileAddedDatesLauncher}, and so do a restore and a settings
 * import. {@see ConnectionUseOwedDuty} starts it when no save did, as after an update that found
 * a server already off, or after a run that Stop, a restart, or its time limit ended, and that
 * run goes on from the place the last one reached.
 *
 * It is queued before Rebuild Title Metadata over the waiting titles, and the two tasks conflict,
 * so the merge starts when the files are dated, as it did when one run did both. The save then
 * spawns one worker, because the merge's launch only queues it, and the dating's worker starts the
 * merge as it ends. A title's own date is right from the moment of the save.
 */
class RebuildFileAddedDatesSystemTask implements ExecutableTask
{
    public function __construct(
        private readonly FileAddedDatesOwed $fileDates,
        private readonly TaskDeadline $deadline,
    ) {}

    /** @return Result<null> */
    #[Override]
    public function validate(TaskExecutionContext $context): Result
    {
        return Result::success('Input validated.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /** @return Result<TaskOutcome|null> */
    #[Override]
    public function execute(TaskExecutionContext $context, TaskProgressReporter $reporter): Result
    {
        $owed = $this->fileDates->anyOwed();
        if ($owed->isFailure()) {
            return $this->failed($reporter, $owed);
        }
        if (!$owed->getValue()) {
            $message = 'No file was waiting for its File Added date, so none changed.';

            $outcome = new SystemTaskOutcome($message, false, count: SystemTaskCount::all(0, NameMark::fromStars('*File Added* date'), NameMark::fromStars('*File Added* dates'), 'changed'));

            return Result::successWithObject($outcome, $outcome->terminalMessage(), LogLevel::Debug)
                ->withCategory(LogCategory::forClass(self::class));
        }

        $reporter->emit('running', 1, 'Giving the files of the media servers turned on or off their File Added date again.', null, 'info');
        $stopped = '';
        $dated = $this->fileDates->repay(function (int $files, float $done) use ($reporter, &$stopped): bool {
            $reporter->emit('running', max(1, min(99, (int) floor(100 * $done))), sprintf(
                'The File Added date of %s changed so far.',
                CountFormatter::withNoun($files, 'file', 'files'),
            ), null, 'info');
            if ($reporter->isCancelRequested()) {
                $stopped = 'canceled';
            } elseif ($this->deadline->runLimitFailure() !== null) {
                $stopped = 'limit';
            }

            return $stopped === '';
        });
        if ($dated->isFailure()) {
            return $this->failed($reporter, $dated);
        }
        $files = CountFormatter::withNoun($dated->getValue(), 'file', 'files');
        if ($stopped === 'limit') {
            $limit = $this->deadline->runLimitStop('Rebuild File Added Dates', $dated->getValue() > 0 ? 'the File Added date of ' . $files . ' changed' : '');
            if ($limit !== null) {
                return $limit;
            }
        }
        if ($stopped === 'canceled') {
            $reporter->emit('canceled', 100, sprintf(NameMark::fromStars('*Rebuild File Added Dates* was stopped after the File Added date of %s changed, and the next run goes on from there.'), $files), null, 'info');

            return Result::noOp('Canceled by user.', LogLevel::Info)->withCategory(LogCategory::forClass(self::class));
        }
        // The dates changed are the run's count, which the results bar shows.
        $message = $dated->getValue() > 0 ? '' : 'Every file of the media servers turned on or off kept its File Added date.';
        $outcome = new SystemTaskOutcome($message, $dated->getValue() > 0, count: SystemTaskCount::all($dated->getValue(), NameMark::fromStars('*File Added* date'), NameMark::fromStars('*File Added* dates'), 'changed'));

        return Result::successWithObject($outcome, $outcome->terminalMessage(), $dated->getValue() > 0 ? LogLevel::Info : LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Ends a run that could not read or write the dates. The files it passed keep their new date, and
     * the next run goes on from the place it reached.
     *
     * @param Result<mixed> $failure
     * @return Result<never>
     */
    private function failed(TaskProgressReporter $reporter, Result $failure): Result
    {
        $reporter->emit('failed', 0, FailedRunLine::of(
            'Giving files their File Added date again',
            'the files it did not reach keep the date they had until the next run',
            'Rebuild File Added Dates',
            $failure,
        ), null, 'error');

        return Result::databaseFailure($failure->getMessage())->withCategory(LogCategory::forClass(self::class))->withCause($failure);
    }
}
