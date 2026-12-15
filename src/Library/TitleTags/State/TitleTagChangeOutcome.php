<?php

declare(strict_types=1);

namespace App\Library\TitleTags\State;

/**
 * What a batch of changes did: the tags turned on and off, the changes that lost a conflict and
 * changed nothing, and each title whose tags changed.
 */
final readonly class TitleTagChangeOutcome
{
    /** @param list<int> $changedTitleIds */
    public function __construct(
        public int $added = 0,
        public int $removed = 0,
        public int $lostConflicts = 0,
        public array $changedTitleIds = [],
    ) {}

    public function changed(): int
    {
        return $this->added + $this->removed;
    }
}
