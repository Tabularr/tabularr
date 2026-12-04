<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Core\Utils\CountFormatter;

/**
 * The words of a run's path disclosure, which the task dashboard and the task monitor's side
 * panel both show under a run's first paths. A run lists at most
 * {@see \App\Config\SettingsRegistry::TASK_TARGET_PATHS_LISTED} paths, and the rest are counted.
 */
final class TaskPathsDisclosure
{
    /** The control that shows the folded paths, which says so when it cannot show them all. */
    public static function showLabel(int $folded, int $unlisted): string
    {
        $count = CountFormatter::format($folded);

        return $unlisted > 0 ? 'Show ' . $count . ' More Paths' : 'Show All Paths (' . $count . ' More)';
    }

    /** The control that folds the paths again. */
    public static function hideLabel(): string
    {
        return 'Show Fewer Paths';
    }

    /** The line under an expanded list that counts the paths it leaves out. */
    public static function unlistedNote(int $unlisted): string
    {
        return CountFormatter::withNoun($unlisted, 'more path', 'more paths') . ' not listed';
    }
}
