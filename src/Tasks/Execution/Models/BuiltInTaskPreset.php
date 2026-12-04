<?php

declare(strict_types=1);

namespace App\Tasks\Execution\Models;

/**
 * A preset a task ships through `#[Task(builtInPresets: …)]`. Its stored key joins the task's
 * key and its own, so two tasks may each declare a preset keyed `standard`.
 */
final readonly class BuiltInTaskPreset
{
    /** A declared key is lowercase kebab case. */
    public const string KEY_PATTERN = '/^[a-z0-9]+(?:-[a-z0-9]+)*$/';

    public function __construct(
        public string $taskKey,
        public string $key,
        public string $name,
        public string $description,
        /** @var array<string, mixed> */
        public array  $options,
        /** @var list<string> The keys of this task's built-ins that left the code and that this one takes the place of. */
        public array  $replaces = [],
    ) {}

    /** The value of `task_presets.builtin_key`, as in `dca621c0:standard`. */
    public function storedKey(): string
    {
        return $this->taskKey . ':' . $this->key;
    }

    /** @return list<string> The stored keys of the built-ins this one takes the place of. */
    public function replacedStoredKeys(): array
    {
        return array_map(fn(string $key): string => $this->taskKey . ':' . $key, $this->replaces);
    }
}
