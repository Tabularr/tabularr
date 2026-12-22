<?php

declare(strict_types=1);

namespace App\Library\Files;

use App\Config\Registry\LibraryRegistry;
use App\Core\Files\FileStamp;
use App\Core\Files\FileTransfer;
use App\Core\Files\PathAnswer;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Process\WindowsLongPath;
use App\Core\Utils\DbClock;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Library\Cleanup\RegenerableFileDataCleaner;
use App\Library\Cleanup\TrashFileMover;
use App\Library\Cleanup\TrashLocations;

/**
 * Records a move into the trash whose owner ended before any ledger recorded it, from what the
 * disk shows now. It deletes no file but a copy of a subtitle track that a run kept for a change
 * of its video and that is of no use because the run ended before the change.
 *
 * A copy that is not in the trash was never moved, so its record is taken back. A file held for
 * a title that a Delete Title run did not remove goes back where it was, so the title is as it
 * was. So does a file an install or a restore moved aside for a file that never took its name.
 * A file that left its place in a library that answers, while the library still lists it,
 * is the file's own move: its row is soft-deleted with the copy's path, as the run would have
 * done, and Restore puts it back. A file that went with another, such as a video's NFO file,
 * stays a copy of that file whether or not the library lists it, so restoring that file puts it
 * back. A copy of a subtitle track whose video is still the one the run began with, with no new
 * version waiting in Staged Files, is deleted, as the run itself does when it leaves a video as
 * it was. Every other copy becomes a backup copy, with the path it
 * came from, so Settings, Trash lists it and Empty and retention reach it.
 *
 * A trash root or a library that does not answer leaves the record for a later pass, because a
 * missing file there says nothing.
 */
class OwedTrashRecordSettler
{
    /** @var array<string, bool> Whether each trash root answered, asked once per instance. */
    private array $roots = [];

    public function __construct(
        private readonly OwedTrashRecords $records,
        private readonly TrashLocations $locations,
        private readonly LibraryRegistry $libraries,
        private readonly MediaFileLifecycleRepository $lifecycle,
        private readonly RegenerableFileDataCleaner $regenerable,
        private readonly TrashCopyRepository $copies,
        private readonly TrashFileMover $mover,
        private readonly ResultHandler $resultHandler,
        private readonly LoggerInterface $logger,
        private readonly FileTransfer $fileTransfer,
    ) {}

    /** Forgets which roots answered, so a later pass asks again. */
    public function reset(): void
    {
        $this->roots = [];
    }

    /**
     * Settles one record whose owner ended.
     *
     * @param string $taskKey The task of the run that moved the file, for a copy's record.
     * @param bool $newVersionWaits Whether a new version of the record's video waits in Staged
     *        Files, or whether that could not be read, so a copy of its subtitle tracks stays.
     * @return Result<OwedTrashSettlement>
     */
    public function settle(OwedTrashRecord $record, string $taskKey, bool $newVersionWaits): Result
    {
        $root = $this->locations->rootOf($record->trashPath);
        if ($root !== null && !$this->rootAnswers($root)) {
            return self::outcome(OwedTrashSettlement::Waiting);
        }
        // A run that ended while it copied the file to a trash on another disk left the part-made
        // copy in the `.tmp` folder beside the copy's place, and nothing copies that file there
        // again. The process that made the note is known to have ended by its start mark, so its
        // number is named.
        $this->fileTransfer->removeAbandonedCopies($record->sourcePath, $record->trashPath, $record->ownerPid);

        $recorded = $this->records->isRecorded($record->trashPath);
        if ($recorded->isFailure()) {
            return $recorded;
        }
        if ($recorded->getValue() === 1) {
            return $this->dropped($record, OwedTrashSettlement::AlreadyRecorded);
        }

        $this->fileTransfer->forgetFormerName($record->sourcePath, $record->trashPath);
        if (!is_file(WindowsLongPath::forPhp($record->trashPath))) {
            return $this->dropped($record, OwedTrashSettlement::NothingMoved);
        }

        if ($record->videoBefore !== null && !$newVersionWaits) {
            $takenBack = $this->takeBackWhereTheVideoStayed($record, $record->videoBefore, $taskKey);
            if ($takenBack !== null) {
                return $takenBack;
            }
        }

        $sourceGone = !self::holdsAnything($record->sourcePath);
        $library = $this->libraries->findLibraryOrWorkFolderPathForPath($record->sourcePath);
        if ($sourceGone && $library !== null && !is_dir(WindowsLongPath::forPhp($library->path))) {
            return self::outcome(OwedTrashSettlement::Waiting);
        }

        if ($sourceGone && ($record->heldTitlePath !== null || $this->wasSetAside($record))) {
            $back = $this->mover->putBack($record->trashPath, $record->sourcePath)->log($this->resultHandler, __METHOD__);
            if ($back->isSuccess()) {
                return $this->dropped($record, OwedTrashSettlement::PutBack);
            }
            $this->logger->warning(
                LogText::path($record->sourcePath) . ' could not go back, so it stays in the trash and is recorded there. ' . $back->getMessage(),
                LogCategory::forClass(self::class),
            );
        }

        return $this->recordMoved($record, $taskKey, $sourceGone, $library !== null);
    }

    /**
     * Deletes the copy of a subtitle track whose run ended before it changed the video, so the Trash
     * page lists no copy of a change that never happened, or null for a copy to record: the video is
     * another one now, its original cannot go back, or the disk will not delete the copy.
     *
     * A run that ended inside its install left the video's name empty and the original in the
     * trash. The original goes back first, because its own record comes after the copies', and the
     * video is then as it was.
     *
     * @return Result<OwedTrashSettlement>|null
     */
    private function takeBackWhereTheVideoStayed(OwedTrashRecord $record, FileStamp $before, string $taskKey): ?Result
    {
        $asItWas = $before->matches(FileStamp::of($record->anchorPath));
        if (!$asItWas && !self::holdsAnything($record->anchorPath)) {
            $library = $this->libraries->findLibraryOrWorkFolderPathForPath($record->anchorPath);
            if ($library !== null && !is_dir(WindowsLongPath::forPhp($library->path))) {
                return self::outcome(OwedTrashSettlement::Waiting);
            }
            $setAside = $this->records->setAsideAt($record->anchorPath, $record->jobId);
            if ($setAside->isFailure()) {
                return $setAside;
            }
            foreach ($setAside->getValue() as $original) {
                $settled = $this->settle($original, $taskKey, false)->log($this->resultHandler, __METHOD__);
                $asItWas = $asItWas || ($settled->isSuccess() && $settled->getValue() === OwedTrashSettlement::PutBack);
            }
        }
        if (!$asItWas || !$this->locations->deleteCopy($record->trashPath)) {
            return null;
        }
        $this->logger->info('Deleted ' . LogText::path($record->trashPath) . ', a copy of a subtitle track of ' . LogText::path($record->anchorPath) . ', because the run that kept it ended before it changed the video.', LogCategory::forClass(self::class));

        return $this->dropped($record, OwedTrashSettlement::TakenBack);
    }

    /**
     * Records a move the running process made and finished, such as a video's NFO file that went
     * to the trash with the video, as {@see settle()} records the move of a run that ended, so the
     * run that moved the file records it rather than leave it to Record Trash Moves. The process
     * is the one that moved the file, so no part-made copy of an ended process is looked for and
     * nothing is put back.
     *
     * @param string $taskKey The task of the run that moved the file, for a copy's record.
     * @return Result<OwedTrashSettlement>
     */
    public function settleMovedHere(OwedTrashRecord $record, string $taskKey): Result
    {
        $recorded = $this->records->isRecorded($record->trashPath);
        if ($recorded->isFailure()) {
            return $recorded;
        }
        if ($recorded->getValue() === 1) {
            return $this->dropped($record, OwedTrashSettlement::AlreadyRecorded);
        }
        if (!is_file(WindowsLongPath::forPhp($record->trashPath))) {
            return $this->dropped($record, OwedTrashSettlement::NothingMoved);
        }
        $library = $this->libraries->findLibraryOrWorkFolderPathForPath($record->sourcePath);

        return $this->recordMoved($record, $taskKey, !self::holdsAnything($record->sourcePath), $library !== null);
    }

    /**
     * Records a copy found in the trash: the file's own row when the library lists the file at the
     * place it left, with a file that went with another recorded as trashed with that file, and a
     * copy of the file otherwise.
     *
     * @return Result<OwedTrashSettlement>
     */
    private function recordMoved(OwedTrashRecord $record, string $taskKey, bool $sourceGone, bool $inLibrary): Result
    {
        $live = $this->records->liveFileAt($record->sourcePath);
        if ($live->isFailure()) {
            return $live;
        }
        if ($sourceGone && $inLibrary && $live->getValue() > 0) {
            if ($record->role === TrashCopyRole::TRASHED_WITH && $record->mediaFileId > 0 && $record->mediaFileId !== $live->getValue()) {
                return $this->recordTrashedWith($live->getValue(), $record, $taskKey);
            }

            return $this->recordFile($live->getValue(), $record);
        }

        return $this->recordCopy($record, $taskKey, $sourceGone);
    }

    /** @return Result<OwedTrashSettlement> */
    private function recordFile(int $mediaFileId, OwedTrashRecord $record): Result
    {
        $deleted = $this->lifecycle->softDeleteFile($mediaFileId, DbClock::now(), DeleteReason::TRASHED, $record->trashPath);
        if ($deleted->isFailure()) {
            return $deleted;
        }
        $this->regenerable->purgeByMediaFileIds([$mediaFileId])->log($this->resultHandler, __METHOD__);
        // A row that another writer had soft-deleted first keeps its own record, so this one
        // is taken back rather than left to be settled again.
        $this->records->forget($record->trashPath)->log($this->resultHandler, __METHOD__);
        $this->logger->info('Recorded the move of ' . LogText::path($record->sourcePath) . ' to ' . LogText::path($record->trashPath) . '.', LogCategory::forClass(self::class));

        return self::outcome(OwedTrashSettlement::RecordedFile);
    }

    /**
     * Records a file that went to the trash with another, such as a video's NFO file, as trashed
     * with that file when the library lists it too, so restoring that file puts it back as it does
     * where the library does not list it. Its own row leaves the library first, with no trash entry
     * of its own, so the Trash page lists the copy once and Empty and retention reach it once. A
     * pass that stops between the two writes finds no live row the next time and records the copy.
     *
     * @return Result<OwedTrashSettlement>
     */
    private function recordTrashedWith(int $ownRowId, OwedTrashRecord $record, string $taskKey): Result
    {
        $deleted = $this->lifecycle->softDeleteFile($ownRowId, DbClock::now(), DeleteReason::TRASHED);
        if ($deleted->isFailure()) {
            return $deleted;
        }
        $this->regenerable->purgeByMediaFileIds([$ownRowId])->log($this->resultHandler, __METHOD__);

        return $this->recordCopy($record, $taskKey, true);
    }

    /** @return Result<OwedTrashSettlement> */
    private function recordCopy(OwedTrashRecord $record, string $taskKey, bool $sourceGone): Result
    {
        $mediaFileId = $record->mediaFileId;
        if ($mediaFileId < 1) {
            $anchor = $this->records->liveFileAt($record->anchorPath);
            if ($anchor->isFailure()) {
                return $anchor;
            }
            $mediaFileId = $anchor->getValue();
        }
        $original = $record->originalPath
            ?? (PathNormalizer::equalsOnDisk($record->sourcePath, $record->anchorPath) ? $record->sourcePath : null);

        $written = $this->copies->record(
            $mediaFileId,
            $record->jobId,
            $record->taskKey !== '' ? $record->taskKey : $taskKey,
            $record->anchorPath,
            [[
                'role'          => self::copyRole($record->role, $sourceGone),
                'filename'      => $record->trashPath,
                'original_path' => $original,
            ]],
            $record->createdAt,
        );
        if ($written->isFailure()) {
            return $written;
        }
        $this->records->forget($record->trashPath)->log($this->resultHandler, __METHOD__);
        $this->logger->info('Recorded the copy ' . LogText::path($record->trashPath) . ' of ' . LogText::path($record->sourcePath) . '.', LogCategory::forClass(self::class));

        return self::outcome(OwedTrashSettlement::RecordedCopy);
    }

    /**
     * The role of a copy recorded from the disk. A file that went with another keeps that role
     * only once it left its place, because one that stayed was never trashed with anything.
     */
    private static function copyRole(string $role, bool $sourceGone): string
    {
        return match (true) {
            $role === TrashCopyRole::TRASHED_WITH => $sourceGone ? $role : TrashCopyRole::UNFINISHED,
            $role !== '' => $role,
            default => $sourceGone ? TrashCopyRole::TRASHED : TrashCopyRole::UNFINISHED,
        };
    }

    /** @return Result<OwedTrashSettlement> */
    private function dropped(OwedTrashRecord $record, OwedTrashSettlement $settlement): Result
    {
        $deleted = $this->records->delete($record->id);
        if ($deleted->isFailure()) {
            return $deleted;
        }

        return self::outcome($settlement);
    }

    /**
     * Whether the copy is a file moved aside so another could take its name, and nothing took it.
     * An install and a restore move the file at a name aside first, so a run that ended between
     * the two steps left the name empty. The anchor is the name the new file was to take.
     */
    private function wasSetAside(OwedTrashRecord $record): bool
    {
        return TrashCopyRole::isSetAside($record->role)
            && (PathNormalizer::equalsOnDisk($record->anchorPath, $record->sourcePath) || !self::holdsAnything($record->anchorPath));
    }

    private static function holdsAnything(string $path): bool
    {
        $native = WindowsLongPath::forPhp($path);
        clearstatcache(true, $native);

        return file_exists($native) || is_link($native);
    }

    private function rootAnswers(string $root): bool
    {
        $key = PathNormalizer::onDiskKey($root);
        if (!isset($this->roots[$key])) {
            $this->roots[$key] = $this->locations->answerOf($root) === PathAnswer::Answered
                && $this->locations->stillAnswers($root);
        }

        return $this->roots[$key];
    }

    /** @return Result<OwedTrashSettlement> */
    private static function outcome(OwedTrashSettlement $settlement): Result
    {
        return Result::successWithObject($settlement, $settlement->value, LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }
}
