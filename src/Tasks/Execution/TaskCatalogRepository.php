<?php

declare(strict_types=1);

namespace App\Tasks\Execution;

use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;

class TaskCatalogRepository
{
    public function __construct(private readonly TaskRegistry $taskRegistry) {}

    /** @return Result<array<mixed>> */

    public function listLaunchableTasks(): Result
    {
        $tasks = [];
        foreach ($this->taskRegistry->all() as $definition) {
            // A requiresPlan task, such as move, copy or rename, cannot be launched from
            // the Task Picker, because the picker cannot author its structured plan. It is
            // hidden here on the server rather than by a JS-only filter. Such a task is
            // launched only by its own plan-builder modal, through TaskHandler::launch().
            if ($definition->requiresPlan()) {
                continue;
            }

            $tasks[] = [
                'class'                         => $definition->getClassName(),
                'key'                           => $definition->getKey(),
                'label'                         => $definition->getLabel(),
                'description'                   => $definition->getDescription(),
                'scope'                         => $definition->getScope(),
                'can_run_parallel'              => $definition->canRunParallel(),
                'allow_duplicate_while_running' => $definition->allowDuplicateWhileRunning(),
                'parallel_limit'                => $definition->getParallelLimit(),
                'default_options'               => $definition->getDefaultOptions(),
                'options_schema'                => $definition->getOptionsSchema(),
            ];
        }

        usort($tasks, static fn(array $a, array $b): int => strcmp((string) $a['label'], (string) $b['label']));

        return Result::successWithArray($tasks, 'Launchable tasks loaded from task registry.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }
}
