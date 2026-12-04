<?php

declare(strict_types=1);

namespace App\MediaServer\MetadataLocks;

/** The fields of one item that a run locks or unlocks. */
final readonly class PlannedLock
{
    /** @param non-empty-list<LockField> $fields */
    public function __construct(
        public LockItem $item,
        public array $fields,
    ) {}
}
