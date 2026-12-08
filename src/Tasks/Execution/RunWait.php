<?php

declare(strict_types=1);

namespace App\Tasks\Execution;

/**
 * A run's request to wait and look again later as the same run, rather than to end.
 *
 * A task whose work waits for something outside it, such as a title whose files are still
 * being copied, asks for the wait through {@see waitUntil()}. When the task returns, the worker
 * puts the run back in the queue with the time it looks again and the sentence that says why,
 * so the task list keeps one row for the whole wait and shows its result once the wait ends.
 * Nothing else ends the run meanwhile: it holds no worker and no place under Max Parallel
 * Workers, and Stop cancels it as it cancels any run that waits in the queue.
 *
 * The worker tells it at the start of each run whether the run is one that waited, through
 * {@see beginRun()}, so a task and the engine can carry on the run's log and leave out what
 * the first start alone does.
 *
 * It is one instance per process, and {@see beginRun()} clears it, because a worker drains
 * many runs.
 */
final class RunWait
{
    /** When the run looks again, in seconds since the epoch, or null when it asked for no wait. */
    private ?int $until = null;

    /** The sentence that says what the run waits for and when it looks again. */
    private string $line = '';

    /** Whether this run is one that waited and is looking again. */
    private bool $resumed = false;

    /** Clears the request of the last run, and records whether this run is one that waited. */
    public function beginRun(bool $resumed): void
    {
        $this->until = null;
        $this->line = '';
        $this->resumed = $resumed;
    }

    /**
     * Asks the worker to put the run back in the queue until `$until`, with `$line` as the
     * sentence its row shows meanwhile. The last request of a run wins.
     */
    public function waitUntil(int $until, string $line): void
    {
        $this->until = $until;
        $this->line = $line;
    }

    /** Withdraws the request, as for a run that found more to do after asking. */
    public function cancel(): void
    {
        $this->until = null;
        $this->line = '';
    }

    /** When the run looks again, or null when it asked for no wait. */
    public function until(): ?int
    {
        return $this->until;
    }

    /** The sentence its row shows while it waits. */
    public function line(): string
    {
        return $this->line;
    }

    /** Whether this run waited before and is looking again. */
    public function resumed(): bool
    {
        return $this->resumed;
    }
}
