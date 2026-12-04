<?php

declare(strict_types=1);

namespace App\Tasks\Execution\Models;

/**
 * A task preset read from a JSON string, checked against its task and given a free name.
 * The preview shows it before saving, and the import returns it with the new preset's id.
 */
final readonly class TaskPresetImport
{
    public function __construct(
        public string $taskKey,
        public string $taskLabel,
        /** The name the JSON carries. */
        public string $name,
        /** The name the preset is saved under, which carries a suffix when the JSON's name is in use. */
        public string $finalName,
        public string $description,
        /** @var array<string, mixed> The options that fit the task, as they are saved. */
        public array $options,
        /** @var list<string> One sentence per option or field left out. */
        public array $problems,
        /** The saved preset's id, or 0 before the import saves it. */
        public int $presetId = 0,
    ) {}

    /** Whether the JSON's name is in use, so the preset takes another. */
    public function isRenamed(): bool
    {
        return $this->finalName !== $this->name;
    }

    public function withPresetId(int $presetId): self
    {
        return new self($this->taskKey, $this->taskLabel, $this->name, $this->finalName, $this->description, $this->options, $this->problems, $presetId);
    }
}
