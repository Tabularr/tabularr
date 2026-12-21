<?php

declare(strict_types=1);

namespace App\Core\Database;

use App\Core\Utils\MonotonicClock;

/**
 * Shares the write lock of the main database between a long run of writes and every other writer,
 * such as a page, a task, or the background runner.
 *
 * SQLite gives the lock to whoever asks while nobody holds it, and a writer that waits polls again
 * only every 100 ms or so once it has waited a while, so a run that begins its next transaction as
 * soon as it commits the last one keeps the lock nearly all the time, and the others fail with
 * "database is locked" once their busy timeout has passed. A run that writes in batches asks
 * {@see held()} after each piece of work whether its batch has held the lock long enough, commits
 * then, and calls {@see letOthersIn()} before its next batch, which leaves the lock free a little
 * longer than a waiting writer polls.
 */
class WriteLockTurns
{
    /** How long one batch holds the write lock before it commits, in seconds. */
    public const float HOLD_SECONDS = 0.25;

    /** How long the lock stays free between two batches, longer than the 100 ms a waiting writer sleeps. */
    public const int PAUSE_MICROSECONDS = 120_000;

    public function __construct(private readonly MonotonicClock $clock) {}

    /** The time a batch takes the lock, which {@see held()} measures from. */
    public function begin(): float
    {
        return $this->clock->now();
    }

    /** Whether a batch that took the lock at `$since` has held it long enough to commit and let others in. */
    public function held(float $since): bool
    {
        return $this->clock->now() - $since >= self::HOLD_SECONDS;
    }

    /** Leaves the lock free long enough for a writer that waits to take it. */
    public function letOthersIn(): void
    {
        usleep(self::PAUSE_MICROSECONDS);
    }
}
