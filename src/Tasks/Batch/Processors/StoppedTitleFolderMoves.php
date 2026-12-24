<?php

declare(strict_types=1);

namespace App\Tasks\Batch\Processors;

use App\Config\SettingsRegistry;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Process\ProcessIdentity;
use App\Core\Process\WindowsLongPath;
use App\Core\Utils\ResultHandler;
use App\Library\Rename\OwedTitleFolderMove;
use App\Library\Rename\OwedTitleFolderMoveRepository;
use App\Library\Rename\StoppedRename;
use App\Tasks\User\Rename\MovedTitleFolder;
use App\Tasks\User\Rename\RenameMoveList;

/**
 * Has the library follow a title folder that Sonarr or Radarr moved for a run of Rename Title Folders to
 * Match Media Manager that was stopped before the library had the folder's new path.
 *
 * The run writes each move down before it asks for it, see {@see begin()}, and deletes the row once the
 * title has its new folder in the library, see {@see end()}. A row whose process is gone is finished by
 * what the disk shows: a folder that moved gives the title, its files, and their history the new path,
 * as {@see MovedTitleFolder::follow()} does in the run itself, and the row of one that has not moved after
 * {@see SettingsRegistry::STOPPED_FOLDER_MOVE_LOOKS} looks is deleted. Sonarr, Radarr, and the media servers are asked nothing. The row waits while the library
 * folder does not answer or is not there, while the database does not take the new path, and while
 * both folders are there and the library holds no title at the new one, as when Sonarr or Radarr copies
 * the folder file by file. A folder at neither path was moved again or deleted, which is for the next
 * library scan to find, so its row goes.
 */
class StoppedTitleFolderMoves
{
    public function __construct(
        private readonly OwedTitleFolderMoveRepository $moves,
        private readonly StoppedRenameFolders          $folders,
        private readonly MovedTitleFolder              $titleFolders,
        private readonly ResultHandler                 $resultHandler,
        private readonly LoggerInterface               $logger,
    ) {}

    /** Writes down that this process is about to ask for the move, and gives the row's id, or 0 when it could not. */
    public function begin(string $oldPath, string $newPath): int
    {
        $written = $this->moves->write($oldPath, $newPath, ProcessIdentity::current(), time(), $this->folders->libraryFoldersOf($oldPath))->log($this->resultHandler, __METHOD__);

        return $written->isSuccess() ? $written->getValue() : 0;
    }

    /**
     * Ends the row {@see begin()} wrote: it goes once the library has followed the folder. A move the run
     * did not see through, because Sonarr or Radarr had not finished it, the database did not take the new
     * path, or the run threw, is handed on with
     * no process, because the worker may go on to other runs for a long time.
     */
    public function end(int $id, bool $isFollowed): void
    {
        if ($id > 0) {
            ($isFollowed ? $this->moves->rows->delete($id) : $this->moves->rows->takeOver($id, ProcessIdentity::current(), new ProcessIdentity(0, '')))->log($this->resultHandler, __METHOD__);
        }
    }

    /**
     * Finishes the row of each run that was stopped.
     *
     * @param \Closure(ProcessIdentity): bool $isGone Whether the process that wrote a row has ended.
     */
    public function finish(StoppedRenamePass $pass, \Closure $isGone): void
    {
        $rows = $this->moves->all()->log($this->resultHandler, __METHOD__);
        $self = null;
        foreach ($rows->isSuccess() ? $rows->getValue() : [] as $move) {
            if (!$move->note->isDue($pass->now) || !$isGone($move->writer)) {
                continue;
            }
            $self ??= ProcessIdentity::current();
            $taken = $this->moves->rows->takeOver($move->id, $move->writer, $self)->log($this->resultHandler, __METHOD__);
            if ($taken->isFailure() || !$taken->getValue()) {
                continue;
            }
            $away = $this->folders->whyLibraryAway([dirname($move->oldPath)], $move->note, [$move->oldPath, $move->newPath]);
            if ($away !== null) {
                $this->wait($pass, $move, $away, $self);
                continue;
            }
            $made = RenameMoveList::folderMoveOnDisk(['old_path' => $move->oldPath, 'new_path' => $move->newPath]);
            if ($made === null && is_dir(WindowsLongPath::forPhp($move->oldPath)) && is_dir(WindowsLongPath::forPhp($move->newPath)) && $this->titleFolders->isHeldAt($move->newPath) !== true) {
                $this->wait($pass, $move, OwedTitleFolderMove::WHY_BOTH_THERE, $self);
                continue;
            }
            if ($made === false && $move->note->tries + 1 < SettingsRegistry::STOPPED_FOLDER_MOVE_LOOKS) {
                // Nothing is wrong yet, so nobody is told, and the next look comes later than this one.
                $this->moves->rows->waits($move->id, $move->note, '', $pass->now)->log($this->resultHandler, __METHOD__);
                $this->moves->rows->takeOver($move->id, $self, $move->writer)->log($this->resultHandler, __METHOD__);
                continue;
            }
            $followed = $made === true ? $this->titleFolders->follow($move->oldPath, $move->newPath) : null;
            if ($followed?->isFailure() === true) {
                $this->wait($pass, $move, OwedTitleFolderMove::WHY_DATABASE, $self);
                continue;
            }
            if ($followed?->getValue() === true) {
                $pass->renames[] = new StoppedRename($move->note->jobId, [], 0, null, true, false, [], true, [$move->oldPath => $move->newPath]);
                $this->logger->info(sprintf(
                    'Run #%d was stopped before the library had the new path of the title folder %s, so the library has it now: %s.',
                    $move->note->jobId,
                    LogText::path($move->oldPath),
                    LogText::path($move->newPath),
                ), LogCategory::forClass(self::class));
            }
            $pass->ends[] = function () use ($move): void {
                $this->moves->rows->delete($move->id)->log($this->resultHandler, __METHOD__);
            };
        }
    }

    /** Leaves the row for a later attempt, given back to the process that wrote it, which has ended, so that attempt takes it over again. */
    private function wait(StoppedRenamePass $pass, OwedTitleFolderMove $move, string $why, ProcessIdentity $self): void
    {
        $isNews = $why !== $move->note->why;
        $pass->renames[] = new StoppedRename($move->note->jobId, [], 0, $why, $isNews, false, [], true, [$move->oldPath => $move->newPath]);
        if ($isNews) {
            $this->logger->info('The library does not have the new path of the title folder ' . LogText::path($move->oldPath) . ' yet, because ' . $why . '. Tabularr tries again by itself.', LogCategory::forClass(self::class));
        }
        $this->moves->rows->waits($move->id, $move->note, $why, $pass->now)->log($this->resultHandler, __METHOD__);
        $this->moves->rows->takeOver($move->id, $self, $move->writer)->log($this->resultHandler, __METHOD__);
    }
}
