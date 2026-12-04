<?php

declare(strict_types=1);

namespace App\MediaServer\MetadataLocks;

/** What one run locked and the app still knows as its own. */
final readonly class LockedCounts
{
    /**
     * @param int $series The series it locked something of.
     * @param int $movies The movies it locked something of.
     * @param array<string, int> $items How many items of each kind it locked something of, by kind.
     */
    public function __construct(
        public int $series,
        public int $movies,
        public int $titles,
        public int $summaries,
        public array $items = [],
    ) {}

    /** @return array<string, int> */
    public function byField(): array
    {
        return [LockField::Title->value => $this->titles, LockField::Summary->value => $this->summaries];
    }
}
