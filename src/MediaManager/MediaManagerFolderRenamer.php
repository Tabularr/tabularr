<?php

declare(strict_types=1);

namespace App\MediaManager;

use App\Connections\Registry\ConnectionPort;
use App\Core\Models\Result;
use App\MediaManager\Models\MediaManagerFolderRename;
use App\MediaManager\Models\MediaManagerFolderSuggestion;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;

/**
 * Renames a title folder to the name its media manager suggests, with the media manager moving
 * the files.
 *
 * {@see MediaManagerFolderRenamers} holds one service per type whose titles the rename task
 * asks. A service may answer that a title of its kind keeps its folder.
 */
interface MediaManagerFolderRenamer extends ConnectionPort
{
    /**
     * Returns the suggested folder and whether a rename is requested. A no-op says the media
     * manager holds the title's item at another folder, so a copy asks nothing. A failure names
     * what prevents the request.
     *
     * @param list<TaskRunFile> $taskRunFiles The title's files in this run.
     * @param (\Closure(string): void)|null $beforeRequest Called with the folder's new path right before the request that moves it is sent, and never where none is sent.
     * @return Result<MediaManagerFolderRename>
     */
    public function renameTitleFolder(string $titlePath, array $taskRunFiles, ?\Closure $beforeRequest = null): Result;

    /**
     * Asks the media manager to move the title's folder to `$folderName` in the same parent
     * folder, a name Tabularr chose rather than the one its folder format gives, and answers as
     * {@see renameTitleFolder()} does. A dry run sends nothing. The answer carries the ID the media
     * manager holds the title under, as `tvdb-81189`.
     *
     * @param (\Closure(string): void)|null $beforeRequest As in {@see renameTitleFolder()}.
     * @return Result<MediaManagerFolderRename>
     */
    public function moveTitleFolder(string $titlePath, string $folderName, ?\Closure $beforeRequest = null): Result;

    /**
     * Waits until the media manager says it has done the move of a requested rename. A failure
     * says the move failed, was not found, or did not finish in time, and the folder may be
     * anywhere. A success is the media manager's word, and the disk says whether it moved.
     *
     * @return Result<mixed>
     */
    public function awaitTitleFolderMove(MediaManagerFolderRename $rename): Result;

    /**
     * Returns the folder the media manager suggests for the title and the id it holds, and
     * sends the media manager nothing. A no-op with {@see MediaManagerNoItemReason::HeldAtAnotherFolder}
     * is a copy. Any other no-op or an invalid argument says the media manager does not hold
     * the title, and a failure says the request went unanswered.
     *
     * @return Result<MediaManagerFolderSuggestion>
     */
    public function suggestTitleFolder(string $titlePath): Result;
}
