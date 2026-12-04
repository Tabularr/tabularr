<?php

declare(strict_types=1);

namespace App\Tasks\Execution\History;

/** How many of a run's files it could not do its work on, by the state each one settled in. */
final readonly class BlockedFileCounts
{
    public function __construct(
        public int $skipped = 0,
        public int $unchanged = 0,
    ) {}

    public function total(): int
    {
        return $this->skipped + $this->unchanged;
    }
}
