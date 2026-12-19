<?php

declare(strict_types=1);

namespace App\Web\Api\V1\Resources;

use App\Core\Utils\Cast;
use App\Core\Utils\NameMark;
use App\Tasks\Execution\Models\TaskDefinition;
use App\Tasks\Execution\Models\TaskPreset;
use App\Web\Api\LaunchScope;
use App\Web\Presenters\TaskDefinitionPresenter;

/**
 * A task, the kind of work a job runs, as v1 answers it. `components.schemas.Task` in
 * `api/openapi.yaml` describes the same shape.
 *
 * Its options are the ones a launch accepts, the shared run options included, read from the
 * catalog the Run Task panel shows. A scan's `run_all` is the launch's `runAll`, so it is left
 * out. An option's key stays snake_case, because it names a declared option and is a value
 * rather than a field of this API.
 */
final class TaskResource
{
    /** The Run Task panel's widget names and the type each one is in v1. */
    private const array OPTION_TYPES = [
        'checkbox'  => 'boolean',
        'number'    => 'number',
        'text'      => 'string',
        'tag-input' => 'string_list',
        'select'    => 'choice',
        'folder'    => 'path',
    ];

    public function __construct(private readonly TaskDefinitionPresenter $presenter) {}

    /**
     * @param list<TaskPreset>|null $presets The task's presets when `include=presets` asked for them.
     * @return array<string, mixed>
     */
    public function toArray(TaskDefinition $definition, ?array $presets = null): array
    {
        $catalog = $this->presenter->presentForApi($definition);
        $defaults = is_array($catalog['default_options'] ?? null) ? $catalog['default_options'] : [];
        $options = [];
        foreach (is_array($catalog['options_schema'] ?? null) ? $catalog['options_schema'] : [] as $field) {
            // A launch key is the launch's own field, so a launch sends it there or not at all.
            if (is_array($field) && !array_key_exists(Cast::toString($field['key'] ?? ''), LaunchScope::LAUNCH_KEYS)) {
                $options[] = $this->option($field, $defaults);
            }
        }

        $task = [
            'key'          => $definition->getKey(),
            'handle'       => $definition->handle(),
            'name'         => $definition->getLabel(),
            'description'  => NameMark::plain($definition->getDescription()),
            'category'     => $definition->getCategory(),
            'source'       => $definition->getOrigin()->value,
            'writesFiles'  => $definition->writesFiles(),
            'requiresPlan' => $definition->requiresPlan(),
            'options'      => $options,
        ];
        if ($presets !== null) {
            $task['presets'] = array_map(
                static fn(TaskPreset $preset): array => ['uid' => $preset->uid, 'name' => $preset->presetName],
                $presets,
            );
        }

        return $task;
    }

    /**
     * @param array<mixed> $field
     * @param array<mixed> $defaults
     * @return array<string, mixed>
     */
    private function option(array $field, array $defaults): array
    {
        $key = Cast::toString($field['key'] ?? '');
        $choices = null;
        if (is_array($field['options'] ?? null)) {
            $choices = [];
            foreach ($field['options'] as $choice) {
                $choices[] = is_array($choice)
                    ? ['value' => Cast::toString($choice['value'] ?? ''), 'label' => Cast::toString($choice['label'] ?? '')]
                    : ['value' => Cast::toString($choice), 'label' => Cast::toString($choice)];
            }
        }

        return [
            'key'         => $key,
            'type'        => self::OPTION_TYPES[Cast::toString($field['type'] ?? '')] ?? 'string',
            'name'        => Cast::toString($field['label'] ?? ''),
            'description' => NameMark::plain(trim(Cast::toString($field['description'] ?? '') . ' ' . Cast::toString($field['warning'] ?? ''))),
            'default'     => $defaults[$key] ?? null,
            'choices'     => $choices,
            'minimum'     => is_numeric($field['min'] ?? null) ? 0 + $field['min'] : null,
            'maximum'     => is_numeric($field['max'] ?? null) ? 0 + $field['max'] : null,
            'unit'        => isset($field['unit']) ? Cast::toString($field['unit']) : null,
        ];
    }
}
