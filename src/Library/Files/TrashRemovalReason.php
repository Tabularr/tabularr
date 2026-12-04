<?php

declare(strict_types=1);

namespace App\Library\Files;

/**
 * The canonical constants for `media_file_trash_entries.deleted_reason`, which says why a trash copy
 * stopped being in the trash.
 *
 * It mirrors {@see DeleteReason}'s style and answers a different question. `deleted_reason` says
 * why the library row was retired, and this says what became of the bytes the retirement parked
 * in the trash directory. A row can carry `deleted_reason = 'processed'`, because a task rewrote
 * the file, and `deleted_reason = 'expired'`, because the retention sweeper later deleted the
 * copy, at the same time, and both facts matter to someone asking where a file went.
 *
 * The invariant is that `deleted_at IS NULL`, `deleted_reason IS NULL` and the ledger believing
 * the copy is still in the trash are the same state. Never set one without the other, because
 * every read-path guard tests `deleted_at` alone and a reason without a timestamp is invisible
 * to all of them.
 */
final class TrashRemovalReason
{
    /** The retention sweeper unlinked the copy once it aged past `tasks.trash.retention_days`. */
    public const string EXPIRED = 'expired';

    /** The user emptied the tracked copy from Settings, Trash. */
    public const string EMPTIED = 'emptied';

    /**
     * A ledger-driven pass found the copy already gone, because the trash was emptied by hand
     * or something outside the app moved it. Nothing this app did removed those bytes.
     */
    public const string MISSING = 'missing';

    /**
     * The user forgot the copy from Settings, Trash while its trash folder was not reachable,
     * as for a drive gone for good. Nothing was deleted, so the bytes stay wherever that drive is.
     */
    public const string FORGOTTEN = 'forgotten';

    /** The file was put back in place and is live again, so the copy is no longer in trash. */
    public const string RESTORED = 'restored';

    /**
     * Backfilled by the V71 migration step for history that predates the durable ledger, where
     * the app knows the file was trashed and nothing recorded when the copy left. It renders as
     * no longer restorable and shows no removal date, because the backfilled `deleted_at` is a
     * floor, the soft-delete time, rather than a cleanup date, and presenting it as one would
     * invent a fact.
     */
    public const string UNKNOWN = 'unknown';
}
