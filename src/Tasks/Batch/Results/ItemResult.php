<?php

declare(strict_types=1);

namespace App\Tasks\Batch\Results;

use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\ScriptTaskApi;

/**
 * The Results a task returns from `processItem()` for a file it left as it was or skipped,
 * each carrying the {@see FileReport} that says why.
 *
 * A bare `Result::noOp()` reaches the task monitor as "No change" with no reason, so a task
 * returns one of these instead. The report is what a person reads and the log message is
 * what the per-file log records, so each keeps its own voice and level. An empty log
 * message logs the report's line. A built-in task gives its own reason as a declared
 * {@see TaskSkip}, and a script task may pass the text.
 */
#[ScriptTaskApi('A left-alone or skipped file with its reason.')]
final class ItemResult
{
    /**
     * Evaluated, and the file stays as it was for the reason the report gives. It covers a
     * mutation with nothing to do, a finder's miss and an inspection that found nothing.
     *
     * @return Result<ProcessOutcome>
     */
    public static function unchanged(TaskSkip|FileReport|string $report, string $logMessage = '', LogLevel $logLevel = LogLevel::Verbose): Result
    {
        $report = self::report($report);

        return Result::successWithObject(
            ProcessOutcome::unchanged($report),
            $logMessage !== '' ? $logMessage : $report->toLogLine(),
            $logLevel,
        );
    }

    /**
     * Not evaluated, for the reason the report gives. The level defaults to Info, because
     * the per-file task log records Info and above. Null keeps the Result message empty.
     *
     * @return Result<ProcessOutcome>
     */
    public static function skipped(TaskSkip|FileReport|string $report, ?string $logMessage = '', LogLevel $logLevel = LogLevel::Info): Result
    {
        $report = self::report($report);
        if ($logMessage === '') {
            $logMessage = 'Skipped: ' . $report->toLogLine() . '.';
        }

        return Result::successWithObject(
            ProcessOutcome::skipped()->withReport($report),
            $logMessage ?? '',
            $logLevel,
        );
    }

    /**
     * Capitalizes the reason and removes its trailing periods only in the report.
     *
     * @return Result<ProcessOutcome>
     */
    public static function skippedReason(TaskSkip|string $reason): Result
    {
        if ($reason instanceof TaskSkip) {
            return self::skipped($reason, 'Skipped: ' . $reason->reason . '.', LogLevel::Info);
        }

        return self::skipped(ucfirst(rtrim($reason, '.')), 'Skipped: ' . $reason . '.', LogLevel::Info);
    }

    /**
     * Keeps the reason as the report and names the file in the skip log.
     *
     * @return Result<ProcessOutcome>
     */
    public static function skippedFile(TaskSkip|string $reason, string $realPath): Result
    {
        $line = $reason instanceof TaskSkip ? $reason->reason : $reason;

        return self::skipped($reason, 'Skipped ' . basename($realPath) . ': ' . $line . '.', LogLevel::Info);
    }

    private static function report(TaskSkip|FileReport|string $report): FileReport
    {
        return match (true) {
            $report instanceof TaskSkip => $report->report(),
            \is_string($report)         => FileReport::summary($report),
            default                     => $report,
        };
    }
}
