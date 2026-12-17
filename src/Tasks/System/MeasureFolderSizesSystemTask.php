<?php

declare(strict_types=1);

namespace App\Tasks\System;

use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Tasks\Execution\Context\TaskExecutionContext;
use App\Tasks\Execution\Contracts\ExecutableTask;
use App\Tasks\Execution\Models\SystemTaskCount;
use App\Tasks\Execution\Models\SystemTaskOutcome;
use App\Tasks\Execution\Models\TaskOutcome;
use App\Tasks\Execution\Support\TaskProgressReporter;
use App\Tasks\Housekeeping\DirectorySizeMeter;
use App\Tasks\Housekeeping\TrashRootWait;
use Override;

/**
 * Re-measure the app's data directories, and nothing else.
 *
 * {@see \App\Tasks\Housekeeping\DirectorySizeMeter} normally runs as the last step of
 * Clean Up Tabularr Data, which is why the numbers on Settings, Status and the trash size
 * warning are only ever as fresh as that schedule. That is the right default, because
 * walking a trash directory the size of a library is not something to do on a page
 * render, but it leaves one gap. A user who has just emptied their trash, or just raised
 * the warning threshold, has no way to ask for another look short of running the whole
 * cleanup, every step of which deletes files.
 *
 * This task exists to be that button. It reads the filesystem and writes one report file.
 * It deletes nothing, and it is deliberately not scheduled, because Clean Up Tabularr Data already
 * measures on its own cadence and a second recurring walk of the same trees would be
 * duplicated input and output for nothing.
 *
 * It is a task rather than a controller call for the ordinary reason. The walk is
 * unbounded, so it belongs in the queue where it can take as long as it takes and be
 * watched, rather than in a request that would hold a worker for minutes.
 */
class MeasureFolderSizesSystemTask implements ExecutableTask
{
    public function __construct(
        private readonly DirectorySizeMeter $directorySizeMeter,
        private readonly LoggerInterface    $logger,
        private readonly TrashRootWait      $trashRootWait,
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
        $this->logger->debug('execute: jobId=' . $context->getJobId(), LogCategory::forClass(self::class));
        $reporter->emit('running', 5, 'Measuring the data folders.', null, 'info');
        $this->trashRootWait->await(static function (string $line) use ($reporter): void {
            $reporter->emit('running', 5, $line, null, 'info');
        });

        $result = $this->directorySizeMeter->run();
        if ($result->isFailure()) {
            $reporter->emit('failed', 100, FailedRunLine::of('Measuring the data folders', 'no folder size was updated', 'Measure Folder Sizes', $result), null, 'error');
            return Result::runtimeFailure(ReaderMessage::of($result))->withCause($result)->withCategory(LogCategory::forClass(self::class));
        }

        $measured = Cast::toInt($result->getValue());
        // The folders measured are the run's count, which the results bar shows, so the line says
        // nothing more. This measures only. It refreshes a number on a settings page and changes
        // nothing, so a scheduled run has nothing to tell an event history.
        $outcome = new SystemTaskOutcome('', false, count: SystemTaskCount::all($measured, 'data folder', 'data folders', 'measured'));

        return Result::successWithObject($outcome, $outcome->terminalMessage(), LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }
}
