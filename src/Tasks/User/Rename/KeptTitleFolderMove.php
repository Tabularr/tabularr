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
use App\Core\Utils\DbClock;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Library\Files\MediaWriteTransaction;
use App\Library\Libraries\Location\MediaLocationMove;
use App\Library\Libraries\Location\MediaLocationMoveRepository;
use App\MediaManager\MediaManagerFolderRenamer;
use App\MediaManager\MediaManagerFolderRenamers;
use App\MediaManager\MediaManagerPathRouter;
use App\MediaManager\Models\MediaManagerFolderRename;
use App\MediaManager\Models\MediaManagerFolderRenameState;
use App\MediaManager\TitleFolders\MediaTitleFolderChoice;
use App\MediaManager\TitleFolders\MediaTitleFolderChoiceRepository;
use App\MediaServer\Notify\LibraryChangeBroadcaster;

/**
 * Has Sonarr or Radarr move a title folder to a name Tabularr gives it, and keeps that name on
 * purpose, for the Shorten the Title Folder option of Shorten Long Paths for Windows and for the
 * options of Rename Title Folders to Match Media Manager that change the suggested name.
 *
 * The media manager moves the folder with `moveFiles`, so it holds the new path. The new name is
 * kept on purpose before the request is sent, so a run stopped at any point leaves the folder
 * either moved with its name kept or not moved at all, and no later run gives the media manager's
 * own name back. The move then waits until this host sees the folder at its new path, moves the
 * stored paths of the title and its files to it, so each keeps its ID and its history, and tells
 * the media servers, which keep each file's watch state and added date.
 */
class KeptTitleFolderMove
{
    public function __construct(
        private readonly MediaManagerPathRouter $router,
        private readonly MediaManagerFolderRenamers $folderRenamers,
        private readonly RemoteRenameWait $remoteRenameWait,
        private readonly LibraryChangeBroadcaster $broadcaster,
        private readonly MediaTitleFolderChoiceRepository $folderChoices,
        private readonly MediaLocationMoveRepository $storedPaths,
        private readonly MediaWriteTransaction $writeTransaction,
        private readonly ResultHandler $resultHandler,
        private readonly LoggerInterface $logger,
    ) {}

    /** The service that moves the title folder at `$titlePath`, or null when no Sonarr or Radarr holds the title. */
    public function renamerFor(string $titlePath): ?MediaManagerFolderRenamer
    {
        $renamer = $this->router->serviceFor($this->folderRenamers, $titlePath, 'moveTitleFolder');

        return $renamer instanceof MediaManagerFolderRenamer ? $renamer : null;
    }

    /**
     * Moves the folder at `$titlePath` to `$newName` and keeps the name for `$reason`, one of the
     * {@see MediaTitleFolderChoice} reasons, or in a dry run asks `$manager`, the media manager's
     * name for a person, only whether it holds the title.
     */
    public function move(string $titlePath, string $newName, string $reason, string $manager, bool $dryRun, bool $askMediaServers): KeptTitleFolderMoveResult
    {
        $titlePath = PathNormalizer::normalize($titlePath);
        $renamer = $this->renamerFor($titlePath);
        if ($renamer === null) {
            return KeptTitleFolderMoveResult::kept('no Sonarr or Radarr holds its title');
        }
        $before = null;
        if (!$dryRun) {
            // The name is kept before the request, so a run stopped after it leaves the folder
            // moved with its name kept. The mark the title had is read first, so a request the
            // media manager answers without moving anything gives it back.
            $found = $this->folderChoices->findForTitlePath($titlePath)->log($this->resultHandler, __METHOD__);
            $kept = $found->isFailure() ? $found : $this->folderChoices->keepGivenName($titlePath, $newName, '', $reason, DbClock::now())->log($this->resultHandler, __METHOD__);
            if ($kept->isFailure()) {
                return KeptTitleFolderMoveResult::kept('Tabularr could not record its new name as one kept on purpose, so it did not ask ' . $manager . ' to move it');
            }
            $before = $found->getValue();
        }

        $requested = $renamer->moveTitleFolder($titlePath, $newName)->log($this->resultHandler, __METHOD__);
        if ($requested->isFailure()) {
            $this->giveBackChoice($titlePath, $newName, $reason, $dryRun, $before);

            return KeptTitleFolderMoveResult::kept($manager . ' did not move it: ' . $requested->getMessage());
        }
        // getStatus() rather than isNoOp(): the isFailure() guard above narrows the Result past a
        // no-op for PHPStan, which then deems the check impossible.
        if ($requested->getStatus() === ResultStatus::NoOp) {
            $this->giveBackChoice($titlePath, $newName, $reason, $dryRun, $before);

            return KeptTitleFolderMoveResult::kept($manager . ' holds its title at another folder');
        }
        $rename = $requested->getValue();
        $newTitlePath = $rename->newTitlePath !== ''
            ? PathNormalizer::normalize($rename->newTitlePath)
            : PathNormalizer::join(dirname($titlePath), $newName);
        if ($dryRun) {
            return KeptTitleFolderMoveResult::planned($newTitlePath);
        }
        if ($rename->managerId !== '') {
            $this->folderChoices->keepGivenName($titlePath, $newName, $rename->managerId, $reason, DbClock::now())->log($this->resultHandler, __METHOD__);
        }

        return $this->awaitMove($titlePath, $newTitlePath, $manager, $renamer, $rename, $askMediaServers);
    }

    /**
     * Gives the title back the mark it had before a real run kept the new name, or no mark when it
     * had none, once the media manager answered without moving the folder. A request it accepted
     * keeps the new name even when the move does not finish in time, because the media manager can
     * still move the folder after the run gives up waiting.
     */
    private function giveBackChoice(string $titlePath, string $newName, string $reason, bool $dryRun, ?MediaTitleFolderChoice $before): void
    {
        if ($dryRun) {
            return;
        }
        $restored = $before === null
            ? $this->folderChoices->forgetGivenName($titlePath, $newName, $reason)
            : $this->folderChoices->keep($before->mediaTitleId, $before->folderName, $before->managerId, $before->keptAt, $before->reason);
        $restored->log($this->resultHandler, __METHOD__);
    }

    /** Where the folder is once the media manager answered a request that moves it. */
    private function awaitMove(string $titlePath, string $newTitlePath, string $manager, MediaManagerFolderRenamer $renamer, MediaManagerFolderRename $rename, bool $askMediaServers): KeptTitleFolderMoveResult
    {
        $sameFolder = FileTransfer::isCaseOnlyRename($titlePath, $newTitlePath);
        if ($rename->state === MediaManagerFolderRenameState::Requested) {
            $done = $renamer->awaitTitleFolderMove($rename)->log($this->resultHandler, __METHOD__);
            // A media manager that took the request and could not be asked whether the move
            // finished may have moved the folder all the same, so the disk decides, because a
            // folder already at its new path is a title whose rows have to follow it. A change of
            // letter case alone shows no difference on a file system that ignores case, so it
            // is kept.
            if (!$done->isSuccess() && ($sameFolder || !$this->remoteRenameWait->seenNow($titlePath, $newTitlePath))) {
                return KeptTitleFolderMoveResult::kept($manager . ' was asked to move it, and did not finish: ' . $done->getMessage());
            }
        }
        $seen = $sameFolder ? is_dir(WindowsLongPath::forPhp($newTitlePath)) : $this->remoteRenameWait->untilSeen($titlePath, $newTitlePath);
        if (!$seen) {
            return KeptTitleFolderMoveResult::kept($manager . ' finished, and the folder is not at its new path');
        }
        $this->moveStoredPaths($titlePath, $newTitlePath);
        if ($askMediaServers && $this->broadcaster->mediaServerTakesChanges($titlePath)) {
            $this->broadcaster->afterMediaManagerMovedFolder($titlePath, $newTitlePath);
        }

        return KeptTitleFolderMoveResult::moved($newTitlePath);
    }

    /**
     * Moves every stored path at or under the old title folder to the new one in one transaction,
     * as a media location move does, so the title, its files, their kept names and their history
     * keep their IDs. It runs before the media servers are told, because a media server's answer
     * about a folder the library does not hold yet would add a second title there. A title that
     * already stands at the new folder, which a scan the folder watcher started can add, keeps the
     * rows where they are, because two titles cannot share one folder, and a warning says so.
     */
    private function moveStoredPaths(string $oldTitlePath, string $newTitlePath): void
    {
        $category = LogCategory::forClass(self::class);
        $move = MediaLocationMove::fromInput($oldTitlePath, $newTitlePath)->log($this->resultHandler, __METHOD__);
        if ($move->isFailure()) {
            return;
        }
        $conflicts = $this->storedPaths->conflictsUnder($newTitlePath)->log($this->resultHandler, __METHOD__);
        if ($conflicts->isFailure()) {
            return;
        }
        $standing = $conflicts->getValue();
        if ($standing['titles'] > 0 || $standing['live_files'] > 0 || $standing['library_paths'] > 0) {
            $this->logger->warning(sprintf(
                'The library already holds a title at "%s", so the title at "%s" keeps its stored paths. Scan & Update the library, or merge the two titles, to bring its files and history together.',
                LogText::path($newTitlePath),
                LogText::path($oldTitlePath),
            ), $category);
            return;
        }

        $location = $move->getValue();
        $rewritten = $this->writeTransaction->run(fn(): Result => $this->storedPaths->rewrite($location));
        if (!$rewritten instanceof Result) {
            $this->logger->error(sprintf('The stored paths under "%s" were not moved to "%s", because the write did not commit.', LogText::path($oldTitlePath), LogText::path($newTitlePath)), $category);
            return;
        }
        $rewritten->log($this->resultHandler, __METHOD__);
    }
}
