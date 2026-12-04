<?php

declare(strict_types=1);

namespace App\Tasks\System;

use App\Config\Cli\RunOptions;
use App\Config\SettingsRegistry;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Library\Files\MediaFileRepository;
use App\MediaManager\TrashUnmonitorCoordinator;
use App\MediaServer\Notify\LibraryChangeBroadcaster;
use App\Tasks\Execution\Context\TaskExecutionContext;
use App\Tasks\Execution\Contracts\ExecutableTask;
use App\Tasks\Execution\Models\SystemTaskOutcome;
use App\Tasks\Execution\Models\TaskOutcome;
use App\Tasks\Execution\Support\TaskOptionApplier;
use App\Tasks\Execution\Support\TaskProgressReporter;
use App\Tasks\Execution\TaskRunOptions;
use Override;

/** Broadcasts a restored file's arrival and restores the monitoring its trash recorded. */
final class FinishRestoresSystemTask implements ExecutableTask
{
    public function __construct(
        private readonly MediaFileRepository $files,
        private readonly LibraryChangeBroadcaster $broadcaster,
        private readonly TrashUnmonitorCoordinator $unmonitor,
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

        if ($this->restoredFileId() < 1 || $context->getPrimaryPath() === null) {
            return Result::invalidArgumentFailure('Finish Restores requires a file ID and its restored path.', LogLevel::Error);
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
            return Result::dryRunNoOp('Restore updates are not sent during a dry run.');
        }

        $read = $this->files->findFileById($this->restoredFileId())->log($this->resultHandler, __METHOD__);
        if ($read->isFailure()) {
            return $read;
        }
        $file = $read->getValue();
        if ($file === null || $file->deletedAt !== null || !PathNormalizer::equalsOnDisk($file->filePath, $context->getPrimaryPath() ?? '')) {
            $message = 'The file is no longer at its restored path.';
            return Result::successWithObject(new SystemTaskOutcome($message, false), $message);
        }

        $this->broadcaster->afterCopy([$file->filePath], true);
        $monitored = $this->unmonitor->afterRestore($file->id, $file->filePath)->log($this->resultHandler, __METHOD__);
        if ($monitored->isFailure()) {
            return $monitored;
        }

        $message = 'Restore updates finished.';
        return Result::successWithObject(new SystemTaskOutcome($message, true), $message, LogLevel::Verbose);
    }

    /** Reads the declared file identity that also distinguishes queued completions at one path. */
    private function restoredFileId(): int
    {
        return Cast::toInt($this->taskRunOptions->get('restored_media_file_id', SettingsRegistry::SYSTEM_FINISH_RESTORES_MEDIA_FILE_ID));
    }
}
