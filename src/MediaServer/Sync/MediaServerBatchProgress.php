<?php

declare(strict_types=1);

namespace App\MediaServer\Sync;

use App\Core\Progress\ProgressCount;
use App\Core\Progress\WorkProgressListener;

/**
 * The progress of a read by id that {@see MediaServerSyncPipeline} hands to the adapter in
 * batches, counted onto the whole read.
 *
 * The adapter counts each batch from 0 to the items of that batch in the advances it names
 * `titles`, so a listener would hear "10 of 40" again for every batch. This listener adds the
 * batches already read to each such advance and reports the whole read's items as the total,
 * so the line counts up once, as it did when the read was one batch. Every other advance and
 * every note passes through as it came.
 */
final class MediaServerBatchProgress implements WorkProgressListener
{
    /** The advance detail of a read by id, whose numbers count items. */
    private const string TITLES_DETAIL = 'titles';

    /** The items of the batches read before the one that runs now. */
    private int $before = 0;

    /** The items of the batch that runs now, as its last advance said. */
    private int $current = 0;

    /**
     * @param \Closure(int, int, string=): void $advance The listener's own advance, which hears the counts.
     * @param \Closure(string, float=, ?ProgressCount=): void $note The listener's own note.
     * @param int $total The items of the whole read, one for each title in each library that holds it.
     */
    public function __construct(
        private readonly \Closure $advance,
        private readonly \Closure $note,
        private readonly int $total,
    ) {}

    /** Starts the next batch, after the one before it ended. */
    public function nextBatch(): void
    {
        $this->before += $this->current;
        $this->current = 0;
    }

    public function advance(int $done, int $total, string $detail = ''): void
    {
        if ($detail !== self::TITLES_DETAIL) {
            ($this->advance)($done, $total, $detail);

            return;
        }
        $this->current = max($this->current, $total);
        ($this->advance)($this->before + $done, max($this->total, $this->before + $total), $detail);
    }

    public function note(string $detail, float $unitFraction = 0.0, ?ProgressCount $count = null): void
    {
        ($this->note)($detail, $unitFraction, $count);
    }
}
