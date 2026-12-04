<?php
declare(strict_types=1);

use App\Web\Config\Icon;
use App\Web\Models\TrashLedgerEntry;
use App\Web\Presenters\TaskLogLink;

/**
 * The task log button for one row of the Settings → Trash ledger.
 *
 * The same control the task monitor draws beside a processed file, pointed at the same
 * endpoint and the same modal. Settings → Trash is where someone goes to ask what
 * happened to a file, so the answer opens from here. `TrashLedgerRepository` resolves
 * which run's log covers the trashing, and a row whose run kept no log gets no button. A
 * backup copy names its own run, and its button goes when that job does.
 *
 * Rendered from all three row states, including the two whose copy is gone. The log
 * outlives the file, and on a row that can no longer be restored it is the only account
 * left of what took it.
 *
 * Its own partial, because trash-table.php includes it from three branches. The request
 * itself is `TaskLogLink`'s, as it is for every other open-log button.
 *
 * @var TrashLedgerEntry $entry The row being rendered, from trash-table.php's loop.
 */

/** @var TrashLedgerEntry $entry */
if (!($entry instanceof TrashLedgerEntry) || !$entry->hasTaskLog()) {
    return;
}
?>
<button type="button" class="btn btn--sm btn--ghost btn--icon" data-row-action="log"
        data-tooltip="Open the task log for this file"
        aria-label="Open the task log for this file"
        <?= TaskLogLink::attributes((int) $entry->logJobId, (int) $entry->mediaFileId, (int) $entry->logFileHistoryId) ?>>
    <?= Icon::ViewLog->html(); ?>
</button>
