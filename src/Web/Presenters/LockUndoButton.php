<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Core\Utils\CountFormatter;
use App\Core\Utils\ListWords;
use App\MediaServer\MetadataLocks\LockedCounts;
use App\MediaServer\MetadataLocks\LockText;

/**
 * The wording of the Undo Lock button, which the task history rows and the task monitor's side panel
 * both offer.
 *
 * The button posts through the shared confirm dialog, and `task-monitor.undo-locked` opens the new
 * run's monitor once it launches.
 */
final class LockUndoButton
{
    public const string LABEL = 'Undo Lock';

    /** The confirm dialog's question, such as "Unlock what this run locked in 35 series and 2 movies?". */
    public static function question(LockedCounts $counts): string
    {
        $of = [
            ...($counts->series > 0 ? [CountFormatter::withNoun($counts->series, 'series', 'series')] : []),
            ...($counts->movies > 0 ? [CountFormatter::withNoun($counts->movies, 'movie', 'movies')] : []),
        ];

        return 'Unlock what this run locked in ' . ListWords::joined($of) . '?';
    }

    /** What undo does, under the question. */
    public static function detail(LockedCounts $counts): string
    {
        return LockText::summary($counts->items, $counts->byField(), 'unlocked', false) . '. Locks that were there before stay. The text stays until each media server\'s next refresh.';
    }
}
