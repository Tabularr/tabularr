<?php

declare(strict_types=1);

namespace App\Library\TitleTags\State;

/**
 * What one connection's read found: the links it read, the tags it turned on and off here, the
 * removals that lost to a later addition, and each title whose tags changed.
 */
final readonly class TitleTagReadOutcome
{
    /** @param list<int> $changedTitleIds */
    public function __construct(
        public int $links = 0,
        public int $added = 0,
        public int $removed = 0,
        public int $lostConflicts = 0,
        public array $changedTitleIds = [],
    ) {}
}
