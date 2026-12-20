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

    /**
     * Moves files of the title to other episodes and waits, the way Sonarr's Manage Episodes does,
     * which keeps every file where it is with its name. Every file moves in one step, and a file
     * the media manager does not list, or two files sent to one episode, move nothing at all. A
     * runtime failure means the media manager gave no answer and may still move them.
     *
     * @param array<string, list<int>> $moves The media manager's ids of the episodes each file holds, by the file's path.
     * @return Result<mixed>
     */
    public function moveToEpisodes(MediaManagerTitle $title, array $moves): Result;

    /**
     * Whether a command the media manager has not finished may still give files of the title other names,
     * as one a run sent before it was stopped can. A failure means that it did not say.
     *
     * @return Result<bool>
     */
    public function mayStillRename(MediaManagerTitle $title): Result;

    /**
     * Whether the media manager renames files at all, which Sonarr's Rename Episodes in its Media
     * Management settings decides: while it is unchecked, Sonarr's rename preview is empty and its
     * rename gives no file a new name. Null when the media manager did not answer.
     */
    public function renamesFiles(MediaManagerTitle $title): ?bool;
}
