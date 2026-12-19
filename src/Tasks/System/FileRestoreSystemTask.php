<?php

declare(strict_types=1);

namespace App\Tasks\System;

use App\Core\Utils\NameMark;
use App\Config\SettingsRegistry;
use App\Core\Models\LogLevel;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\ResultHandler;
use App\Library\Cleanup\TrashFolder;
use App\Tasks\Execution\Context\TaskExecutionContext;
use App\Tasks\Execution\Contracts\ExecutableTask;
use App\Tasks\Execution\Models\SystemTaskOutcome;
use App\Tasks\Execution\Models\TaskOutcome;
use App\Tasks\Execution\Support\TaskOptionApplier;
use App\Tasks\Execution\Support\TaskProgressReporter;
use App\Tasks\Execution\TaskRunOptions;
use App\Tasks\Staging\WaitingOutputCheck;
use Override;

/**
 * Puts an ended file version back on disk as the live one through {@see FileVersionRestorer}.
 * It runs as a job, because a restore from a trash on another filesystem copies the whole file.
 */
final class FileRestoreSystemTask implements ExecutableTask
{
    public function __construct(
        private readonly FileVersionRestorer $restorer,
        private readonly ResultHandler $resultHandler,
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

        if ($this->versionId() < 1 || $context->getPrimaryPath() === null) {
            return Result::invalidArgumentFailure(NameMark::fromStars('*Restore File Version* requires a file version and its path.'), LogLevel::Error);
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

        // The version goes back to its own path, where the live file it replaces stands, and an
        // in-place track edit is written back into that file, which the restore service never sees.
        $refusal = $this->waitingOutputs->refusalFor((string) $context->getPrimaryPath());
        if ($refusal !== null) {
            return Result::invalidArgumentFailure($refusal, LogLevel::Warning);
        }

        // A file the restore moves out of the way goes to this task's folder of the trash.
        $restored = $this->restorer->restore($this->versionId(), TrashFolder::of(self::class));
        if ($restored->isDryRunNoOp()) {
            return Result::dryRunNoOp(ReaderMessage::of($restored));
        }
        if ($restored->isFailure()) {
            // The restorer logged the reason, so the job's failure carries it as the cause.
            return Result::fileSystemFailure(ReaderMessage::of($restored), LogLevel::Warning)->withCause($restored);
        }

        // A split's original also says which of its subtitle files and other files came back from
        // the trash.
        $value = Cast::toStringKeyedArray($restored->getValue());
        $message = trim('Restored ' . Cast::toString($value['restored_path'] ?? '') . '. ' . Cast::toString($value['subtitles'] ?? ''));

        return Result::successWithObject(new SystemTaskOutcome($message), $message, LogLevel::Verbose);
    }

    /** The `media_files.id` of the version the launch named. */
    private function versionId(): int
    {
        return Cast::toInt($this->taskRunOptions->get('restore_media_file_id', SettingsRegistry::SYSTEM_FILE_RESTORE_MEDIA_FILE_ID));
    }
}
