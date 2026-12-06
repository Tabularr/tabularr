<?php

declare(strict_types=1);

namespace App\Tasks\System;

use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\CountFormatter;
use App\Library\Identity\ChangedRows;
use App\MediaServer\Sync\MediaServerOwedReadRunner;
use App\Tasks\Execution\Context\TaskExecutionContext;
use App\Tasks\Execution\Contracts\ExecutableTask;
use App\Tasks\Execution\Models\SystemTaskOutcome;
use App\Tasks\Execution\Models\TaskOutcome;
use App\Tasks\Execution\Support\TaskProgressReporter;
use Override;

/** Delegates pending media-server reads to their scoped runner. */
final class FinishMediaServerReadsSystemTask implements ExecutableTask
{
    public function __construct(
        private readonly MediaServerOwedReadRunner $runner,
        private readonly ChangedRowsAnnouncer $announcer,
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
        $changes = new ChangedRows();
        $titles = $this->runner->run($changes);
        $this->announcer->announce($context->getJobId(), $changes);
        $message = $titles === 0 ? 'No media server has a title left to read.'
            : sprintf('Finished the reads the media servers had left: %s.', CountFormatter::withNoun($titles, 'title', 'titles'));

        return Result::successWithObject(new SystemTaskOutcome($message, $titles > 0), $message, $titles > 0 ? LogLevel::Verbose : LogLevel::Debug);
    }
}
