<?php

declare(strict_types=1);

namespace App\Tasks\Batch\Processors;

use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Process\WindowsLongPath;
use App\Core\Utils\DbClock;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\RowCast;
use App\Library\Cleanup\RegenerableFileDataCleaner;
use App\Library\Files\DeleteReason;
use App\Library\Files\LiveFileSnapshotRepository;
use App\Library\Files\MediaFileRepository;
use App\Library\Release\MediaFileReleaseRepository;
use App\Library\Services\ProcessedFileLineageService;
use App\Library\Services\ReturningFiles;
use App\Library\ValueObjects\MovedEpisodes;
use App\MediaInfo\Database\MediaInfoRepository;
use App\MediaManager\Repositories\MediaManagerSatelliteRepository;
use App\Tasks\Batch\Results\MediaMutationFact;

/**
 * Records in the library the moves of a run that was stopped between a video and its sidecars,
 * for {@see StoppedSidecarMoves}, as a finished rename records its own once its files are done.
 *
 * A stopped run moved the video, and maybe some sidecars, without telling the library, so the
 * library still lists them at their old paths. When the next run finds the video at its new name
 * and moves the sidecars there, the library row of each file follows it here: the old row is set
 * aside as renamed or moved and a new row at the new path keeps the item, the MediaInfo, the
 * media manager's facts, and the release facts, as {@see OutputFileReconciler} keeps them for a
 * finished rename and the library scan keeps them for a rename it finds. The next library scan
 * then finds every file where the library has it, rather than a row it counts as missing.
 *
 * A live row the library already holds at the new path, such as one an earlier run of the same
 * rename left at the standard name, lists a file that is gone from the disk when the file now at
 * that path is the moved one, which differs from it in size or time. That row is set aside as
 * missing, as the library scan sets aside a file it no longer finds, and the moved file's row
 * then follows it there. No title, volume, entry, or item changes, because the scan would leave
 * them as they are too.
 *
 * A file that a stopped move took out of every library has its row closed as a finished move closes it,
 * and one that a stopped undo brought back from there has that row opened again, see
 * {@see ReturningFiles}.
 *
 * A file is left to the next library scan when the library has no live row at its old path, or
 * has one at its new path whose size and time are those of the file there, or when the file at
 * the new path differs in size or time from the old row, as a new version that a task installed
 * under a new name does, because its MediaInfo has to be read again. A failure is logged and
 * changes nothing about the files.
 */
class StoppedMoveLibraryRows
{
    /** @var array<int, MovedEpisodes> The episodes each file that went to others had and has, by its row now, until {@see afterRenumber()}. */
    private array $movedEpisodes = [];

    public function __construct(
        private readonly MediaFileRepository             $mediaFiles,
        private readonly ProcessedFileLineageService     $lineage,
        private readonly MediaInfoRepository             $mediaInfo,
        private readonly MediaManagerSatelliteRepository $mediaManagerSatellites,
        private readonly MediaFileReleaseRepository      $releases,
        private readonly RegenerableFileDataCleaner      $regenerableCleaner,
        private readonly LiveFileSnapshotRepository      $liveFiles,
        private readonly ResultHandler                   $resultHandler,
        private readonly LoggerInterface                 $logger,
        private readonly RenumberedFilesFollowUp         $renumberedFiles,
        private readonly ReturningFiles                  $returningFiles,
    ) {}

    /**
     * Has the library row of the file that moved from `$oldPath` to `$newPath` follow it, and gives
     * the change an open Media Table takes, or null when the row was left to the next library scan.
     */
    public function follow(string $oldPath, string $newPath): ?MediaMutationFact
    {
        return $this->followTo($oldPath, $newPath, false);
    }

    /**
     * Has the library row of the file follow it as {@see follow()} does, only while the library lists no
     * file at `$newPath`, and gives the change an open Media Table takes, or null when the row was left to
     * the next library scan. A row at the new path is left as it is, because a reader that knows only the
     * two paths cannot tell the row of a file that left that path from the row of the file that is there.
     */
    public function followToAFreePath(string $oldPath, string $newPath): ?MediaMutationFact
    {
        return $this->followTo($oldPath, $newPath, true);
    }

    private function followTo(string $oldPath, string $newPath, bool $onlyToAFreePath): ?MediaMutationFact
    {
        $category = LogCategory::forClass(self::class);
        $old = $this->mediaFiles->findLiveFileByPath($oldPath)->log($this->resultHandler, __METHOD__);
        $new = $this->mediaFiles->findLiveFileByPath($newPath)->log($this->resultHandler, __METHOD__);
        if ($old->isFailure() || $new->isFailure()) {
            return null;
        }
        if ($old->getValue() === null) {
            return $new->getValue() === null && $this->returningFiles->isOutsideEveryLibrary($oldPath) ? $this->takeBack($newPath) : null;
        }
        $oldId = RowCast::int($old->getValue()['media_file_id'] ?? 0);
        $row = $oldId > 0 ? $this->mediaFiles->findFileById($oldId)->log($this->resultHandler, __METHOD__) : null;
        $file = $row?->isSuccess() === true ? $row->getValue() : null;
        $stat = @stat(WindowsLongPath::forPhp($newPath));
        if ($file === null || $stat === false) {
            return null;
        }
        if ((int) $stat['size'] !== $file->fileSize || (int) $stat['mtime'] !== $file->fileMtime) {
            $this->logger->verbose('The library keeps ' . LogText::path($oldPath) . ' for the next library scan, because the file at ' . LogText::path($newPath) . ' differs from it in size or time.', $category);

            return null;
        }
        if ($this->returningFiles->isOutsideEveryLibrary($newPath)) {
            return $this->returningFiles->close($oldId) ? MediaMutationFact::movedOutOfEveryLibrary($oldId, $oldPath) : null;
        }
        $stale = $new->getValue();
        if ($stale !== null && ($onlyToAFreePath || !$this->setAsideRowOfAGoneFile(RowCast::int($stale['media_file_id'] ?? 0), $newPath, (int) $stat['size'], (int) $stat['mtime']))) {
            return null;
        }

        $fact = $this->relocate($oldId, $oldPath, $newPath);
        $this->afterRenumber();

        return $fact;
    }

    /**
     * Has what belongs to an episode follow the files that went to other episodes, all at once, because the
     * files of a trade take each other's.
     */
    private function afterRenumber(): void
    {
        $moved = $this->movedEpisodes;
        $this->movedEpisodes = [];
        $this->renumberedFiles->after($moved);
    }

    /** Takes a file back that a stopped undo brought into the library, when its bytes are those that left it. */
    private function takeBack(string $newPath): ?MediaMutationFact
    {
        $held = $this->returningFiles->heldMtime($newPath, $newPath)->log($this->resultHandler, __METHOD__);
        $mediaFileId = $held->isSuccess() && $held->getValue() !== null ? $this->returningFiles->takeBack($newPath, $held->getValue()) : 0;

        return $mediaFileId > 0 ? MediaMutationFact::independentAdded($mediaFileId) : null;
    }

    /** Records that the file of the row `$oldId` is at `$newPath` now, with all the row holds. */
    private function relocate(int $oldId, string $oldPath, string $newPath): ?MediaMutationFact
    {
        $category = LogCategory::forClass(self::class);
        $moved = $this->lineage->recordFileMoved($oldId, $newPath, false)->log($this->resultHandler, __METHOD__);
        if ($moved->isFailure()) {
            return null;
        }
        $newId = RowCast::int($moved->getValue()['new_media_file_id'] ?? 0);
        // The bytes did not change, so the MediaInfo the old row holds is the new row's, as the scan keeps it for a rename.
        $this->mediaInfo->relinkMediaFileId($oldId, $newId)->log($this->resultHandler, __METHOD__);
        $now = DbClock::now();
        $this->mediaManagerSatellites->carryOverFile($oldId, $newId, $now)->log($this->resultHandler, __METHOD__);
        $carried = $this->releases->carryOverAndMerge($oldId, $newId, basename($oldPath), basename($newPath), $now)->log($this->resultHandler, __METHOD__);
        $this->regenerableCleaner->purgeReplaced($oldId, $carried->isSuccess())->log($this->resultHandler, __METHOD__);
        $episodes = $moved->getValue()['moved_episodes'] ?? null;
        if ($episodes instanceof MovedEpisodes) {
            $this->movedEpisodes[$newId] = $episodes;
        }
        $this->logger->verbose('The library row of ' . LogText::path($oldPath) . ' follows the file to ' . LogText::path($newPath) . ' (old=' . $oldId . ' new=' . $newId . ').', $category);

        return MediaMutationFact::relocated($oldId, $newId, $oldPath, $newPath);
    }

    /**
     * Has the rows of files that traded names follow them, where a file's new path is the old path of
     * another, so every row is found before the first one moves. A file whose size or time is not the
     * one its row holds is left to the next library scan, as {@see follow()} leaves it.
     *
     * @param array<string, string> $moves The new path of each file, by its old path.
     * @return list<MediaMutationFact>
     */
    public function followAll(array $moves): array
    {
        $traded = array_filter($moves, static fn(string $newPath, string|int $oldPath): bool => isset($moves[$newPath]) || in_array((string) $oldPath, $moves, true), ARRAY_FILTER_USE_BOTH);
        $rows = [];
        foreach ($traded as $oldPath => $newPath) {
            $live = $this->mediaFiles->findLiveFileByPath((string) $oldPath)->log($this->resultHandler, __METHOD__);
            if ($live->isFailure()) {
                return [];
            }
            $id = RowCast::int($live->getValue()['media_file_id'] ?? 0);
            $row = $id > 0 ? $this->mediaFiles->findFileById($id)->log($this->resultHandler, __METHOD__) : null;
            $file = $row?->isSuccess() === true ? $row->getValue() : null;
            $stat = @stat(WindowsLongPath::forPhp($newPath));
            if ($file !== null && $stat !== false && (int) $stat['size'] === $file->fileSize && (int) $stat['mtime'] === $file->fileMtime) {
                $rows[(string) $oldPath] = $id;
            }
        }
        $facts = [];
        foreach ($rows as $oldPath => $id) {
            $facts[] = $this->relocate($id, (string) $oldPath, $moves[$oldPath]);
        }
        $this->afterRenumber();
        foreach (array_diff_key($moves, $traded) as $oldPath => $newPath) {
            $facts[] = $this->follow((string) $oldPath, $newPath);
        }

        return array_values(array_filter($facts));
    }

    /**
     * Sets the live row at `$newPath` aside as missing when the file it lists is gone, which it is
     * when the file at that path differs from it in size or time, and says whether the path is
     * free for the moved file's row. It runs the soft delete and the cleanup of the regenerable
     * data that the library scan runs for a file it no longer finds.
     */
    private function setAsideRowOfAGoneFile(int $staleId, string $newPath, int $size, int $mtime): bool
    {
        $category = LogCategory::forClass(self::class);
        $row = $staleId > 0 ? $this->mediaFiles->findFileById($staleId)->log($this->resultHandler, __METHOD__) : null;
        $stale = $row?->isSuccess() === true ? $row->getValue() : null;
        if ($stale === null) {
            return false;
        }
        if ($stale->fileSize === $size && $stale->fileMtime === $mtime) {
            $this->logger->verbose('The library keeps both rows of ' . LogText::path($newPath) . ' for the next library scan, because the file there has the size and time of the row already at that path.', $category);

            return false;
        }
        $missing = $this->liveFiles->markMissingLivePathsDeleted([$newPath], DbClock::now(), DeleteReason::MISSING)->log($this->resultHandler, __METHOD__);
        if ($missing->isFailure() || $missing->getValue() !== 1) {
            return false;
        }
        $this->regenerableCleaner->purgeByScope([], [$newPath])->log($this->resultHandler, __METHOD__);
        $this->logger->verbose('The library row ' . $staleId . ' at ' . LogText::path($newPath) . ' is set aside as missing, because the file it lists is gone and the moved file is there now.', $category);

        return true;
    }
}
