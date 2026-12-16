<?php

declare(strict_types=1);

namespace App\Tasks\Execution\Support;

use App\Config\Cli\RunOptions;
use App\Core\Utils\Cast;
use App\Tasks\Execution\Models\TaskDefinition;

/**
 * Whether a run writes its log file, which is known before the run's first line is logged.
 *
 * An explicit `--write-log-file` decides for the run its command line started. Otherwise the run's
 * Write to Log File option decides, or the task's default when the run names none. A task that does
 * not offer the option always writes its log, whatever a stored preset or schedule holds.
 */
final class RunLogFile
{
    private const string OPTION = 'write_log_file';

    /** @param array<array-key, mixed> $options The run's preset and own options. */
    public static function isWritten(TaskDefinition $definition, array $options, RunOptions $runOptions): bool
    {
        if ($runOptions->hasCliOverride(self::OPTION)) {
            return $runOptions->isWriteLogFile();
        }
        if (!in_array(self::OPTION, array_column($definition->getMasterOptionsSchema(), 'key'), true)) {
            return true;
        }

        return Cast::toBool($options[self::OPTION] ?? $definition->getDefaultOptions()[self::OPTION] ?? true, true);
    }
}
