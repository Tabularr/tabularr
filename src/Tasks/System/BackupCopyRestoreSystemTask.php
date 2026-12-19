<?php

declare(strict_types=1);

namespace App\Tasks\System;

use App\Core\Utils\NameMark;
use App\Config\SettingsRegistry;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\ResultHandler;
use App\Library\Cleanup\TrashFolder;
use App\Library\Files\TrashCopy;
use App\Library\Files\TrashCopyRepository;
use App\Library\Files\TrashCopyRole;
use App\Library\Restore\BackupCopyRestorer;
use App\Tasks\Execution\Context\TaskExecutionContext;
use App\Tasks\Execution\Contracts\ExecutableTask;
use App\Tasks\Execution\Models\SystemTaskOutcome;
use App\Tasks\Execution\Models\TaskOutcome;
use App\Tasks\Execution\Support\TaskOptionApplier;
use App\Tasks\Execution\Support\TaskProgressReporter;
use App\Tasks\Execution\TaskRunOptions;
use App\Tasks\Staging\StagedOutputReturner;
use App\Tasks\Staging\WaitingOutputCheck;
use Override;

/**
 * Puts a backup copy back through {@see BackupCopyRestorer}, or returns a rejected output to
 * Staged Files through {@see StagedOutputReturner}. It runs as a job, because a move from a
 * trash on another filesystem copies the whole file. A restored copy then queues a scan of its
 * folder, which updates the index.
 */
final class BackupCopyRestoreSystemTask implements ExecutableTask
{
    public function __construct(
        private readonly TrashCopyRepository $copies,
        private readonly BackupCopyRestorer $restorer,
        private readonly StagedOutputReturner $returner,
        private readonly BackupCopyRestoreLauncher $launcher,
        private readonly ResultHandler $resultHandler,
        private readonly LoggerInterface $logger,
        private readonly TaskRunOptions $taskRunOptions,
        private readonly TaskOptionApplier $optionApplier,
        private readonly WaitingOutputCheck $waitingOutputs,
    ) {}

    /** @return Result<null> */
    #[Override]
    public function validate(TaskExecutionContext $context): Result
    {
        $applied = $this->optionApplier->apply([], $context->getConfig())->log($this->resultHandler, __METHOD__);
        if ($applied->isFailure()) {
            return $applied;
        }

        if ($this->copyId() < 1 || $context->getPrimaryPath() === null) {
            return Result::invalidArgumentFailure(NameMark::fromStars('*Restore Backup Copy* requires a backup copy and its path.'), LogLevel::Error);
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

        $found = $this->copies->find($this->copyId())->log($this->resultHandler, __METHOD__);
        if ($found->isFailure()) {
            return $found;
        }
        $copy = $found->getValue();
        if (!$copy instanceof TrashCopy) {
            return Result::fileNotFoundFailure('This backup copy is no longer recorded.', LogLevel::Warning);
        }

        return $copy->role === TrashCopyRole::REJECTED
            ? $this->returnToStaged($copy)
            : $this->restore($copy, $context);
    }

    /** @return Result<TaskOutcome|null> */
    private function returnToStaged(TrashCopy $copy): Result
    {
        $returned = $this->returner->returnToStaged($copy)->log($this->resultHandler, __METHOD__);
        if ($returned->isFailure()) {
            return Result::fileSystemFailure(ReaderMessage::of($returned), LogLevel::Warning)->withCause($returned);
        }
        $message = 'Returned the rejected output of ' . $returned->getValue() . NameMark::fromStars(' to *Staged Files*.');

        return Result::successWithObject(new SystemTaskOutcome($message), $message, LogLevel::Verbose);
    }

    /** @return Result<TaskOutcome|null> */
    private function restore(TrashCopy $copy, TaskExecutionContext $context): Result
    {
        // The launch names the path the copy goes back to, where the file it replaces stands.
        $refusal = $this->waitingOutputs->refusalFor((string) $context->getPrimaryPath());
        if ($refusal !== null) {
            return Result::invalidArgumentFailure($refusal, LogLevel::Warning);
        }
        $restored = $this->restorer->restore($copy, $context->getJobId(), $context->getTaskKey(), TrashFolder::of(self::class));
        if ($restored->isDryRunNoOp()) {
            return Result::dryRunNoOp(ReaderMessage::of($restored));
        }
        if ($restored->isFailure()) {
            return Result::fileSystemFailure(ReaderMessage::of($restored), LogLevel::Warning)->withCause($restored);
        }

        $path = Cast::toString(Cast::toStringKeyedArray($restored->getValue())['restored_path'] ?? '');
        $scan = $this->launcher->scanFolder(dirname($path));
        if ($scan->isFailureOrNoOp()) {
            $this->logger->warning('The scan of ' . LogText::path(dirname($path)) . ' could not be queued: ' . $scan->getMessage(), LogCategory::forClass(self::class));
        }
        $message = 'Restored ' . $path . '.';

        return Result::successWithObject(new SystemTaskOutcome($message), $message, LogLevel::Verbose);
    }

    /** The `task_trash_copies.id` the launch named. */
    private function copyId(): int
    {
        return Cast::toInt($this->taskRunOptions->get('restore_copy_id', SettingsRegistry::SYSTEM_BACKUP_COPY_RESTORE_COPY_ID));
    }
}
