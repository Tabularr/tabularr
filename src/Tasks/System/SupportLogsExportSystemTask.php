<?php

declare(strict_types=1);

namespace App\Tasks\System;

use App\Backup\SupportExport\SupportLogExportService;
use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Utils\ByteFormatter;
use App\Core\Utils\Cast;
use App\Tasks\Execution\Context\TaskExecutionContext;
use App\Tasks\Execution\Contracts\ExecutableTask;
use App\Tasks\Execution\Models\SystemTaskOutcome;
use App\Tasks\Execution\Models\TaskOutcome;
use App\Tasks\Execution\Support\TaskProgressReporter;
use Override;

/** System task that packages the bounded diagnostic logs without holding an HTTP request. */
final readonly class SupportLogsExportSystemTask implements ExecutableTask
{
    public function __construct(
        private SupportLogExportService $exportService,
        private ByteFormatter           $byteFormatter,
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
        $reporter->emit('running', 20, 'Collecting recent support logs.', null, 'info');
        $result = $this->exportService->createExport();
        if ($result->isFailure()) {
            $reporter->emit('failed', 100, FailedRunLine::of('The support log export', 'it wrote no new file', 'Export Support Logs', $result), null, 'error');
            return Result::runtimeFailure(ReaderMessage::of($result))->withCause($result)->withCategory(LogCategory::forClass(self::class));
        }

        $value = $result->getValue();
        $path = Cast::toString($value['path'] ?? '');
        $size = Cast::toInt($value['size_bytes'] ?? 0);
        $message = 'Support logs written to ' . $path;
        if ($size > 0) {
            $message .= ' (' . $this->byteFormatter->format($size) . ')';
        }
        $message .= '.';
        // Only shapes were removed, so the person reads the warning before they send the file.
        if (($value['stored_secrets_read'] ?? true) === false) {
            $message .= ' ' . SupportLogExportService::UNREAD_SECRETS_NOTE;
        }

        return Result::successWithObject(new SystemTaskOutcome($message), $message)
            ->withCategory(LogCategory::forClass(self::class));
    }
}
