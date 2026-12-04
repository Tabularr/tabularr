<?php

declare(strict_types=1);

namespace Tests\Fixtures\TaskPresets;

use App\Tasks\Contracts\Task;

/**
 * A task that declares built-in presets apart from the real ones. It proves the path from
 * `#[Task(builtInPresets: …)]` to the stored rows. See `BuiltInPresetContractTest`.
 */
#[Task(
    key: 'f1c7e0a1',
    label: 'Fixture Built-In Task',
    writesFiles: false,
    optionsSchema: [
        ['key' => 'merge_lines', 'type' => 'checkbox', 'label' => 'Merge Lines'],
        ['key' => 'line_length', 'type' => 'number', 'label' => 'Line Length', 'min' => 10, 'max' => 80],
        ['key' => 'shape', 'type' => 'select', 'label' => 'Shape', 'options' => [['value' => 'wide', 'label' => 'Wide'], ['value' => 'tall', 'label' => 'Tall']]],
        ['key' => 'languages', 'type' => 'tag-input', 'label' => 'Languages'],
    ],
    builtInPresets: self::BUILT_IN_PRESETS,
)]
final class BuiltInPresetFixtureTask
{
    public const array BUILT_IN_PRESETS = [
        [
            'key'         => 'standard',
            'name'        => 'Fixture Standard',
            'description' => 'Repairs only, with every line as authored.',
            'options'     => ['merge_lines' => false, 'line_length' => 42],
        ],
        [
            'key'         => 'one-line',
            'name'        => 'Fixture One Line',
            'description' => 'Shapes each subtitle toward one wide line.',
            'options'     => ['merge_lines' => true, 'shape' => 'wide', 'languages' => ['en'], 'dry_run' => true],
        ],
    ];
}
