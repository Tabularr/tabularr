<?php

declare(strict_types=1);

namespace App\Tasks\User\Rename;

use App\Core\Models\Result;
use App\Core\Models\ResultStatus;
use App\Core\Utils\DbClock;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\MediaManager\MediaManagerFolderRenamer;
use App\MediaManager\MediaManagerFolderRenamers;
use App\MediaManager\MediaManagerPathRouter;
use App\MediaManager\Models\MediaManagerFolderRename;
use App\MediaManager\TitleFolders\MediaTitleFolderChoice;
use App\MediaManager\TitleFolders\MediaTitleFolderChoiceRepository;

/**
 * Has Sonarr or Radarr move a title folder to a name Tabularr gives it, and keeps that name on
 * purpose, for the Shorten the Title Folder option of Shorten Long Paths for Windows and for the
 * options of Rename Title Folders to Match Media Manager that change the suggested name.
 *
 * The media manager moves the folder with `moveFiles`, so it holds the new path. The new name is
 * kept on purpose before the request is sent, so a run stopped at any point leaves the folder
 * either moved with its name kept or not moved at all, and no later run gives the media manager's
 * own name back. {@see MovedTitleFolder} then waits until this host sees the folder at its new path,
 * has the library follow it, and tells the media servers. The caller holds the folder and its files
 * until the move is done, because another run could otherwise work on a file while it moves.
 */
class KeptTitleFolderMove
{
    public function __construct(
        private readonly MediaManagerPathRouter $router,
        private readonly MediaManagerFolderRenamers $folderRenamers,
        private readonly MediaTitleFolderChoiceRepository $folderChoices,
        private readonly MovedTitleFolder $movedTitleFolder,
        private readonly ResultHandler $resultHandler,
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
     * name for a person, only whether it holds the title. A `$run` that keeps watch history writes
     * the folder down, as {@see MovedTitleFolder::settle()} says.
     *
     * @param (\Closure(string): void)|null $beforeRequest Called with the folder's new path right before the media manager is asked to move it.
     */
    public function move(string $titlePath, string $newName, string $reason, string $manager, bool $dryRun, bool $askMediaServers, ?EpisodeRenameRun $run = null, ?\Closure $beforeRequest = null): KeptTitleFolderMoveResult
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

        $requested = $renamer->moveTitleFolder($titlePath, $newName, $beforeRequest)->log($this->resultHandler, __METHOD__);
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

        return $this->awaitMove($titlePath, $newTitlePath, $manager, $renamer, $rename, $askMediaServers, $run);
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

    /** {@see MovedTitleFolder::followLater()}, for a task that wrote no move down before it asked for it. */
    public function followLater(string $oldPath, string $newPath): void
    {
        $this->movedTitleFolder->followLater($oldPath, $newPath);
    }

    /** Where the folder is once the media manager answered a request that moves it. */
    private function awaitMove(string $titlePath, string $newTitlePath, string $manager, MediaManagerFolderRenamer $renamer, MediaManagerFolderRename $rename, bool $askMediaServers, ?EpisodeRenameRun $run): KeptTitleFolderMoveResult
    {
        $settled = $this->movedTitleFolder->settle($renamer, $rename, $titlePath, $newTitlePath, $askMediaServers, $run)->log($this->resultHandler, __METHOD__);

        return match (true) {
            $settled->isRuntimeFailure()                 => KeptTitleFolderMoveResult::unfinished($manager . ' was asked to move it, and did not finish: ' . $settled->getMessage()),
            $settled->isFileSystemFailure()              => KeptTitleFolderMoveResult::kept($manager . ' finished, and the folder is still at its old path'),
            $settled->isFailure()                        => KeptTitleFolderMoveResult::kept($manager . ' was asked to move it, and did not finish: ' . $settled->getMessage()),
            $settled->getStatus() === ResultStatus::NoOp => KeptTitleFolderMoveResult::kept($manager . ' finished, and the folder is not at its new path'),
            default                                      => KeptTitleFolderMoveResult::moved($newTitlePath, $settled->getValue() !== false),
        };
    }
}
