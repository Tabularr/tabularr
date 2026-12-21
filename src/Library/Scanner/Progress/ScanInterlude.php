<?php

declare(strict_types=1);

namespace App\Library\Scanner\Progress;

/**
 * A row of the scan's checklist that is no step of its plan: work that runs inside a step, owns
 * no part of the bar, and makes the steps that wait for it wait while it runs. The walk of the
 * folders that changed during a full scan is one, which runs at the end of media info's step,
 * see {@see \App\Library\Scanner\ChangedFolderProgress}.
 *
 * The plan is known before the scan starts, and whether the interlude has work is known only
 * when it begins, so its row is shown only once it begins. It holds its own words and its own
 * count, and the progress reporter draws it.
 */
final class ScanInterlude
{
    /** The units the interlude has done of its total, and their plural noun. A total of 0 shows no count. */
    public int $done = 0;

    public int $total = 0;

    public string $unit = 'files';

    /** What the interlude says it does, and its totals once it ends. */
    public string $note;

    public string $figure = '';

    /** When it began and when its count or note last changed, by the monotonic clock. */
    public float $startedAt = 0.0;

    public float $changedAt = 0.0;

    /** How long it ran, once it ended, or null while it runs. */
    public ?float $elapsed = null;

    /**
     * @param string $key The checklist's key for the row.
     * @param string $label The row's name.
     * @param string $waitNote What a lane that waits for it says, as in `waiting for the folders
     *        that changed during the scan`.
     * @param string $task What Tabularr does while it runs, for "waits for Tabularr to …", as in
     *        `look through the folders that changed during the scan`.
     * @param string $taskDone The same once done, for "once Tabularr has …", as in `looked
     *        through the folders that changed during the scan`.
     */
    public function __construct(
        public readonly string $key,
        public readonly string $label,
        public readonly string $waitNote,
        public readonly string $task,
        public readonly string $taskDone,
        string $note = '',
    ) {
        $this->note = $note;
    }

    public function isRunning(): bool
    {
        return $this->elapsed === null;
    }

    /** The interlude begins at `$now`. */
    public function begin(float $now): void
    {
        $this->startedAt = $now;
        $this->changedAt = $now;
        $this->elapsed = null;
    }

    /**
     * Moves the count of `$unit` to `$done` of `$total`, and the note when `$note` is not ''. A
     * total of 0 leaves the row without a count. Returns whether the count or the note changed.
     */
    public function advance(int $done, int $total, string $note, string $unit, float $now): bool
    {
        $newNote = $note !== '' ? $note : $this->note;
        $total = max(0, $total);
        $changed = $done !== $this->done || $total !== $this->total || $newNote !== $this->note;
        if ($changed) {
            $this->changedAt = $now;
        }
        $this->done = max(0, min($done, $total > 0 ? $total : $done));
        $this->total = $total;
        $this->unit = $unit;
        $this->note = $newNote;

        return $changed;
    }

    /** Ends the interlude at `$now` with `$figure`, its totals, or with `$note` when it has none. */
    public function end(string $figure, string $note, float $now): void
    {
        $this->done = 0;
        $this->total = 0;
        $this->note = $note;
        $this->figure = $figure;
        $this->elapsed = max(0.0, $now - $this->startedAt);
    }
}
