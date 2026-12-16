<?php

declare(strict_types=1);

namespace App\Tasks\User\Rename;

use App\Core\Files\FileTransfer;
use App\Core\Files\RemoteRenameWait;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\Result;
use App\Core\Models\ResultStatus;
use App\Core\Process\WindowsLongPath;
use App\Core\Utils\ResultHandler;
use App\Library\Files\MediaWriteTransaction;
use App\Library\Libraries\Location\MediaLocationMove;
use App\Library\Libraries\Location\MediaLocationMoveRepository;
use App\MediaManager\MediaManagerFolderRenamer;
use App\MediaManager\Models\MediaManagerFolderRename;
use App\MediaManager\Models\MediaManagerFolderRenameState;
use App\MediaServer\Notify\LibraryChangeBroadcaster;

/**
 * Has the library follow a title folder that a task renamed, itself or through Sonarr or Radarr.
 *
 * Every stored path at or under the old folder gets the new one in one transaction, as a media
 * location move does, so the title, its files, their kept names, and their history keep their IDs,
 * and a run that has a file of the title in its list finds it at the new folder by its ID. It runs
 * before a media server is told, because a media server's answer about a folder the library does
 * not hold yet would add a second title there.
 */
class MovedTitleFolder
{
    public function __construct(
        private readonly MediaLocationMoveRepository $storedPaths,
        private readonly MediaWriteTransaction $writeTransaction,
        private readonly RemoteRenameWait $remoteRenameWait,
        private readonly LibraryChangeBroadcaster $broadcaster,
        private readonly ResultHandler $resultHandler,
        private readonly LoggerInterface $logger,
    ) {}

    /**
     * Waits until the media manager has moved the folder and this host sees it at its new path, has
     * the library follow it, and then tells the media servers when `$askMediaServers` says so. Every
     * task that has Sonarr or Radarr move a title folder ends here, so the library follows the
     * folder at once, whatever gave it its name.
     *
     * It is a success once the folder is there, and a failure when the media manager could not be
     * asked. A runtime failure says that it had not finished in time, and a file system failure that
     * it finished with the folder where it was, because Sonarr and Radarr put the old path back
     * after a move they could not make. It is a no-op when the media manager finished and this host sees the folder
     * at neither path, as on a share that answers late.
     *
     * A media server is asked about the folder only after this, because a request sent while the old
     * folder is going makes Plex remove the title and add it again, without its added date and
     * collections. The media manager is not asked, because the rename was its own.
     *
     * @return Result<null>
     */
    public function settle(MediaManagerFolderRenamer $renamer, MediaManagerFolderRename $rename, string $oldPath, string $newPath, bool $askMediaServers): Result
    {
        $arrived = $this->awaitMove($renamer, $rename, $oldPath, $newPath);
        // getStatus() tells a success from a no-op, which isFailure() does not.
        if ($arrived->getStatus() !== ResultStatus::Success) {
            return $arrived;
        }
        $this->follow($oldPath, $newPath);
        if ($askMediaServers && $this->broadcaster->mediaServerTakesChanges($oldPath)) {
            $this->broadcaster->afterMediaManagerMovedFolder($oldPath, $newPath);
        }

        return Result::success();
    }

    /** @return Result<null> Whether the folder is at its new path, as {@see settle()} answers. */
    private function awaitMove(MediaManagerFolderRenamer $renamer, MediaManagerFolderRename $rename, string $oldPath, string $newPath): Result
    {
        $sameFolder = FileTransfer::isCaseOnlyRename($oldPath, $newPath);
        if ($rename->state === MediaManagerFolderRenameState::Requested) {
            $moved = $renamer->awaitTitleFolderMove($rename)->log($this->resultHandler, __METHOD__);
            // A media manager that could not be asked whether the move finished may have moved the
            // folder all the same, so the disk decides, because the library has to follow a folder
            // that is already at its new path. A change of letter case alone shows no difference on
            // a file system that ignores case, so it counts as not moved.
            if (!$moved->isSuccess()) {
                return !$sameFolder && $this->remoteRenameWait->seenNow($oldPath, $newPath)
                    ? Result::success()
                    : ($moved->isRuntimeFailure() ? Result::runtimeFailure($moved->getMessage()) : Result::commandFailure($moved->getMessage()));
            }
        }
        if ($sameFolder ? is_dir(WindowsLongPath::forPhp($newPath)) : $this->remoteRenameWait->untilSeen($oldPath, $newPath)) {
            return Result::success();
        }

        return is_dir(WindowsLongPath::forPhp($oldPath))
            ? Result::fileSystemFailure('The media manager finished, and the folder is still at its old path.')
            : Result::noOp('The media manager finished, and the folder is not at its new path.');
    }

    /**
     * Moves the stored paths, unless a scan that the folder watcher started during the move was
     * faster. A scan that moved the title itself leaves nothing at the old folder, so there is nothing
     * to do. One that has only added a title at the new folder merges the two when it ends, because
     * each file of the old one is at the new one, so the rows stay where they are until then, as they
     * do when another title already had that folder: two titles cannot share one.
     */
    public function follow(string $oldPath, string $newPath): void
    {
        $category = LogCategory::forClass(self::class);
        $move = MediaLocationMove::fromInput($oldPath, $newPath)->log($this->resultHandler, __METHOD__);
        if ($move->isFailure()) {
            return;
        }
        $conflicts = $this->storedPaths->conflictsUnder($newPath)->log($this->resultHandler, __METHOD__);
        if ($conflicts->isFailure()) {
            return;
        }
        if (self::holdsAny($conflicts->getValue())) {
            $left = $this->storedPaths->conflictsUnder($oldPath)->log($this->resultHandler, __METHOD__);
            if ($left->isSuccess() && !self::holdsAny($left->getValue())) {
                $this->logger->verbose('A library scan has moved the title to ' . LogText::path($newPath) . ' already.', $category);
                return;
            }
            $this->logger->warning(sprintf(
                'The library already holds a title at "%s", so the title at "%s" keeps its stored paths until the next library scan. If both are still in the library after that scan, merge the two titles to bring their files and history together.',
                LogText::path($newPath),
                LogText::path($oldPath),
            ), $category);
            return;
        }

        $location = $move->getValue();
        $rewritten = $this->writeTransaction->run(fn(): Result => $this->storedPaths->rewrite($location));
        if (!$rewritten instanceof Result) {
            $this->logger->error(sprintf('The stored paths under "%s" were not moved to "%s", because the write did not commit.', LogText::path($oldPath), LogText::path($newPath)), $category);
            return;
        }
        $rewritten->log($this->resultHandler, __METHOD__);
    }

    /** @param array{live_files: int, titles: int, library_paths: int} $standing */
    private static function holdsAny(array $standing): bool
    {
        return $standing['titles'] > 0 || $standing['live_files'] > 0 || $standing['library_paths'] > 0;
    }
}
