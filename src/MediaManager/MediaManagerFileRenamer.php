<?php

declare(strict_types=1);

namespace App\MediaManager;

use App\Connections\Registry\ConnectionPort;
use App\Core\Models\Result;
use App\MediaManager\Models\MediaManagerFileRename;
use App\MediaManager\Models\MediaManagerRenameAdjustments;
use App\MediaManager\Models\MediaManagerTitle;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;

/**
 * Previews and applies the file names a media manager suggests for one title.
 *
 * {@see MediaManagerFileRenamers} holds one service per type that suggests names. A rename
 * resolves its title and rescans it through {@see MediaManagerTitleRescan}, so a type served
 * here is served there too, and a run skips a title whose type lacks either.
 */
interface MediaManagerFileRenamer extends ConnectionPort
{
    /**
     * The rename or skip for each of the given files that needs one, keyed by the file's path.
     * A file the media manager would leave as it is has no entry.
     *
     * @param list<TaskRunFile> $taskRunFiles
     * @param bool $verifyCurrent Whether to refuse a suggestion the media manager made before it read the file's current size and languages.
     * @return Result<array<string, MediaManagerFileRename>>
     */
    public function planRenames(
        MediaManagerTitle             $title,
        array                         $taskRunFiles,
        MediaManagerRenameAdjustments $adjustments,
        bool                          $verifyCurrent,
    ): Result;

    /**
     * Renames these files of the title to the suggested names and waits. A runtime failure
     * means the media manager gave no answer and may still rename them.
     *
     * @param list<int> $fileIds The media manager's file ids.
     * @return Result<mixed>
     */
    public function renameAndWait(MediaManagerTitle $title, array $fileIds): Result;
}
