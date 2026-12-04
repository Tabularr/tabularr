<?php

declare(strict_types=1);

namespace App\Tasks\Scripts;

use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\MessageAudience;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Tasks\Contracts\Task;
use App\Tasks\Execution\Models\TaskDefinition;
use App\Tasks\Execution\TaskRegistry;

/**
 * Refuses a script task whose key or command line name another task already has.
 *
 * The other task is a built-in one, a task the program retired the key from, or a task another
 * file of the tasks folder declared, whatever that file's state. The key is the task's identity
 * in storage, and `bin/run.php --run` takes the name, so neither may name two tasks. It also
 * mints a key none of them holds, which Settings → Script Tasks prints for a new script.
 */
final class ScriptTaskKeyCheck
{
    /**
     * @param array<string, string> $retiredKeys The retired keys with the names they were
     *        issued to, {@see TaskRegistry::RETIRED_KEYS} outside a test.
     */
    public function __construct(
        private readonly TaskRegistry $taskRegistry,
        private readonly ScriptTaskRepository $repository,
        private readonly ResultHandler $resultHandler,
        private readonly array $retiredKeys = TaskRegistry::RETIRED_KEYS,
    ) {}

    /**
     * What the attribute's key or label collides with, completing "The #[Task] attribute of
     * X …", or null when no other task holds them.
     */
    public function problem(string $fileName, Task $task): ?string
    {
        $handle = TaskDefinition::handleOf($task->label);
        foreach ($this->taskRegistry->builtIn() as $definition) {
            if ($definition->getKey() === $task->key) {
                return 'has the key "' . $task->key . '", which the built-in task ' . $definition->getLabel() . ' holds';
            }
            if ($definition->handle() === $handle) {
                return self::nameTaken($task, 'the built-in task ' . $definition->getLabel());
            }
        }
        $retired = $this->retiredKeys[$task->key] ?? null;
        if ($retired !== null) {
            return 'has the key "' . $task->key . '", which was retired from the task ' . $retired;
        }

        $rows = $this->repository->all()->log($this->resultHandler, __METHOD__);
        if ($rows->isFailure()) {
            return 'cannot be checked against the other script tasks, because their records could not be read';
        }
        foreach ($rows->getValue() as $row) {
            if ($row->fileName !== $fileName && $row->taskKey === $task->key) {
                return 'has the key "' . $task->key . '", which ' . $row->fileName . ' holds';
            }
        }
        foreach ($this->taskRegistry->declaredScripts() as $definition) {
            if ($definition->getScriptFile() !== $fileName && $definition->handle() === $handle) {
                return self::nameTaken($task, 'the task in ' . $definition->getScriptFile());
            }
        }

        return null;
    }

    /**
     * A fresh key matching {@see TaskDefinition::KEY_PATTERN} that no built-in task, retired
     * key or script row holds.
     *
     * @return Result<string>
     */
    public function mint(): Result
    {
        $rows = $this->repository->all()->log($this->resultHandler, __METHOD__);
        if ($rows->isFailure()) {
            return Result::databaseFailure('A new task key cannot be checked against the script tasks, because their records could not be read.')->withFailureReason(MessageAudience::Reader)
                ->withCategory(LogCategory::forClass(self::class));
        }
        $held = $this->retiredKeys + $this->taskRegistry->builtIn();
        foreach ($rows->getValue() as $row) {
            if ($row->taskKey !== null) {
                $held[$row->taskKey] = true;
            }
        }

        do {
            $key = bin2hex(random_bytes(4));
        } while (preg_match(TaskDefinition::KEY_PATTERN, $key) !== 1 || isset($held[$key]));

        return Result::successWithString($key, 'Minted the task key ' . $key . '.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    private static function nameTaken(Task $task, string $owner): string
    {
        return 'has the label "' . $task->label . '", and ' . $owner . ' already goes by ' . TaskDefinition::handleOf($task->label) . ' on the command line';
    }
}
