<?php

declare(strict_types=1);

namespace App\Tasks\Jobs;

/**
 * How many runs are running or waiting to run now, which leaves out every run that waits for its
 * start time as {@see StartTimeWait} decides, and when the first of those starts, so a count that
 * leaves them out is read again then.
 */
final readonly class RunsDueNow
{
    /**
     * @param int $count The runs that are queued, starting, or running, without the runs that wait for their start time.
     * @param int|null $nextStartAt When the first run that waits for its start time starts, as a Unix timestamp, or null when none waits.
     */
    public function __construct(
        public int $count,
        public ?int $nextStartAt = null,
    ) {}

    /** How many milliseconds until the first run that waits for its start time starts, or 0 when none waits. */
    public function msUntilNextStart(int $now): int
    {
        return $this->nextStartAt === null ? 0 : max(1, $this->nextStartAt - $now) * 1000;
    }
}
