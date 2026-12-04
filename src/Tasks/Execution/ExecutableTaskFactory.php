<?php

declare(strict_types=1);

namespace App\Tasks\Execution;

use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Tasks\Execution\Contracts\ExecutableTask;
use App\Tasks\Execution\Contracts\TaskInstantiator;

class ExecutableTaskFactory
{
    public function __construct(
        private readonly TaskInstantiator $taskInstantiator,
        private readonly TaskRegistry     $taskRegistry,
        private readonly BatchTaskAdapter $batchTaskAdapter,
    ) {}

    /** @return Result<array<mixed>> */

    public function create(string $taskKey): Result
    {
        $definition = $this->taskRegistry->get($taskKey);
        if ($definition === null) {
            return Result::invalidArgumentFailure('No task registered for: ' . $taskKey, LogLevel::Warning)->withCategory(LogCategory::forClass(self::class));
        }

        $className = $definition->getClassName();

        // A system task implements ExecutableTask directly.
        if (is_a($className, ExecutableTask::class, true)) {
            try {
                $task = $this->taskInstantiator->instantiate($className);
            } catch (\Throwable $e) {
                return Result::logicFailure('Failed to resolve executable: ' . $e->getMessage())->withCategory(LogCategory::forClass(self::class));
            }

            if (!$task instanceof ExecutableTask) {
                return Result::logicFailure('Mapped class does not implement ExecutableTask.')->withCategory(LogCategory::forClass(self::class));
            }

            return Result::successWithArray(['task' => $task], 'Executable created.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        // A batch-processor user task runs in-process through BatchTaskAdapter.
        return Result::successWithArray(
            ['task' => $this->batchTaskAdapter],
            'Executable created.',
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
    }
}
