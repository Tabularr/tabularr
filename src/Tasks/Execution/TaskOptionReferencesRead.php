<?php

declare(strict_types=1);

namespace App\Tasks\Execution;

/** A file's task options as {@see TaskOptionReferences} read them here. */
final readonly class TaskOptionReferencesRead
{
    /**
     * @param array<string, mixed> $options the options to store
     * @param list<string> $leftOut one sentence per member a list came without
     * @param string $refusal why the options cannot be used at all, or nothing
     */
    public function __construct(
        public array $options,
        public array $leftOut = [],
        public string $refusal = '',
    ) {}

    public static function refused(string $sentence): self
    {
        return new self([], [], $sentence);
    }
}
