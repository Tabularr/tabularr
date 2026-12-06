<?php

declare(strict_types=1);

namespace App\Tasks\System;

use App\Backup\SupportExport\SupportExportService;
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
 * System task that writes a sanitized, shareable copy of the database.
 *
 * It is a task rather than a request handler for the same reason the backup is one. The
 * work is a full `VACUUM INTO` plus a gzip of the result, which is minutes on a large
 * library and would hold an HTTP request open for all of them.
 *
 * All logic lives in {@see SupportExportService}. A failure here is a real task failure. An
 * export that half-happened must not look finished, because the missing half may be the
 * redaction.
 */
class CreateSupportExportSystemTask implements ExecutableTask
{
    public function __construct(
        private readonly SupportExportService $supportExportService,
        private readonly ByteFormatter        $byteFormatter,
        private readonly LoggerInterface      $logger,
        private readonly ResultHandler        $resultHandler,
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
        $reporter->emit('running', 20, 'Copying the database and removing credentials.', null, 'info');

        $result = $this->supportExportService->createExport();
        $this->resultHandler->log($result, __METHOD__);
        if ($result->isFailure()) {
            $reporter->emit('failed', 100, FailedRunLine::of('The support export', 'it wrote no new file', 'Export Support Database', $result), null, 'error');
            return Result::runtimeFailure(ReaderMessage::of($result))->withCause($result)->withCategory(LogCategory::forClass(self::class));
        }

        $value = $result->getValue();
        $path = Cast::toString($value['path'] ?? '');
        $sizeBytes = Cast::toInt($value['size_bytes'] ?? 0);
        $tasksPath = Cast::toString($value['tasks_path'] ?? '');
        $tasksSizeBytes = Cast::toInt($value['tasks_size_bytes'] ?? 0);

        // The path says where the files are for a person who copies them out of the folder
        // rather than with the Download buttons of Settings, Logs. The size rides along
        // because it decides how they send it.
        $message = 'Support export written to ' . $path;
        if ($sizeBytes > 0) {
            $message .= ' (' . $this->byteFormatter->format($sizeBytes) . ')';
        }

        // Naming the second file matters more than its size does. A user who sends only the
        // library half has left out the task logs, which is usually the half that answers
        // the question they opened the support request about.
        if ($tasksPath !== '') {
            $message .= ', with task logs in ' . basename($tasksPath);
            if ($tasksSizeBytes > 0) {
                $message .= ' (' . $this->byteFormatter->format($tasksSizeBytes) . ')';
            }
            $message .= ' beside it. Send both';
        }

        $message .= '. Removed: ' . SupportExportService::redactionSummary() . '. File paths and names stay.';

        return Result::successWithObject(new SystemTaskOutcome($message), $message)->withCategory(LogCategory::forClass(self::class));
    }
}
