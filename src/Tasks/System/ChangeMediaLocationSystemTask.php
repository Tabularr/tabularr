<?php

declare(strict_types=1);

namespace App\Tasks\System;

use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Library\Libraries\Location\MediaLocationMove;
use App\Library\Libraries\Location\MediaLocationMover;
use App\Tasks\Execution\Context\TaskExecutionContext;
use App\Tasks\Execution\Contracts\ExecutableTask;
use App\Tasks\Execution\Models\SystemTaskCount;
use App\Tasks\Execution\Models\SystemTaskOutcome;
use App\Tasks\Execution\Models\TaskOutcome;
use App\Tasks\Execution\Support\TaskProgressReporter;
use Override;

/**
 * Moves every stored path from the `old_prefix` option to the `new_prefix` option through
 * {@see MediaLocationMover}, within the library the `library_id` option names, or every
 * library when it is 0. It is a task so the move waits for running work, holds back
 * every other task until it commits, and leaves a row on the Tasks page saying what moved.
 */
class ChangeMediaLocationSystemTask implements ExecutableTask
{
    public function __construct(
        private readonly MediaLocationMover $mover,
        private readonly LoggerInterface    $logger,
    ) {}

    /** @return Result<null> */
    #[Override]
    public function validate(TaskExecutionContext $context): Result
    {
        $moveResult = $this->moveFrom($context);
        if ($moveResult->isFailure()) {
            return $moveResult;
        }

        return Result::success('Input validated.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /** @return Result<TaskOutcome|null> */
    #[Override]
    public function execute(TaskExecutionContext $context, TaskProgressReporter $reporter): Result
    {
        $this->logger->debug('execute: jobId=' . $context->getJobId(), LogCategory::forClass(self::class));
        $moveResult = $this->moveFrom($context);
        if ($moveResult->isFailure()) {
            return $moveResult;
        }
        $move = $moveResult->getValue();

        $reporter->emit('running', 10, sprintf('Checking %s before the stored paths change to it.', $move->newPrefix), null, 'info');
        $result = $this->mover->move($move, $context->getJobId());
        if ($result->isFailure()) {
            return Result::runtimeFailure(ReaderMessage::of($result))->withCause($result)->withCategory(LogCategory::forClass(self::class));
        }

        $report = $result->getValue();
        $files = $report['rows']['media_files.file_path'] ?? 0;
        // The paths changed are the run's count, which the results bar shows.
        $outcome = new SystemTaskOutcome(
            sprintf('The location is now %s instead of %s.', $move->newPrefix, $move->oldPrefix),
            count: SystemTaskCount::all($files, 'stored path', 'stored paths', 'changed'),
        );

        return Result::successWithObject($outcome, $outcome->terminalMessage(), LogLevel::Info)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /** @return Result<MediaLocationMove> */
    private function moveFrom(TaskExecutionContext $context): Result
    {
        $config = $context->getConfig();

        return MediaLocationMove::fromInput(
            Cast::toString($config['old_prefix'] ?? ''),
            Cast::toString($config['new_prefix'] ?? ''),
            Cast::toInt($config['library_id'] ?? 0),
        );
    }
}
