<?php

declare(strict_types=1);

namespace App\Tasks\Scripts;

use App\Core\DataFolder\HandFilledFolder;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\SettingsPath;
use App\Tasks\Execution\Contracts\TaskInstantiator;
use App\Tasks\Execution\Models\TaskDefinition;

/**
 * Builds the object a user task runs, and is the one place a script task's file is required.
 *
 * A built-in task resolves through the container. A script loads only when
 * {@see ScriptTaskMasterSwitch} is on, its row is On and its file still matches the approved
 * fingerprint, before and after the require. A file that
 * changed is switched off as Changed through {@see ScriptTaskSwitch}, and the run fails with
 * every queued run of the script. Only the task worker, the command line
 * and the probe's child reach {@see requireFile()}, and `ScriptTaskLoaderFenceTest` holds that
 * list. Each script job runs in a worker of its own, so a class is never required twice.
 */
class ScriptTaskLoader
{
    /** The failure of a run whose script no longer matches what the user switched on. */
    public const string CHANGED_ON_DISK = 'The script changed on disk, so it was switched off.';

    /** The refusal of a script task that is not On, with its label for the placeholder and where its switch is. */
    public const string SWITCHED_OFF = '%s is a script task that is switched off. Switch it on in ' . NameMark::OPEN . SettingsPath::ScriptTasks->value . NameMark::CLOSE . '.';

    public function __construct(
        private readonly HandFilledFolder $folder,
        private readonly ScriptTaskRepository $repository,
        private readonly TaskInstantiator $taskInstantiator,
        private readonly ResultHandler $resultHandler,
        private readonly ScriptTaskSwitch $switch,
        private readonly ScriptTaskMasterSwitch $masterSwitch,
    ) {}

    /**
     * The task object for a user task's definition, loading the script first when a script
     * declares it.
     *
     * @return Result<object>
     */
    public function instantiate(TaskDefinition $definition): Result
    {
        if ($definition->isScript()) {
            $loaded = $this->load($definition);
            if ($loaded->isFailure()) {
                return $loaded;
            }
        }

        /** @var class-string $className */
        $className = $definition->getClassName();
        try {
            $task = $this->taskInstantiator->instantiate($className);
        } catch (\Throwable $error) {
            return Result::logicFailure('Could not build the task ' . LogText::name($definition->getLabel()) . ': ' . $error->getMessage())
                ->withCategory(LogCategory::forClass(self::class));
        }

        return Result::successWithObject($task, 'Built the task ' . LogText::name($definition->getLabel()) . '.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Requires a script file, which declares its class and runs nothing else. The probe's
     * child calls it on a file it has just checked, and {@see load()} on a file it has matched
     * against its approved fingerprint.
     */
    public static function requireFile(string $path): void
    {
        require_once $path;
    }

    /** @return Result<null> */
    private function load(TaskDefinition $definition): Result
    {
        if (!$this->masterSwitch->isOn()) {
            return $this->refusal(sprintf(ScriptTaskMasterSwitch::OFF, $definition->getLabel()));
        }

        $fileName = $definition->getScriptFile() ?? '';
        $row = $this->repository->find($fileName);
        if ($row->isFailure()) {
            return $row;
        }
        $approved = $row->getValue();
        if ($approved === null || $approved->state !== ScriptTaskState::On || $approved->taskKey !== $definition->getKey()) {
            return $this->refusal(sprintf(self::SWITCHED_OFF, $definition->getLabel()));
        }

        $file = $this->folder->read($fileName);
        if ($file->isFailure()) {
            return $file;
        }
        if ($file->getValue()->sha256 !== $approved->approvedSha256) {
            return $this->switchOffChanged($fileName);
        }

        $className = $definition->getClassName();
        if (class_exists($className, false)) {
            return $this->refusal('The class ' . $className . ' was loaded before ' . $fileName . ' was read, so this process cannot run it.');
        }
        self::requireFile($file->getValue()->path);

        $after = $this->folder->fingerprint($fileName);
        if ($after->isFailure() || $after->getValue() !== $approved->approvedSha256) {
            return $this->switchOffChanged($fileName);
        }
        if (!class_exists($className, false)) {
            return $this->refusal($fileName . ' does not declare the class ' . $className . '.');
        }

        return Result::success('Loaded ' . LogText::name($fileName) . '.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /** @return Result<never> */
    private function switchOffChanged(string $fileName): Result
    {
        $this->switch->markChanged($fileName)->log($this->resultHandler, __METHOD__);

        return $this->refusal(self::CHANGED_ON_DISK);
    }

    /** @return Result<never> */
    private function refusal(string $message): Result
    {
        return Result::invalidArgumentFailure($message, LogLevel::Warning)->withCategory(LogCategory::forClass(self::class));
    }
}
