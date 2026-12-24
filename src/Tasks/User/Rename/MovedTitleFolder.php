<?php

declare(strict_types=1);

namespace App\Tasks\User\Rename;

use App\Core\Files\FileTransfer;
use App\Core\Files\MoveNotice;
use App\Core\Files\RemoteRenameWait;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\Result;
use App\Core\Models\ResultStatus;
use App\Core\Process\ProcessIdentity;
use App\Core\Process\WindowsLongPath;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Library\Files\MediaWriteTransaction;
use App\Library\Libraries\Location\MediaLocationMove;
use App\Library\Libraries\Location\MediaLocationMoveRepository;
use App\Library\Rename\OwedTitleFolderMoveRepository;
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
        private readonly ?MoveNotice $moveNotice = null,
        /**
         * Keeps a folder the library could not follow for Finish Stopped Renames. Optional for the tests
         * that need none, and the container names it.
         */
        private readonly ?OwedTitleFolderMoveRepository $owedMoves = null,
    ) {}

    /**
     * Waits until the media manager has moved the folder and this host sees it at its new path, has
     * the library follow it, and then tells the media servers when `$askMediaServers` says so. Every
     * task that has Sonarr or Radarr move a title folder ends here, so the library follows the
     * folder at once, whatever gave it its name.
     *
     * It is a success once the folder is there, whose value says whether the library follows it, false
     * where the database did not take the new path. It is a failure when the media manager could not be
     * asked. A runtime failure says that it had not finished in time, and a file system failure that
     * it finished with the folder where it was, because Sonarr and Radarr put the old path back
     * after a move they could not make. It is a no-op when the media manager finished and this host sees the folder
     * at neither path, as on a share that answers late.
     *
     * A media server is asked about the folder only after this, because a request sent while the old
     * folder is going makes Plex remove the title and add it again, without its added date and
     * collections. The media manager is not asked, because the rename was its own.
     *
     * A `$run` that keeps watch history writes the folder down before the wait, and takes the note
     * back when the media manager finished with the folder still at its old path. A move that did
     * not finish in time keeps its note, because the media manager can still make it.
     *
     * @return Result<bool>|Result<null>
     */
    public function settle(MediaManagerFolderRenamer $renamer, MediaManagerFolderRename $rename, string $oldPath, string $newPath, bool $askMediaServers, ?EpisodeRenameRun $run = null): Result
    {
        // The media manager moves the folder itself, so the run writes both folders down here.
        $this->moveNotice?->beforeFolderMove($oldPath, $newPath, byMediaManager: true);
        $noted = $run?->movingFolder(PathNormalizer::normalize($oldPath), PathNormalizer::normalize($newPath), true);
        if ($noted === false) {
            $this->logger->warning('The data folder took no note of the rename of the title folder ' . LogText::path($oldPath) . ', so its watch history is not put back.', LogCategory::forClass(self::class));
        }
        $arrived = $this->awaitMove($renamer, $rename, $oldPath, $newPath);
        if ($noted === true && !$arrived->isSuccess() && !$arrived->isRuntimeFailure()
            && is_dir(WindowsLongPath::forPhp($oldPath)) && !is_dir(WindowsLongPath::forPhp($newPath))) {
            $run->stayed();
        }
        // getStatus() tells a success from a no-op, which isFailure() does not.
        if ($arrived->getStatus() !== ResultStatus::Success) {
            return $arrived;
        }
        $followed = $this->follow($oldPath, $newPath);
        if ($askMediaServers && $this->broadcaster->mediaServerTakesChanges($oldPath)) {
            $this->broadcaster->afterMediaManagerMovedFolder($oldPath, $newPath);
        }

        return Result::successWithBool(!$followed->isFailure());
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
     * Moves the stored paths, unless a scan that the folder watcher started during the move, or a
     * task that met a file of the new folder, was faster. What stands at the new folder is read in
     * the write, so a move committed a moment before is seen and its rows are not taken a second
     * time. Such a move leaves no title at the old folder, so there is nothing to do, and a file row
     * a scan left there is marked as gone by the scan of that folder. A scan that has only added a
     * title at the new folder merges the two when it ends, because each file of the old one is at
     * the new one, so the rows stay where they are until then, as they do when another title already
     * had that folder: two titles cannot share one. A title merged into this one that still has the
     * new folder is no other title, and it gets the old folder.
     *
     * It says whether it moved stored paths, so false means the library held nothing at the old
     * folder, followed it before, or keeps the old folder for one of the reasons above. It is a failure
     * where the database did not answer or did not take the write, as one that is busy, so the title is
     * still at its old folder and the caller has it followed later, see {@see followLater()}.
     *
     * @return Result<bool>
     */
    public function follow(string $oldPath, string $newPath): Result
    {
        $category = LogCategory::forClass(self::class);
        $move = MediaLocationMove::fromInput($oldPath, $newPath)->log($this->resultHandler, __METHOD__);
        if ($move->isFailure()) {
            return Result::successWithBool(false);
        }

        $location = $move->getValue();
        $rewritten = $this->writeTransaction->run(function () use ($location, $newPath): Result {
            $conflicts = $this->storedPaths->conflictsUnder($newPath, $location->oldPrefix);
            if ($conflicts->isFailure()) {
                return $conflicts;
            }
            $standing = $conflicts->getValue();
            if ($standing['titles'] > 0 || $standing['live_files'] > 0 || $standing['library_paths'] > 0) {
                return Result::noOp('The library holds a title at the new folder already.');
            }

            return $this->storedPaths->rewrite($location);
        });
        if (!$rewritten instanceof Result) {
            $this->logger->error(sprintf('The stored paths under "%s" were not moved to "%s", because the write did not commit.', LogText::path($oldPath), LogText::path($newPath)), $category);
            return Result::databaseFailure('The new path of the title folder was not stored.')->withCategory($category);
        }
        if ($rewritten->getStatus() !== ResultStatus::NoOp) {
            $rewritten->log($this->resultHandler, __METHOD__);
            if ($rewritten->isFailure()) {
                return Result::databaseFailure('The new path of the title folder was not stored.')->withCause($rewritten)->withCategory($category);
            }
            $counts = $rewritten->getValue();

            return Result::successWithBool(is_array($counts) && array_any($counts, static fn(mixed $count): bool => is_int($count) && $count > 0));
        }

        $left = $this->storedPaths->conflictsUnder($oldPath, $newPath)->log($this->resultHandler, __METHOD__);
        if ($left->isSuccess() && $left->getValue()['titles'] === 0) {
            $this->logger->verbose('The title was moved to ' . LogText::path($newPath) . ' already.', $category);
            return Result::successWithBool(false);
        }
        $this->logger->warning(sprintf(
            'The library already holds a title at "%s", so the title at "%s" keeps its stored paths until the next library scan. If both are still in the library after that scan, merge the two titles to bring their files and history together.',
            LogText::path($newPath),
            LogText::path($oldPath),
        ), $category);

        return Result::successWithBool(false);
    }

    /**
     * Has Finish Stopped Renames follow a folder that moved and that {@see follow()} could not store the new
     * path of, for a task that did not write the move down before it. Without it the title would stay at its
     * old folder until the next library scan.
     */
    public function followLater(string $oldPath, string $newPath): void
    {
        $this->owedMoves?->write(PathNormalizer::normalize($oldPath), PathNormalizer::normalize($newPath), new ProcessIdentity(0, ''), time())->log($this->resultHandler, __METHOD__);
    }

    /** Whether the library holds a title at this folder or below it, null when the database did not answer. */
    public function isHeldAt(string $path): ?bool
    {
        $held = $this->storedPaths->conflictsUnder($path)->log($this->resultHandler, __METHOD__);

        return $held->isFailure() ? null : $held->getValue()['titles'] > 0;
    }
}
