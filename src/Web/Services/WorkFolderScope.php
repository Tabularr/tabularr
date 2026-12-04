<?php

declare(strict_types=1);

namespace App\Web\Services;

use App\Web\Models\MediaQueryState;

/** Which libraries a media table request reads, once its work folders and removed libraries are told apart. */
final class WorkFolderScope
{
    private function __construct() {}

    /**
     * Hides every work folder and every removed library from the request, unless it names a
     * work folder with `work_folder_id` or shows a task's results, which are that job's own
     * files. A `work_folder_id` that names no hidden library is dropped, and a hidden library's
     * id in the library scope is removed.
     *
     * @param list<int> $workFolderIds The ids that
     *        {@see \App\Library\Libraries\LibraryRepository::listHiddenLibraryIds()} lists.
     */
    public static function apply(MediaQueryState $state, array $workFolderIds): void
    {
        if ($state->workFolderId !== null && !in_array($state->workFolderId, $workFolderIds, true)) {
            $state->workFolderId = null;
        }
        if ($state->workFolderId !== null) {
            $state->activeLibraryIds = [];
            $state->hiddenLibraryIds = [];

            return;
        }
        $state->activeLibraryIds = array_values(array_diff($state->activeLibraryIds, $workFolderIds));
        $state->hiddenLibraryIds = $state->taskResultJobId !== null ? [] : $workFolderIds;
    }
}
