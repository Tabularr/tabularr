<?php

declare(strict_types=1);

namespace App\Tasks\System;

use App\Config\Cli\RunOptions;
use App\Config\SettingsRegistry;
use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\DbClock;
use App\Core\Utils\ResultHandler;
use App\Library\Identity\MovedTitleFold;
use App\Tasks\Execution\Context\TaskExecutionContext;
use App\Tasks\Execution\Contracts\ExecutableTask;
use App\Tasks\Execution\Models\SystemTaskOutcome;
use App\Tasks\Execution\Models\TaskOutcome;
use App\Tasks\Execution\Support\TaskOptionApplier;
use App\Tasks\Execution\Support\TaskProgressReporter;
use App\Tasks\Execution\TaskHandler;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Execution\TaskRunOptions;
use Override;

/**
 * Keep as One Title for one pair on Metadata Matches' Moved Titles view: folds the pair through
 * {@see MovedTitleFold} and queues a Scan & Update of the folder.
 *
 * It runs as a job that conflicts with every scan-family task, because a scan holds the id of
 * each title folder it resolved for its whole run, and a fold during it removes a title the
 * scan still places files on. See docs/MEDIA_IDENTITY.md "A title copied then deleted is
 * offered as a pair".
 */
final class KeepAsOneTitleSystemTask implements ExecutableTask
{
    public function __construct(
        private readonly MovedTitleFold $fold,
        private readonly TaskHandler $taskHandler,
        private readonly TaskRegistry $taskRegistry,
        private readonly RunOptions $runOptions,
        private readonly ResultHandler $resultHandler,
        private readonly TaskRunOptions $taskRunOptions,
        private readonly TaskOptionApplier $optionApplier,
    ) {}

    /** @return Result<null> */
    #[Override]
    public function validate(TaskExecutionContext $context): Result
    {
        $applied = $this->optionApplier->apply([], $context->getConfig())->log($this->resultHandler, __METHOD__);
        if ($applied->isFailure()) {
            return $applied;
        }

        if ($this->pairId() < 1) {
            return Result::invalidArgumentFailure('Keep as One Title requires a title pair.', LogLevel::Error);
        }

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

        if ($this->runOptions->isDryRun()) {
            return Result::dryRunNoOp('Keep as One Title changes nothing during a dry run.');
        }

        $folded = $this->fold->fold($this->pairId(), DbClock::now());
        if ($folded->isFailure()) {
            return $folded;
        }
        $pair = $folded->getValue();

        $scan = $this->taskHandler->launch([
            'task_key'       => $this->taskRegistry->scanKeyFor('scan-and-update'),
            'target_paths'   => [$pair->newTitlePath],
            'trigger_source' => 'manual',
            'scan_gates'     => 'scan-and-update',
        ])->log($this->resultHandler, __METHOD__);
        $message = 'Kept as one title at ' . $pair->newTitlePath . '.' . ($scan->isSuccess()
            ? ' Scan & Update reads it again next.'
            : ' Scan & Update could not be queued: ' . rtrim(ReaderMessage::of($scan), '.') . '.');

        return Result::successWithObject(new SystemTaskOutcome($message), $message, LogLevel::Verbose)->withCategory(LogCategory::forClass(self::class));
    }

    /** The `media_title_move_pairs.id` the launch named. */
    private function pairId(): int
    {
        return Cast::toInt($this->taskRunOptions->get('moved_title_pair_id', SettingsRegistry::SYSTEM_KEEP_AS_ONE_TITLE_PAIR_ID));
    }
}
