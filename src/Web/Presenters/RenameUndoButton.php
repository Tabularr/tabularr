<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Core\Utils\NameMark;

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

    /** The button's name for a run whose Undo moves files back to the folders they came from, as for Move Episodes into Season Folders. */
    public const string MOVE_LABEL = 'Undo Move';

    public const string PRUNED_HINT = 'Undo lasts as long as the list of the run\'s files, which ' . NameMark::OPEN . 'Task Result Retention' . NameMark::CLOSE . ' cleared.';

    /** The button's name: Undo Move for a run whose Undo moves files back to their folders, and Undo Rename for any other. */
    public static function label(bool $moves): string
    {
        return $moves ? self::MOVE_LABEL : self::LABEL;
    }

    /**
     * The confirm dialog's question for a job with `$count` renamed or moved files, the sidecars that
     * followed them aside. `$moves` asks it of a run whose files kept their names and changed folders.
     */
    public static function question(int $count, bool $moves = false): string
    {
        if ($moves) {
            return $count === 1
                ? 'Move 1 file back to the folder it came from?'
                : 'Move ' . number_format($count) . ' files back to the folders they came from?';
        }

        return $count === 1
            ? 'Rename 1 file back to its previous name?'
            : 'Rename ' . number_format($count) . ' files back to their previous names?';
    }
}
