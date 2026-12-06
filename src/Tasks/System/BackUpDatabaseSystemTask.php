<?php

declare(strict_types=1);

namespace App\Tasks\System;

use App\Backup\BackupService;
use App\Backup\LibraryList\LibraryListExporter;
use App\Backup\LibraryList\LibraryListRequest;
use App\Backup\LibraryList\LibraryListTrigger;
use App\Config\Config;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Utils\ByteFormatter;
use App\Core\Utils\Cast;
use App\Core\Utils\ResultHandler;
use App\Tasks\Execution\Context\TaskExecutionContext;
use App\Tasks\Execution\Contracts\ExecutableTask;
use App\Tasks\Execution\Models\SystemTaskOutcome;
use App\Tasks\Execution\Models\TaskOutcome;
use App\Tasks\Execution\Support\TaskProgressReporter;
use Override;

/**
 * System task that creates a database backup. It is a thin wrapper, and all logic lives in
 * {@see BackupService::createBackup()}, which also enforces retention through the
 * `backups.retention_count` setting. That setting is the single authority for retention and
 * is managed on Settings, Backups. The `database-backup` schedule triggers this task.
 *
 * A backup failure is a real task failure and the job ends `failed` rather than being
 * treated as best-effort. A backup schedule that fails without saying so is worse than
 * none.
 *
 * With `backups.export_library_list` on, a library list for today follows the backup. Its
 * failure logs a warning, which Settings, Events shows, and never fails the backup.
 */
class BackUpDatabaseSystemTask implements ExecutableTask
{
    public function __construct(
        private readonly BackupService   $backupService,
        private readonly LoggerInterface $logger,
        private readonly ResultHandler   $resultHandler,
        private readonly ByteFormatter   $byteFormatter,
        private readonly LibraryListExporter $libraryListExporter,
        private readonly Config          $config,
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
        $reporter->emit('running', 20, 'Creating database backup.', null, 'info');

        $result = $this->backupService->createBackup(null, $context->getJobId());
        $this->resultHandler->log($result, __METHOD__);
        if ($result->isFailure()) {
            $reporter->emit('failed', 100, 'Backup failed: ' . ReaderMessage::of($result), null, 'error');
            return Result::runtimeFailure(ReaderMessage::of($result))->withCause($result)->withCategory(LogCategory::forClass(self::class));
        }

        // The size, and whether it is the compressed size, is the one fact worth surfacing
        // on the task monitor line. It is how a user sees the `backups.compress` setting
        // doing something.
        $value = $result->getValue();
        $sizeBytes = Cast::toInt($value['backup_size_bytes'] ?? 0);
        $compressed = ($value['compressed'] ?? false) === true;
        $summary = 'Database backup created';
        if ($sizeBytes > 0) {
            $size = $this->byteFormatter->format($sizeBytes);
            $summary .= ' (' . $size . ($compressed ? ', compressed' : '') . ')';
        }
        $message = $summary . '; retention applied.' . $this->exportLibraryList($reporter);
        return Result::successWithObject(new SystemTaskOutcome($message), $message)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Writes today's library list when the setting asks for one, and returns the sentence the
     * outcome line adds, or an empty string when the setting is off.
     */
    private function exportLibraryList(TaskProgressReporter $reporter): string
    {
        if (!$this->config->settingBool('backups.export_library_list')) {
            return '';
        }

        $reporter->emit('running', 60, 'Writing the library list.', null, 'info');
        $request = LibraryListRequest::today($this->libraryListExporter->timezone(), time(), LibraryListTrigger::Backup);
        $result = $this->libraryListExporter->export($request)->log($this->resultHandler, __METHOD__);
        if ($result->isFailure()) {
            $this->logger->warning('The library list after the backup was not written: ' . $result->getMessage(), LogCategory::forClass(self::class));
            return ' The library list was not written: ' . ReaderMessage::of($result);
        }

        return ' ' . LibraryListExportSystemTask::outcomeSentence($result->getValue(), $this->byteFormatter);
    }
}
