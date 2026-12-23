<?php

declare(strict_types=1);

namespace App\Tasks\Execution;

use App\Config\Cli\FinishedOutput;
use App\Config\Cli\RunOptions;
use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Tasks\Execution\Models\TaskDefinition;
use App\Tasks\Naming\GeneratedName;

/**
 * Creates and edits task presets for the Task Dashboard's preset dialogs and for
 * `/api/v1/task-presets`, so a preset saved from either is checked the same way.
 *
 * Options are filtered to the ones the task declares, and a preset whose options the task
 * would refuse at launch is refused here. {@see TaskPresetRepository} refuses a taken name
 * and an edit of a built-in preset.
 */
final class TaskPresetEditor
{
    public function __construct(
        private readonly TaskPresetRepository $taskPresetRepository,
        private readonly TaskRegistry $taskRegistry,
        private readonly LaunchOptionSanitizer $optionSanitizer,
        private readonly ResultHandler $resultHandler,
        private readonly RunOptions $runOptions,
    ) {}

    /**
     * Stores a new preset of a task. A blank name becomes one built from the task's label
     * and the time, which follows the label when the task is renamed, and absent or empty
     * options become the task's defaults.
     *
     * @param array<mixed>|null $rawOptions
     * @return Result<int> The new preset's row id.
     */
    public function create(string $taskKey, string $presetName, string $description, ?array $rawOptions): Result
    {
        $taskKey = trim($taskKey);
        $definition = $this->taskRegistry->get($taskKey);
        if ($definition === null) {
            return $this->refusal('This task no longer exists.');
        }
        $presetName = trim($presetName);
        $generated = null;
        if ($presetName === '') {
            $generated = GeneratedName::newPreset(time());
            $presetName = $generated->draw($definition->getLabel());
        }

        /** @var array<string, mixed> $defaults */
        $defaults = $definition->getDefaultOptions();
        $options = $rawOptions !== null && $rawOptions !== [] ? $this->optionSanitizer->sanitize($rawOptions, $definition) : $defaults;
        $resolved = TaskLaunchOptions::resolve($definition, [], $options);
        if ($resolved->refusal !== null) {
            return $this->refusal($resolved->refusal);
        }

        return $this->taskPresetRepository
            ->createPreset($presetName, $taskKey, $description, $this->chosen($resolved->options, $definition), $generated)
            ->log($this->resultHandler, __METHOD__);
    }

    /**
     * Changes a preset's name, description and options, each kept when null. Empty options
     * store none, so every option comes from the tiers below. A preset keeps its task,
     * because schedules and triggers bind it to that task.
     *
     * @param array<mixed>|null $rawOptions
     * @return Result<null> A file-not-found failure when no preset has the id.
     */
    public function update(int $presetId, ?string $presetName, ?string $description, ?array $rawOptions): Result
    {
        $loaded = $this->taskPresetRepository->getById($presetId)->log($this->resultHandler, __METHOD__);
        if ($loaded->isFailure()) {
            return $loaded;
        }
        $preset = $loaded->getValue();
        $definition = $this->taskRegistry->get($preset->taskKey);
        if (!$definition instanceof TaskDefinition) {
            return $this->refusal('The preset\'s task is unavailable.');
        }

        $name = trim($presetName ?? $preset->presetName);
        if ($name === '') {
            return $this->refusal('A preset needs a name.');
        }
        $options = $rawOptions !== null ? $this->optionSanitizer->sanitize($rawOptions, $definition) : $preset->options;
        $resolved = TaskLaunchOptions::resolve($definition, [], $options);
        if ($resolved->refusal !== null) {
            return $this->refusal($resolved->refusal);
        }

        return $this->taskPresetRepository->updatePreset($presetId, [
            'preset_name' => $name,
            'task_key'    => $preset->taskKey,
            'description' => $description ?? $preset->description ?? '',
            'options'     => $rawOptions !== null ? $this->chosen($options, $definition) : $options,
        ])->log($this->resultHandler, __METHOD__);
    }

    /**
     * The options without a Finished Output that is the task's default now, which the dialog sends
     * with every other value it shows, so the preset follows the setting rather than keep a value
     * nobody chose.
     *
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    private function chosen(array $options, TaskDefinition $definition): array
    {
        return FinishedOutput::withoutDefault(
            $options,
            FinishedOutput::defaultOf($definition->getDefaultOptions(), $this->runOptions->getFinishedOutputSettingValue()),
        );
    }

    /** @return Result<never> */
    private function refusal(string $message): Result
    {
        return Result::invalidArgumentFailure($message, LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
    }
}
