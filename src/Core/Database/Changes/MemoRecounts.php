<?php

declare(strict_types=1);

namespace App\Core\Database\Changes;

/**
 * How many kept values this process counted again since the start of the web request it serves,
 * and how many milliseconds those counts took, for the "Slow request detail" line, which then says
 * whether a slow page counted a value that a write had dropped.
 *
 * {@see UntilChangedMemo} and {@see SharedCounts} add each count they run, and the web kernel calls
 * {@see begin()} at the start of each request, because a FrankenPHP worker keeps this object across
 * requests and the tally belongs to one of them.
 */
final class MemoRecounts
{
    private int $count = 0;

    private float $milliseconds = 0.0;

    /** Starts the tally of a new request from zero. */
    public function begin(): void
    {
        $this->count = 0;
        $this->milliseconds = 0.0;
    }

    /** Records one count that took `$milliseconds`. */
    public function add(float $milliseconds): void
    {
        $this->count++;
        $this->milliseconds += max(0.0, $milliseconds);
    }

    /** The counts run since {@see begin()}. */
    public function count(): int
    {
        return $this->count;
    }

    /** The milliseconds the counts since {@see begin()} took together. */
    public function milliseconds(): float
    {
        return $this->milliseconds;
    }
}
