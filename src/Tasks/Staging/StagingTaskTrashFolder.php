<?php

declare(strict_types=1);

namespace App\Tasks\Staging;

use App\Library\Cleanup\TrashFolder;
use App\Tasks\Execution\TaskRegistry;

/**
 * The trash folder of the task that staged an output, which Accept and Reject on the Staged Files
 * page use for every file they move to the trash, so a rejected split lands under
 * `SplitMultiEpisodeFile` beside the originals that task's own runs put there.
 *
 * A row whose task is no longer known, such as a task that a later version retired, has no class
 * to name a folder after, so its files go under {@see FALLBACK}, a folder of their own that still
 * says where they came from.
 */
final class StagingTaskTrashFolder
{
    /** The folder of a staged output whose task no longer exists. */
    public const string FALLBACK = 'StagedFiles';

    public static function of(TaskRegistry $tasks, string $taskKey): TrashFolder
    {
        $className = $tasks->get($taskKey)?->getClassName() ?? '';
        $folder = TrashFolder::of($className);

        return $folder->isUsable() ? $folder : TrashFolder::of(self::FALLBACK);
    }
}
