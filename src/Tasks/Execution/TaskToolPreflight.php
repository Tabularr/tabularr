<?php

declare(strict_types=1);

namespace App\Tasks\Execution;

use App\Core\Process\ExternalTool;
use App\Core\Process\ToolAvailability;
use App\Tasks\Execution\Models\TaskDefinition;

/**
 * The refusal of a task whose declared external tools are missing, asked before a job exists.
 *
 * Every launch door asks it: {@see TaskHandler::launch()} for the app and the API, and
 * {@see \App\Tasks\Cli\CliTaskRunner} for `bin/run.php`. A launch that cannot succeed never
 * becomes a job that fails once per file. Only a task that declares its tools is gated, and the
 * rest still fail per command, by name, through CommandRunner.
 */
final readonly class TaskToolPreflight
{
    public function __construct(
        private ToolAvailability $toolAvailability,
    ) {}

    /**
     * The sentence refusing this task, naming every missing tool at once, or null when each
     * declared tool is available. Naming only the first would send someone to install ffmpeg,
     * run again, and meet the same refusal about mkvmerge.
     */
    public function refusal(TaskDefinition $definition): ?string
    {
        $missingTools = array_values(array_filter(
            $definition->getRequiredTools(),
            fn(ExternalTool $tool): bool => !$this->toolAvailability->isAvailable($tool),
        ));
        if ($missingTools === []) {
            return null;
        }

        $reasons = array_map(
            fn(ExternalTool $tool): string => $this->toolAvailability->unavailableReason($tool),
            $missingTools,
        );

        return sprintf(
            '%s cannot run: %s %s',
            $definition->getLabel(),
            implode(' ', $reasons),
            ToolAvailability::FIX_HINT,
        );
    }
}
