<?php

declare(strict_types=1);

namespace App\Tasks\Execution;

use App\Tasks\Execution\Models\TaskDefinition;
use App\Tasks\Execution\Models\TaskPreset;
use App\Tasks\TrackEdit\TrackEditConversion;
use App\Tasks\User\Convert\EditTracks;

/** The immutable preset and posted options, with their task's refusal. */
final readonly class TaskLaunchOptions
{
    /** @param array<string, mixed> $options */
    private function __construct(public array $options, public ?string $refusal) {}

    /**
     * Resolves ordered presets beneath sanitized posted options before checking task requirements.
     * @param list<TaskPreset> $presets
     * @param array<string, mixed> $options
     */
    public static function resolve(TaskDefinition $definition, array $presets, array $options = []): self
    {
        if ($presets !== []) {
            if ($definition->getClassName() !== EditTracks::class) {
                $presetOptions = [];
                foreach ($presets[0]->options as $key => $value) {
                    if (is_string($key)) {
                        $presetOptions[$key] = $value;
                    }
                }
                $options = array_merge($presetOptions, $options);
            } else {
                $trackRecipes = [];
                foreach ($presets as $preset) {
                    $recipe = $preset->options['track_recipe'] ?? null;
                    if (is_array($recipe)) {
                        $trackRecipes[] = $recipe;
                    }
                }
                if ($trackRecipes !== []) {
                    $options['track_recipes'] = $trackRecipes;
                }
                // The presets apply together, so one that converts the videos its edits need an MKV
                // for decides for the run, unless the run says otherwise itself.
                if (!array_key_exists(TrackEditConversion::OPTION, $options)
                    && array_any($presets, static fn(TaskPreset $preset): bool => TrackEditConversion::isOn($preset->options))) {
                    $options[TrackEditConversion::OPTION] = true;
                }
            }
        }

        return new self($options, TaskOptionRequirements::refusal($definition, $options));
    }
}
