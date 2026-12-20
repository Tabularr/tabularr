<?php

declare(strict_types=1);

namespace App\Library\Scanner;

/**
 * Publishes per-file row update events, so the browser table lights up without re-querying the
 * database while a scan or task runs.
 *
 * | Event | When it fires |
 * |---|---|
 * | `file.scanning` | Work starts for a file, and the status icon spins. |
 * | `row.mutation` replace | Every per-file stage finished for a file already in the browser DOM, and the browser swaps the existing row partial. |
 * | `row.mutation` replace_many | The same for many files at once, past the per-file threshold. |
 * | `row.mutation` insert | A new database row exists, for a new file, a rename or move target, or a restore, and the browser fetches and inserts it. |
 * | `row.mutation` remove | A live row was soft-deleted during scan reconciliation, as missing, replaced or moved. |
 * | `file.status` | Drained on a fixed interval, by default 5 s, with what the scan's read of a file came to. |
 *
 * A `file.status` payload carries an array of file_ids, one status string, what the scan did, and
 * the scan's job id.
 * A row update never carries a status, because a file whose values changed is not a file the scan
 * worked on.
 *
 * An implementation chooses the topics its delivery mechanism needs, whether a Mercure topic,
 * an in-process listener or nothing.
 */
interface RowUpdatePublisher
{
    /** The scan read the file's media info. */
    public const string STATUS_COMPLETED = 'completed';

    /** The scan could not read the file's media info. */
    public const string STATUS_FAILED = 'failed';

    /** What the row of a file says the scan did, by its status. */
    public const array STATUS_TEXT = [
        self::STATUS_COMPLETED => 'Read MediaInfo',
        self::STATUS_FAILED    => 'MediaInfo could not be read',
    ];

    /** The scan has no result for the file, so its row shows what it showed before the scan. */
    public const string STATUS_NO_RESULT = 'idle';

    /** Announces that work has begun on this file, and the UI shows a spinning icon. */
    public function publishFileScanning(int $mediaFileId): void;

    /**
     * Announces that every per-file pipeline stage is complete for this file, so the browser
     * fetches the updated row partial and swaps the row. It is called only when the row is
     * already in the browser DOM.
     */
    public function publishFileUpdated(int $mediaFileId): void;

    /**
     * Announces that a new database row exists, for a new file, a rename or move target, or a
     * restore. The row is not in the browser DOM, so the browser fetches and inserts it into
     * the table.
     */
    public function publishFileInserted(int $mediaFileId): void;

    /**
     * Announces the new database rows a walk added, handed over together. An implementation
     * that batches sends them all in batches when they pass its per-file limit, so a first
     * scan's files are not announced one by one up to that limit.
     *
     * @param list<int> $mediaFileIds
     */
    public function publishFilesInserted(array $mediaFileIds): void;

    /**
     * Announces that this media_file_id left the live set, and the browser removes the stale
     * row when it is rendered. `$leftFolder` is the folder the file is gone from, whose row
     * goes with the last of its files.
     */
    public function publishFileRemoved(int $mediaFileId, ?string $leftFolder = null): void;

    /**
     * Queues a file_id under a status bucket for the next batch flush.
     *
     * @param string $status one of the STATUS_ constants
     */
    public function queueStatus(int $mediaFileId, string $status): void;

    /**
     * Flushes the buffered batched updates. An implementation also flushes when the configured
     * interval elapses on any call.
     */
    public function flush(): void;

    /**
     * The scan job this publisher emits for, or the empty string when it emits nothing.
     *
     * A parallel scan's lane children publish no row of their own. They report their titles
     * back, and the parent publishes them under this id once every lane has finished.
     */
    public function scanJobId(): string;
}
