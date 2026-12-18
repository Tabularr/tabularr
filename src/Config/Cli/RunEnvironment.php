<?php

declare(strict_types=1);

namespace App\Config\Cli;

/**
 * The environment variables a run hands to the processes it starts, such as a scan's lanes.
 *
 * A child boots as part of the run: it logs to the run's log file and adds its lines to the run's
 * saved log. A detached process outlives the run that started it, so
 * {@see \App\Core\Process\DetachedProcess} gives it {@see blank()} and it boots as itself.
 */
final class RunEnvironment
{
    /** `0` when the run writes no log file, so a process it starts writes none either. */
    public const string WRITES_LOG_FILE = 'TASK_WRITES_LOG_FILE';

    /** @var list<string> */
    public const array NAMES = ['TASK_JOB_ID', 'TASK_ID', 'TASK_HANDLE', 'TASK_TRIGGER_SOURCE', 'TASK_STARTED_AT', self::WRITES_LOG_FILE];

    /** The run this process belongs to, read from `TASK_JOB_ID`, or 0 outside a run. */
    public static function jobId(): int
    {
        return max(0, (int) getenv('TASK_JOB_ID'));
    }

    /** @return array<string, string> every name with an empty value, which a child reads as not set */
    public static function blank(): array
    {
        return array_fill_keys(self::NAMES, '');
    }
}
