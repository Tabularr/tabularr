<?php

declare(strict_types=1);

namespace App\Web\Presenters;

/**
 * The wording of the Undo Rename button, which the task history rows and the task
 * monitor's side panel both offer.
 *
 * The button posts through the shared confirm dialog, and `task-monitor.undo-renamed`
 * opens the new run's monitor once it launches.
 */
final class RenameUndoButton
{
    public const string LABEL = 'Undo Rename';

    public const string PRUNED_HINT = 'Undo lasts as long as the list of the run\'s files, which Task Result Retention cleared.';

    /** The confirm dialog's question for a job with `$count` renamed files, the sidecars that followed them aside. */
    public static function question(int $count): string
    {
        return $count === 1
            ? 'Rename 1 file back to its previous name?'
            : 'Rename ' . number_format($count) . ' files back to their previous names?';
    }
}
