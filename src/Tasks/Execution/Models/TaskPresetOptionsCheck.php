<?php

declare(strict_types=1);

namespace App\Tasks\Execution\Models;

/** What {@see \App\Tasks\Execution\TaskPresetOptionsValidator} found in a preset's options. */
final readonly class TaskPresetOptionsCheck
{
    public function __construct(
        /** @var array<string, mixed> The options that fit their fields, unchanged. */
        public array $options,
        /** @var list<string> One sentence per option left out, in the order given. */
        public array $problems,
    ) {}

    public function isValid(): bool
    {
        return $this->problems === [];
    }
}
