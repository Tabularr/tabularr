<?php

declare(strict_types=1);

namespace App\Tasks\Batch\Processors;

use App\Core\Files\FileTransfer;
use App\Core\Files\TransferOptions;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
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
use App\Tasks\Results\TaskResultRepository;
use App\Tasks\User\Rename\RenameMoveList;

/**
 * Brings the sidecars of a run that ended between a video and its sidecars to the video, at the
 * start of the next run of a task that writes files.
 *
 * A task writes a video's sidecar moves down before the video moves, see
 * {@see SidecarFiles::writeDown()}, and deletes them once the sidecars followed. A row whose
 * process is gone names a run that was stopped in between. When its video is at the new name,
 * each sidecar still at its old name moves to the name the row gives it, unless another file has
 * that name, which nothing ever overwrites. A video that is not at its new name never moved, or
 * moved again since, so its sidecars are left where they are, and so are sidecars whose old name
 * a video has again, because they are that video's now. A run that recorded the video's move for
 * Undo gets the sidecar moves recorded with it, so Undo brings the sidecars back with the video,
 * and the library rows of the video and the sidecars follow them, see {@see StoppedMoveLibraryRows}.
 *
 * A row that cannot be finished now stays for a later run: its folder cannot be listed, as on a
 * share that is away, a sidecar could not be moved, as one that another program holds open on
 * Windows cannot, or a media manager may still move the video of a row a run handed over. The
 * first run that finds this notes the time, and a row that stayed unfinished for
 * {@see GIVE_UP_DAYS} days is dropped with a warning that names the sidecars it leaves.
 *
 * It runs before the run finds its files, so a sidecar is back with its video before the run
 * decides which files are sidecars.
 */
class StoppedSidecarMoves
{
    /** How many days a row that cannot be finished stays, so one whose folder is gone for good does not stay forever. */
    public const int GIVE_UP_DAYS = 30;

    /** @var array<string, list<string>|null> The names in each folder this pass listed, null for one it could not list. */
    private array $listed = [];

    /**
     * @param ?\Closure(ProcessIdentity): ProcessPresence $presenceOf Reads whether the process that wrote a row runs, {@see ProcessIdentity::presence()} by default.
     * @param ?\Closure(): int $now The Unix time now, {@see time()} by default.
     */
    public function __construct(
        private readonly OwedSidecarMoveRepository $owedMoves,
        private readonly SidecarFiles              $sidecarFiles,
        private readonly FileTransfer              $fileTransfer,
        private readonly TaskResultRepository      $taskResults,
        private readonly StoppedMoveLibraryRows    $libraryRows,
        private readonly ResultHandler             $resultHandler,
        private readonly LoggerInterface           $logger,
        private readonly ?\Closure                 $presenceOf = null,
        private readonly ?\Closure                 $now = null,
    ) {}

    /** Makes the moves of every stopped run, and gives how many sidecars it moved. */
    public function finish(): int
    {
        $rows = $this->owedMoves->all()->log($this->resultHandler, __METHOD__);
        if ($rows->isFailure() || $rows->getValue() === []) {
            return 0;
        }
        $this->listed = [];
        $self = null;
        $moved = 0;
        foreach ($rows->getValue() as $owed) {
            // A run that is still at work moves its own sidecars.
            if (($this->presenceOf ?? static fn(ProcessIdentity $writer): ProcessPresence => $writer->presence())($owed->writer) !== ProcessPresence::Gone) {
                continue;
            }
            $self ??= ProcessIdentity::current();
            $taken = $this->owedMoves->takeOver($owed->id, $owed->writer, $self)->log($this->resultHandler, __METHOD__);
            if ($taken->isFailure() || !$taken->getValue()) {
                continue;
            }
            $landed = $this->carryOn($owed);
            $moved += $landed['moved'];
            if ($landed['finished'] || $this->givenUp($owed)) {
                $this->owedMoves->delete($owed->id)->log($this->resultHandler, __METHOD__);
                continue;
            }
            if ($landed['why'] !== null && $owed->unfinishedSince < 1) {
                $this->logger->info(sprintf(
                    'The sidecars of %s did not reach the video at %s yet, because %s, so a later run of a task that changes files moves them, for up to %d days: %s.',
                    $owed->videoPath,
                    $owed->newVideoPath,
                    $landed['why'],
                    self::GIVE_UP_DAYS,
                    implode(', ', array_map(static fn(SidecarMove $move): string => $move->oldPath, $owed->moves)),
                ), LogCategory::forClass(self::class));
            }
            // The row goes back to the process that wrote it, which has ended, so the next run takes
            // it over again, and a row a run handed over stays one.
            $this->owedMoves->markUnfinished($owed->id, $this->now())->log($this->resultHandler, __METHOD__);
            $this->owedMoves->takeOver($owed->id, $self, $owed->writer)->log($this->resultHandler, __METHOD__);
        }

        return $moved;
    }

    /**
     * Whether a row that cannot be finished now stayed unfinished for {@see GIVE_UP_DAYS} days, in
     * which case it is logged with the sidecars it leaves at the old name of their video.
     */
    private function givenUp(OwedSidecarMoves $owed): bool
    {
        if ($owed->unfinishedSince < 1 || $this->now() - $owed->unfinishedSince < self::GIVE_UP_DAYS * 86_400) {
            return false;
        }
        $this->logger->warning(sprintf(
            'Tabularr stopped trying to move the sidecars of %s beside the video at %s, because it could not move them for %d days, so they stay where they are: %s.',
            $owed->videoPath,
            $owed->newVideoPath,
            self::GIVE_UP_DAYS,
            implode(', ', array_map(static fn(SidecarMove $move): string => $move->oldPath, $owed->moves)),
        ), LogCategory::forClass(self::class));

        return true;
    }

    private function now(): int
    {
        return $this->now !== null ? ($this->now)() : time();
    }

    /**
     * Moves the sidecars of one row that are still owed a move, and gives how many moved, whether
     * the row is finished, and why not. A row is not finished when a folder cannot be listed now,
     * when a sidecar could not be moved, or when a media manager may still move the video of a row
     * a run handed over, so the row stays for a later run. The reason is null for that last wait,
     * which is no fault a person needs to read about.
     *
     * @return array{moved: int, finished: bool, why: ?string}
     */
    private function carryOn(OwedSidecarMoves $owed): array
    {
        $videoNames = $this->names(dirname($owed->newVideoPath));
        $oldNames = $this->names(dirname($owed->videoPath));
        // A video's old folder that is gone, as a move that emptied it removes it, holds no sidecar.
        if ($videoNames === null || ($oldNames === null && is_dir(WindowsLongPath::forPhp(dirname($owed->videoPath))))) {
            return ['moved' => 0, 'finished' => false, 'why' => 'the folder ' . dirname($videoNames === null ? $owed->newVideoPath : $owed->videoPath) . ' cannot be read now'];
        }
        $oldNames ??= [];
        $atNewName = in_array(basename($owed->newVideoPath), $videoNames, true);
        $atOldName = in_array(basename($owed->videoPath), $oldNames, true);
        if ($owed->isHandedOver() && $atOldName && !$atNewName) {
            $this->logger->debug('The sidecars of ' . $owed->videoPath . ' wait, because the media manager may still rename the video to ' . $owed->newVideoPath . '.', LogCategory::forClass(self::class));

            return ['moved' => 0, 'finished' => false, 'why' => null];
        }
        if (!$atNewName || $atOldName) {
            $this->logger->debug('The sidecars of ' . $owed->videoPath . ' stay, because the video is not at ' . $owed->newVideoPath . ' or a video has its old name again.', LogCategory::forClass(self::class));

            return ['moved' => 0, 'finished' => true, 'why' => null];
        }
        $this->libraryRows->follow($owed->videoPath, $owed->newVideoPath);

        $landed = [];
        $made = [];
        $failed = false;
        foreach ($owed->moves as $move) {
            if (!$this->isAt($move->oldPath, $move->isFolder)) {
                // The stopped run moved it before it ended, so only Undo's list and the library may lack it.
                if ($this->isAt($move->newPath, $move->isFolder)) {
                    $made[] = $move;
                }
                continue;
            }
            if ($this->sidecarFiles->isTaken($move)) {
                $this->logger->warning('The sidecar ' . $move->oldPath . ' stays, because ' . $move->newPath . ' is taken.', LogCategory::forClass(self::class));
                continue;
            }
            if ($this->transfer($move)->log($this->resultHandler, __METHOD__)->isFailure()) {
                // A file another program holds open, or a share that went away, may let go by the next run.
                $failed = true;
                continue;
            }
            $this->logger->info('Moved ' . $move->oldPath . ', which a stopped run left at the old name of its video, to ' . $move->newPath . ' beside the video.', LogCategory::forClass(self::class));
            $landed[] = $move;
        }
        $this->recordForUndo($owed, [...$made, ...$landed]);
        foreach ([...$made, ...$landed] as $move) {
            if (!$move->isFolder) {
                $this->libraryRows->follow($move->oldPath, $move->newPath);
            }
        }

        return ['moved' => count($landed), 'finished' => !$failed, 'why' => $failed ? 'a sidecar could not be moved now' : null];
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
            : $this->fileTransfer->move($move->oldPath, $move->newPath, new TransferOptions(preserveMtime: true, label: 'move-sidecar'));
    }

    /**
     * Records the sidecar moves in the Undo list of the run that recorded the video's move, so
     * Undo moves them back with the video. A move that list already names is not recorded again.
     *
     * @param list<SidecarMove> $moves
     */
    private function recordForUndo(OwedSidecarMoves $owed, array $moves): void
    {
        if ($moves === []) {
            return;
        }
        $items = $this->taskResults->groupListItemsStartingWith(RenameMoveList::GROUP_KEY, RenameMoveList::LIST_KEY, 'old_path', $owed->videoPath)->log($this->resultHandler, __METHOD__);
        if ($items->isFailure()) {
            return;
        }
        $video = null;
        foreach ($items->getValue() as $row) {
            if (Cast::toString($row['item']['old_path'] ?? '') === $owed->videoPath && Cast::toString($row['item']['new_path'] ?? '') === $owed->newVideoPath
                && !isset($row['item'][RenameMoveList::SIDECAR_OF_KEY])) {
                $video = $row;
            }
        }
        if ($video === null) {
            return;
        }
        foreach ($moves as $move) {
            $recorded = $this->taskResults->groupListItemsStartingWith(RenameMoveList::GROUP_KEY, RenameMoveList::LIST_KEY, 'old_path', $move->oldPath)->log($this->resultHandler, __METHOD__);
            if ($recorded->isFailure() || array_any($recorded->getValue(), static fn(array $row): bool => $row['job_id'] === $video['job_id']
                && Cast::toString($row['item']['new_path'] ?? '') === $move->newPath && Cast::toString($row['item'][RenameMoveList::SIDECAR_OF_KEY] ?? '') === $owed->newVideoPath)) {
                continue;
            }
            $this->taskResults->appendToGroupList($video['job_id'], RenameMoveList::GROUP_KEY, RenameMoveList::LIST_KEY, [
                'old_path' => $move->oldPath,
                'new_path' => $move->newPath,
                RenameMoveList::SIDECAR_OF_KEY => $owed->newVideoPath,
            ])->log($this->resultHandler, __METHOD__);
        }
    }

    /** Whether the folder lists the file or folder by exactly this name, so a name another case of it answers for does not count. */
    private function isAt(string $path, bool $isFolder): bool
    {
        if ($isFolder) {
            return is_dir(WindowsLongPath::forPhp($path)) && !is_link(WindowsLongPath::forPhp($path));
        }

        return in_array(basename($path), $this->names(dirname($path)) ?? [], true);
    }

    /** @return list<string>|null */
    private function names(string $folder): ?array
    {
        $folder = PathNormalizer::normalize($folder);
        if (!array_key_exists($folder, $this->listed)) {
            // A folder that is not there, as on a share that is not mounted now, or that cannot be
            // listed is asked again by a later run.
            $names = is_dir(WindowsLongPath::forPhp($folder)) ? $this->sidecarFiles->folderNames($folder)->log($this->resultHandler, __METHOD__) : null;
            $this->listed[$folder] = $names !== null && $names->isSuccess() ? $names->getValue() : null;
        }

        return $this->listed[$folder];
    }
}
