<?php

declare(strict_types=1);

namespace App\Tasks\System;

/**
 * The place of a background duty that works through the files that wait for it, the newest first.
 *
 * It goes down by file id, so a file the duty had to leave is not met again before its next look. A
 * file that a run moves or renames meanwhile gets a new id above the place the walk has reached, and
 * what it waits for moves with it, so before the duty rests the walk goes once more over the ids above
 * the ones it began with, until no file waits there.
 */
final class NewestFirstWalk
{
    /** The next batch starts under this file. */
    public private(set) int $below = PHP_INT_MAX;

    /** Every file up to this one was met. */
    public private(set) int $above = 0;

    /** The newest file of the present walk, or 0 before its first batch. */
    private int $newest = 0;

    /** @param non-empty-list<int> $ids The files of one batch, the newest first. */
    public function took(array $ids): void
    {
        $this->newest = max($this->newest, $ids[0]);
        $this->below = $ids[count($ids) - 1];
    }

    /** Whether to look once more, at the files above those the walk that just ended met. */
    public function goesOn(): bool
    {
        if ($this->newest <= $this->above) {
            $this->startAgain();

            return false;
        }
        $this->above = $this->newest;
        $this->below = PHP_INT_MAX;

        return true;
    }

    /** Begins from the newest file. */
    public function startAgain(): void
    {
        $this->below = PHP_INT_MAX;
        $this->above = 0;
        $this->newest = 0;
    }
}
