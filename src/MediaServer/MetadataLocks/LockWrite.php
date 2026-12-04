<?php

declare(strict_types=1);

namespace App\MediaServer\MetadataLocks;

use App\Core\Models\Result;

/** What a write of locks came to. */
final readonly class LockWrite
{
    /**
     * @param array<string, int> $done Fields that are as asked now, by field.
     * @param int $left Fields that are not.
     * @param string $withdrawn Why the run may not go on, '' while it may.
     * @param int $changed Fields among them whose text changed as they were locked.
     * @param Result<mixed>|null $failure Why it ended early.
     * @param array<string, string> $items The kind of each item a field of which is as asked now, by its id.
     */
    public function __construct(
        public array $done,
        public int $left,
        public string $withdrawn = '',
        public ?Result $failure = null,
        public int $changed = 0,
        public array $items = [],
    ) {}

    /** @return array<string, int> how many items of each kind a field of which is as asked now */
    public function itemCounts(): array
    {
        return array_count_values($this->items);
    }
}
