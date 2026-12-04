<?php

declare(strict_types=1);

namespace App\Realtime\RowMutation;

/**
 * Classifies every row-level DOM mutation the browser must perform.
 *
 * String-backed, so it serializes into a Mercure JSON payload. The JS handler
 * row-mutation.js switches on this value to pick the DOM operation.
 */
enum RowAction: string
{
    /** Swap an existing row for refreshed data under the same media_file_id. */
    case Replace = 'replace';

    /**
     * Refresh several existing rows at once. A bulk update past the per-file threshold sends it,
     * so the table shows fresh values without one event per file.
     */
    case ReplaceMany = 'replace_many';

    /** Insert a new row at its sorted position. */
    case Insert = 'insert';

    /** Remove a row from the DOM entirely. */
    case Remove = 'remove';

    /**
     * Insert a new row and remove the old one, under different media_file_ids. Used by
     * convert and rename tasks, where the output file replaces the input.
     */
    case AddRemove = 'add_remove';

    /**
     * Insert several new rows at their sorted positions in one DOM pass. A scan sends it for
     * the files it adds past the per-file threshold.
     */
    case InsertMany = 'insert_many';

    /**
     * Insert several new rows and remove one old row in one DOM pass. Used when a single
     * input file is replaced by several outputs.
     */
    case AddRemoveMany = 'add_remove_many';
}
