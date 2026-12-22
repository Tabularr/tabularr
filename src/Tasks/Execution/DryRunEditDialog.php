<?php

declare(strict_types=1);

namespace App\Tasks\Execution;

use App\Tasks\System\SetEpisodeOrderSystemTask;
use App\Tasks\System\WatchHistoryRestoreSystemTask;
use App\Tasks\User\Manage\DeleteTitle;
use App\Tasks\User\Manage\MoveToTrash;

/**
 * The dialog that Edit Options opens on a dry run, which is the dialog that starts the dry run's
 * task, because only that dialog knows the task's own choices.
 *
 * Run Task starts most tasks. Set Episode Order in Media Servers starts from its own dialog,
 * Restore Watch History from the Restore Watch History dialog of Settings → Backups, and Move to
 * Trash and Delete Title from the Delete dialog. Each opens on the dry run's choices, and nothing
 * runs until the person presses the dialog's own button.
 */
enum DryRunEditDialog: string
{
    case RunTask = 'run-task';
    case SetEpisodeOrder = 'set-episode-order';
    case RestoreWatchHistory = 'watch-history-restore';
    case Delete = 'delete';

    /**
     * The dialog that starts `$taskClass`, or null for a task no dialog starts.
     *
     * @param bool $runTaskStarts Whether Run Task starts the task.
     */
    public static function of(string $taskClass, bool $runTaskStarts): ?self
    {
        return match ($taskClass) {
            SetEpisodeOrderSystemTask::class => self::SetEpisodeOrder,
            WatchHistoryRestoreSystemTask::class => self::RestoreWatchHistory,
            MoveToTrash::class, DeleteTitle::class => self::Delete,
            default => $runTaskStarts ? self::RunTask : null,
        };
    }
}
