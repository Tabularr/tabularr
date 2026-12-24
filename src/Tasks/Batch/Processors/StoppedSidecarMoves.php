<?php

declare(strict_types=1);

namespace App\Tasks\Batch\Processors;

use App\Core\Files\FileTransfer;
use App\Core\Files\TransferOptions;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\Result;
use App\Core\Process\ProcessIdentity;
use App\Core\Process\ProcessPresence;
use App\Core\Process\WindowsLongPath;
use App\Core\Utils\Cast;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Library\Rename\OwedSidecarMoveRepository;
use App\Library\Rename\OwedSidecarMoves;
use App\Library\Rename\SidecarFiles;
use App\Library\Rename\SidecarMove;
use App\Library\Rename\StoppedRename;
use App\Library\Rename\WhyNotRenamed;
use App\MediaManager\UnfinishedManagerRenames;
use App\Tasks\Results\TaskResultRepository;
use App\Tasks\User\Rename\RenameMoveList;

/**
 * Finishes the renames and moves of runs that were stopped in the middle of one.
 *
 * A task writes a video's sidecar moves down before the video moves, see
 * {@see SidecarFiles::writeDown()}, and deletes them once the sidecars followed. A row whose
 * process is gone names a run that was stopped in between. When its video is at the new name,
 * each sidecar still at its old name moves to the name the row gives it, unless another file has
 * that name, which nothing ever overwrites. A video that is not at its new name never moved, or
 * moved again since, so its sidecars are left where they are, and so are sidecars whose old name
 * a video has again, because they are that video's now. The stopped run's list for Undo gets what
 * was moved, see {@see StoppedRunRecord}, so Undo brings the sidecars back with the video, and the
 * library rows of the video and the sidecars follow them, see {@see StoppedMoveLibraryRows}. The files
 * a stopped run left trading names get their names after that, see {@see StoppedNameTrades}, and the
 * library rows of every other rename the stopped run made follow last, from its list for Undo, see
 * {@see StoppedRunLists}. A title folder that Sonarr or Radarr moved for a stopped run is followed at the
 * end, see {@see StoppedTitleFolderMoves}.
 *
 * {@see \App\Tasks\System\FinishStoppedRenamesSystemTask} runs it within seconds of the stop. A run
 * of a task that writes files runs it too before it finds its files, so a sidecar is back with its
 * video before the run decides which files are sidecars. The row names its process, so only one of
 * them finishes it.
 *
 * A row that cannot be finished now stays for a later attempt: its folder is away, as with a share
 * that is not connected, a sidecar could not be moved, as one that another program holds open on
 * Windows cannot, or a media manager may still rename the video. Nothing is given up on.
 */
class StoppedSidecarMoves
{
    /** @var array<string, list<string>|null> The names in each folder this pass listed, null for one it could not list. */
    private array $listed = [];

    private StoppedRenamePass $pass;

    /**
     * @param ?\Closure(ProcessIdentity): ProcessPresence $presenceOf Reads whether the process that wrote a row runs.
     * @param ?\Closure(): int $now The Unix time now, {@see time()} by default.
     */
    public function __construct(
        private readonly OwedSidecarMoveRepository $owedMoves,
        private readonly SidecarFiles              $sidecarFiles,
        private readonly FileTransfer              $fileTransfer,
        private readonly TaskResultRepository      $taskResults,
        private readonly StoppedRunRecord          $runRecord,
        private readonly StoppedMoveLibraryRows    $libraryRows,
        private readonly StoppedRenameFolders      $folders,
        private readonly UnfinishedManagerRenames  $managerRenames,
        private readonly ResultHandler             $resultHandler,
        private readonly LoggerInterface           $logger,
        private readonly StoppedMoveUpdates        $updates,
        private readonly StoppedNameTrades         $nameTrades,
        private readonly StoppedRunLists           $runLists,
        private readonly StoppedTitleFolderMoves   $titleFolderMoves,
        private readonly ?\Closure                 $presenceOf = null,
        private readonly ?\Closure                 $now = null,
    ) {
        $this->pass = new StoppedRenamePass(0);
    }

    /**
     * Finishes what every stopped run left, and gives what became of each rename. The media managers
     * and the media servers of a stopped run that asks connections to rescan hear of what moved, as
     * they would have from that run, and an open Media Table hears of each library row that followed
     * its file, as for the run `$jobId`. {@see leftOut()} then names the files this run leaves out of
     * its own. `$dueOnly` leaves a row alone whose next attempt is not due yet.
     *
     * @return list<StoppedRename>
     */
    public function finish(int $jobId = 0, bool $dueOnly = false): array
    {
        $this->listed = [];
        $pass = $this->pass = $this->newPass($dueOnly);
        $self = null;
        $inTrades = $this->nameTrades->members();
        $isGone = fn(ProcessIdentity $writer): bool => ($this->presenceOf ?? StoppedWriters::presenceOf(...))($writer) === ProcessPresence::Gone;
        // A file a case-only rename left at its temporary name gets its new name first, so its sidecars
        // and its library row find it there.
        $this->runLists->finishCaseRenames($pass, $inTrades, $isGone);
        $rows = $this->owedMoves->all()->log($this->resultHandler, __METHOD__);
        foreach ($rows->isSuccess() ? $rows->getValue() : [] as $owed) {
            // A run that is still at work moves its own sidecars, so this run leaves its files be.
            if (!$this->isGone($owed)) {
                $this->leaveHeldOut($owed);
                continue;
            }
            $sidecars = array_map(static fn(SidecarMove $move): string => $move->oldPath, $owed->moves);
            if ($dueOnly && !$owed->note->isDue($pass->now)) {
                $pass->leaveOut($sidecars);
                continue;
            }
            $self ??= ProcessIdentity::current();
            $taken = $this->owedMoves->rows->takeOver($owed->id, $owed->writer, $self)->log($this->resultHandler, __METHOD__);
            if ($taken->isFailure() || !$taken->getValue()) {
                // Another run that started at the same moment took the row and moves them now.
                $this->leaveHeldOut($owed);
                continue;
            }
            $why = $this->carryOn($owed, in_array($owed->videoPath, $inTrades, true));
            if ($why === null) {
                $pass->ends[] = function () use ($owed): void {
                    $this->owedMoves->rows->delete($owed->id)->log($this->resultHandler, __METHOD__);
                };
                continue;
            }
            // The sidecars still owed a move are no files of this run, as a waiting row's are not.
            $isNews = $why !== $owed->note->why;
            $pass->leaveOut($sidecars);
            $pass->renames[] = new StoppedRename($owed->note->jobId, [$owed->videoPath => $owed->newVideoPath], 0, $why, $isNews, false);
            if ($isNews) {
                $this->logger->info(sprintf(
                    'The sidecars of %s did not reach the video at %s yet, because %s. Tabularr tries again by itself: %s.',
                    LogText::path($owed->videoPath),
                    LogText::path($owed->newVideoPath),
                    $why,
                    implode(', ', $sidecars),
                ), LogCategory::forClass(self::class));
            }
            // The row goes back to the process that wrote it, which has ended, so the next attempt takes
            // it over again, and a row a run handed over stays one.
            $this->owedMoves->rows->waits($owed->id, $owed->note, $why, $pass->now)->log($this->resultHandler, __METHOD__);
            $this->owedMoves->rows->takeOver($owed->id, $self, $owed->writer)->log($this->resultHandler, __METHOD__);
        }
        $this->nameTrades->finish($pass);
        // Once every sidecar and trade is finished, because a file the list names may be one of theirs.
        $this->runLists->finish($pass, $inTrades, $isGone);
        $this->titleFolderMoves->finish($pass, $isGone);
        if ($pass->changes !== [] || $pass->facts !== []) {
            $this->updates->send($pass->changes, $pass->facts, $jobId);
        }
        foreach ($pass->ends as $end) {
            $end();
        }

        return $pass->renames;
    }

    /**
     * Writes down that the run of job `$jobId` of the task `$taskClass` may rename files from here on, when
     * the task writes an Undo list, see {@see StoppedRunLists::begin()}.
     *
     * @param class-string $taskClass
     */
    public function beginRun(int $jobId, string $taskClass): void
    {
        $this->runLists->begin($jobId, $taskClass);
    }

    /** Ends what {@see beginRun()} wrote, as a run that ended whole or one that threw, see {@see StoppedRunLists::end()}. */
    public function endRun(bool $isWhole): void
    {
        $this->runLists->end($isWhole);
    }

    private function newPass(bool $dueOnly): StoppedRenamePass
    {
        return new StoppedRenamePass($this->now !== null ? ($this->now)() : time(), $dueOnly);
    }

    /**
     * Names in the run's log, for a dry run, each move a stopped run left that the real run would
     * make before it lists its files, and leaves those sidecars out of the dry run's files, as
     * {@see leftOut()} names them, because the real run finds them beside their video. Nothing
     * moves, and every row stays as it is.
     */
    public function wouldFinish(): void
    {
        $pass = $this->pass = $this->newPass(false);
        $this->nameTrades->wouldFinish($pass);
        $rows = $this->owedMoves->all()->log($this->resultHandler, __METHOD__);
        if ($rows->isFailure()) {
            return;
        }
        $this->listed = [];
        foreach ($rows->getValue() as $owed) {
            if (!$this->isGone($owed)) {
                $this->leaveHeldOut($owed);
                continue;
            }
            $state = $this->stateOf($owed, false);
            if ($state['state'] === 'stay') {
                continue;
            }
            foreach ($owed->moves as $move) {
                if ($state['state'] === 'wait' || !$this->isAt($move->oldPath, $move->isFolder)) {
                    $pass->leaveOut($state['state'] === 'wait' ? [$move->oldPath] : []);
                    continue;
                }
                if ($this->sidecarFiles->isTaken($move)) {
                    continue;
                }
                $this->logger->info('Would move ' . LogText::path($move->oldPath) . ', which a stopped run left at the old name of its video, to ' . LogText::path($move->newPath) . ' beside the video, before this run\'s own files.', LogCategory::forClass(self::class));
                $pass->leaveOut([$move->oldPath]);
            }
        }
    }

    /**
     * The files and folders the last {@see finish()} or {@see wouldFinish()} leaves out of the run's
     * own files: every path a row that another live run holds names, and each sidecar a row still
     * owes a move, in the order the rows name them. A folder stands for every file below it.
     *
     * @return list<string>
     */
    public function leftOut(): array
    {
        return $this->pass->leftOut;
    }

    /**
     * Leaves out every file a row that another live run holds names, and says so in the run's log,
     * because a run that finds nothing else to do would otherwise end with no word of why.
     */
    private function leaveHeldOut(OwedSidecarMoves $owed): void
    {
        $this->pass->leaveOut(self::pathsOf($owed));
        $this->logger->info(sprintf(
            'Another run is moving the sidecars of %s that a stopped run left at %s, so this run leaves the video and those sidecars out of its own files.',
            LogText::path($owed->newVideoPath),
            LogText::path($owed->videoPath),
        ), LogCategory::forClass(self::class));
    }

    /**
     * The video's path before and after, and each sidecar's, which are a run's to move while it
     * holds the row.
     *
     * @return list<string>
     */
    private static function pathsOf(OwedSidecarMoves $owed): array
    {
        $paths = [$owed->videoPath, $owed->newVideoPath];
        foreach ($owed->moves as $move) {
            $paths[] = $move->oldPath;
            $paths[] = $move->newPath;
        }

        return $paths;
    }

    /** Whether the process that wrote the row has ended, so no run moves its sidecars now. */
    private function isGone(OwedSidecarMoves $owed): bool
    {
        return ($this->presenceOf ?? StoppedWriters::presenceOf(...))($owed->writer) === ProcessPresence::Gone;
    }

    /**
     * What a row needs now: `wait` while a folder is away, or while a media manager may still rename
     * the video, `stay` when the video never moved or a video has its old name again, so its sidecars
     * are left where they are, and `move` when the video is at its new name. A dry run does not ask the
     * media manager, so such a video waits there.
     *
     * @return array{state: 'wait'|'stay'|'move', why: string}
     */
    private function stateOf(OwedSidecarMoves $owed, bool $asksMediaManager = true): array
    {
        $away = $this->folders->whyAway([dirname($owed->videoPath), dirname($owed->newVideoPath)], $owed->note, self::pathsOf($owed));
        if ($away !== null) {
            return ['state' => 'wait', 'why' => $away];
        }
        foreach ([$owed->newVideoPath, $owed->videoPath] as $path) {
            if ($this->names(dirname($path)) === null && is_dir(WindowsLongPath::forPhp(dirname($path)))) {
                return ['state' => 'wait', 'why' => 'the folder ' . LogText::path(dirname($path)) . ' cannot be read now'];
            }
        }
        $atNewName = $this->isAt($owed->newVideoPath, false);
        $atOldName = $this->isAt($owed->videoPath, false);
        if ($owed->mayStillMove() && $atOldName && !$atNewName) {
            $why = $asksMediaManager ? $this->managerRenames->whyWait($owed->videoPath) : 'the media manager may still rename the video';
            if ($why !== null) {
                return ['state' => 'wait', 'why' => $why];
            }
            // The media manager may have made its last rename between the listing and its answer.
            $this->listed = [];
            $atNewName = $this->isAt($owed->newVideoPath, false);
            $atOldName = $this->isAt($owed->videoPath, false);
        }
        if (!$atNewName || $atOldName) {
            $this->logger->debug('The sidecars of ' . LogText::path($owed->videoPath) . ' stay, because the video is not at ' . LogText::path($owed->newVideoPath) . ' or a video has its old name again.', LogCategory::forClass(self::class));

            return ['state' => 'stay', 'why' => ''];
        }

        return ['state' => 'move', 'why' => ''];
    }

    /**
     * Moves the sidecars of one row that are still owed a move, and has the library, the run's own
     * records, and the connections follow. Gives why the row is not finished, or null when it is. It is
     * not when it waits, as {@see stateOf()} says, or when a sidecar could not be moved. Where the video is
     * in a trade of names, `$isInTrade`, the trade has them follow once every file of it has its name,
     * because the library lists another of its files at the video's new path until then.
     */
    private function carryOn(OwedSidecarMoves $owed, bool $isInTrade): ?string
    {
        $state = $this->stateOf($owed);
        if ($state['state'] !== 'move') {
            return $state['state'] === 'stay' ? null : $state['why'];
        }
        $fact = $isInTrade ? null : $this->libraryRows->follow($owed->videoPath, $owed->newVideoPath);
        $facts = $fact === null ? [] : [$fact];
        $made = [];
        $landed = 0;
        $why = null;
        foreach ($owed->moves as $move) {
            if (!$this->isAt($move->oldPath, $move->isFolder)) {
                // The stopped run moved it before it ended, so only Undo's list and the library may lack it.
                if ($this->isAt($move->newPath, $move->isFolder)) {
                    $made[] = $move;
                }
                continue;
            }
            // A move to another disk that was stopped leaves the file at both paths.
            $isHalfMoved = !$move->isFolder && dirname($move->oldPath) !== dirname($move->newPath) && $this->fileTransfer->isStoppedMove($move->oldPath, $move->newPath);
            if (!$isHalfMoved && $this->sidecarFiles->isTaken($move)) {
                $this->logger->warning('The sidecar ' . LogText::path($move->oldPath) . ' stays, because ' . LogText::path($move->newPath) . ' is taken.', LogCategory::forClass(self::class));
                continue;
            }
            $moved = ($isHalfMoved
                ? $this->fileTransfer->finishStoppedMove($move->oldPath, $move->newPath, self::transferOptions())
                : $this->transfer($move))->log($this->resultHandler, __METHOD__);
            if ($moved->isFailure()) {
                // A file another program holds open, or a share that went away, may let go by the next attempt.
                $why ??= WhyNotRenamed::of($move->oldPath, $moved);
                continue;
            }
            $this->logger->info('Moved ' . LogText::path($move->oldPath) . ', which a stopped run left at the old name of its video, to ' . LogText::path($move->newPath) . ' beside the video.', LogCategory::forClass(self::class));
            $made[] = $move;
            $landed++;
        }
        if ($isInTrade) {
            return $why;
        }
        $this->recordForUndo($owed, $made);
        // The stopped run told no connection of the video's move, nor of any sidecar's.
        $changes = [['kind' => 'file', 'oldPath' => $owed->videoPath, 'newPath' => $owed->newVideoPath]];
        foreach ($made as $move) {
            $changes[] = ['kind' => $move->isFolder ? 'folder' : 'file', 'oldPath' => $move->oldPath, 'newPath' => $move->newPath];
            // A folder's files have library rows of their own, as the subtitles in a folder in Subs do.
            foreach ($move->isFolder ? SidecarFiles::filesOf($move) : [$move->oldPath => $move->newPath] as $oldPath => $newPath) {
                $fact = $this->libraryRows->follow($oldPath, $newPath);
                if ($fact !== null) {
                    $facts[] = $fact;
                }
            }
        }
        array_push($this->pass->facts, ...$facts);
        if ($owed->note->asks) {
            array_push($this->pass->changes, ...$changes);
        }
        if ($landed > 0 || $facts !== []) {
            $this->pass->renames[] = new StoppedRename($owed->note->jobId, [$owed->videoPath => $owed->newVideoPath], count($made), null, true, false);
        }

        return $why;
    }

    /** @return Result<mixed> */
    private function transfer(SidecarMove $move): Result
    {
        if (dirname($move->oldPath) === dirname($move->newPath)) {
            return $move->isFolder ? $this->fileTransfer->renameFolder($move->oldPath, $move->newPath) : $this->fileTransfer->rename($move->oldPath, $move->newPath);
        }
        $folder = $this->fileTransfer->createDirectory(dirname($move->newPath))->log($this->resultHandler, __METHOD__);
        if ($folder->isFailure()) {
            return $folder;
        }

        return $move->isFolder
            ? $this->fileTransfer->renameFolder($move->oldPath, $move->newPath)
            : $this->fileTransfer->move($move->oldPath, $move->newPath, self::transferOptions());
    }

    private static function transferOptions(): TransferOptions
    {
        return new TransferOptions(preserveMtime: true, label: 'move-sidecar');
    }

    /**
     * Writes the moves down with the run that moved the video, so its Undo moves the sidecars back with
     * the video. A row of an earlier version of Tabularr names no run, and the one whose list names the
     * video's move is the one that made it.
     *
     * @param list<SidecarMove> $moves
     */
    private function recordForUndo(OwedSidecarMoves $owed, array $moves): void
    {
        $jobId = $owed->note->jobId;
        if ($jobId < 1) {
            $items = $this->taskResults->groupListItemsStartingWith(RenameMoveList::GROUP_KEY, RenameMoveList::LIST_KEY, 'old_path', $owed->videoPath)->log($this->resultHandler, __METHOD__);
            foreach ($items->isSuccess() ? $items->getValue() : [] as $row) {
                if (Cast::toString($row['item']['old_path'] ?? '') === $owed->videoPath && Cast::toString($row['item']['new_path'] ?? '') === $owed->newVideoPath
                    && !isset($row['item'][RenameMoveList::SIDECAR_OF_KEY])) {
                    $jobId = $row['job_id'];
                }
            }
        }
        $this->runRecord->write($jobId, $owed->note, [$owed->videoPath => $owed->newVideoPath], [$owed->videoPath => $moves], false);
    }

    /** Whether the folder lists the file or folder by exactly this name, so a name another case of it answers for does not count. */
    private function isAt(string $path, bool $isFolder): bool
    {
        if ($isFolder) {
            return !is_link(WindowsLongPath::forPhp($path)) && $this->fileTransfer->isThere($path);
        }

        return in_array(basename($path), $this->names(dirname($path)) ?? [], true);
    }

    /** @return list<string>|null */
    private function names(string $folder): ?array
    {
        $folder = PathNormalizer::normalize($folder);
        if (!array_key_exists($folder, $this->listed)) {
            // A folder that is not there, as on a share that is not mounted now, or that cannot be
            // listed is asked again by a later attempt.
            $names = is_dir(WindowsLongPath::forPhp($folder)) ? $this->sidecarFiles->folderNames($folder)->log($this->resultHandler, __METHOD__) : null;
            $this->listed[$folder] = $names !== null && $names->isSuccess() ? $names->getValue() : null;
        }

        return $this->listed[$folder];
    }
}
