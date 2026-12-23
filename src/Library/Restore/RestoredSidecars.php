<?php

declare(strict_types=1);

namespace App\Library\Restore;

use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Process\WindowsLongPath;
use App\Core\Utils\DbClock;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\RowCast;
use App\Library\Cleanup\RegenerableFileDataCleaner;
use App\Library\Files\DeleteReason;
use App\Library\Files\MediaFileEventRepository;
use App\Library\Files\MediaFileRepository;
use App\Library\Models\MediaFile;
use App\Library\Release\MediaFileReleaseRepository;
use App\Library\Rename\SidecarFiles;
use App\Library\Services\ProcessedFileLineageService;
use App\MediaProcessing\Subtitles\Checks\SubtitleChecks;

/**
 * The sidecars of a video a restore puts back.
 *
 * An install renames a video's sidecars to the new version's name, so a restore renames back
 * each one the library recorded as renamed from the restored video. A sidecar with no such
 * record belongs to the version set aside and stays. A join makes one subtitle of the parts'
 * subtitles, and restoring part 1's sets that one aside. A split's parts are set aside with the
 * files named for them.
 */
class RestoredSidecars
{
    private const int ONE_INSTALL_SECONDS = 60;

    public function __construct(
        private readonly MediaFileRepository         $mediaFileRepository,
        private readonly MediaFileEventRepository    $mediaFileEventRepository,
        private readonly ProcessedFileLineageService $lineage,
        private readonly SidecarFiles                $sidecarFiles,
        private readonly ResultHandler               $resultHandler,
        private readonly MediaFileReleaseRepository  $releases,
        private readonly RegenerableFileDataCleaner  $regenerableCleaner,
        private readonly SubtitleChecks              $subtitleChecks,
    ) {}

    /**
     * Renames back the sidecars that follow the video from `$replacedPath` to `$restoredPath`.
     * A sidecar whose old name is taken stays. The row New Subtitles holds of a subtitle follows it, and
     * {@see FileRestoreService::finishRestore()} reads its check once the video is back.
     *
     * @return list<int> The `media_files` ids of the renamed sidecars.
     */
    public function renameBack(string $replacedPath, string $restoredPath): array
    {
        if ($replacedPath === $restoredPath || !PathNormalizer::sameFolder($replacedPath, $restoredPath)) {
            return [];
        }
        $planned = $this->sidecarFiles->plan($replacedPath, basename($restoredPath))->log($this->resultHandler, __METHOD__);
        if ($planned->isFailure()) {
            return [];
        }
        // A sidecar is renamed back only when the replacement renamed it, which its deleted row
        // says. When the database does not answer that, every sidecar keeps the name the
        // replacement gave it, as when it does not answer about a sidecar's live row below.
        $moves = [];
        foreach ($planned->getValue() as $move) {
            $reason = $this->mediaFileRepository->findLastDeletedReasonByPath($move->newPath)->log($this->resultHandler, __METHOD__);
            if ($reason->isFailure()) {
                return [];
            }
            if ($reason->getValue() === DeleteReason::RENAMED && !$this->sidecarFiles->isTaken($move)) {
                $moves[] = $move;
            }
        }

        // The rows are read before any file moves, because a sidecar renamed while its row still
        // names the old path would be listed where no file is. When the database does not
        // answer, every sidecar keeps the name the replacement gave it.
        $oldIds = [];
        foreach ($moves as $move) {
            $row = $this->mediaFileRepository->findLiveFileByPath($move->oldPath)->log($this->resultHandler, __METHOD__);
            if ($row->isFailure()) {
                return [];
            }
            $oldIds[$move->oldPath] = RowCast::int($row->getValue()['media_file_id'] ?? null);
        }

        $ids = [];
        foreach ($this->sidecarFiles->move($moves) as $move) {
            $oldId = $oldIds[$move->oldPath] ?? 0;
            if ($oldId < 1) {
                continue;
            }
            $recorded = $this->lineage->recordFileMoved($oldId, $move->newPath, false)->log($this->resultHandler, __METHOD__);
            if ($recorded->isSuccess()) {
                $newId = RowCast::int($recorded->getValue()['new_media_file_id'] ?? null);
                $ids[] = $newId;
                $this->subtitleChecks->subtitleFollowed($newId, $oldId)->log($this->resultHandler, __METHOD__);
                $carried = $this->releases->carryOverAndMerge($oldId, $newId, basename($move->oldPath), basename($move->newPath), DbClock::now())->log($this->resultHandler, __METHOD__);
                $this->regenerableCleaner->purgeReplaced($oldId, $carried->isSuccess())->log($this->resultHandler, __METHOD__);
            }
        }

        return array_values(array_filter($ids, static fn(int $id): bool => $id > 0));
    }

    /**
     * The live files named for these video parts of a split, such as their subtitle files, their
     * NFO files, and their thumbnails, in folder order, so a Restore of the split's original sets
     * them aside with the parts and leaves none beside no video. The original's name counts as a
     * video of each folder, so a file of the original that is back already, such as
     * `Show - S01E01-E02.en.srt` beside `Show - S01E01.mkv`, is not taken for a part's. A file
     * Tabularr holds no row of yet, such as a subtitle written after the last scan, is given one
     * under its part's item first, so it goes with the part and can be put back like the others.
     * A folder that cannot be listed keeps its files.
     *
     * @param list<MediaFile> $parts
     * @return Result<list<MediaFile>>
     */
    public function sidecarsNamedFor(array $parts, string $originalName): Result
    {
        $found = [];
        $listings = [];
        foreach ($parts as $part) {
            if (!SidecarFiles::isVideo($part->filename)) {
                continue;
            }
            $folder = dirname($part->filePath);
            $listings[$folder] ??= $this->sidecarFiles->folderNames($folder)->log($this->resultHandler, __METHOD__);
            $listing = $listings[$folder];
            if ($listing->isFailure()) {
                continue;
            }
            foreach (SidecarFiles::sidecarNames($part->filename, [...$listing->getValue(), $originalName], SidecarFiles::ignoresCase($folder, $listing->getValue())) as $name) {
                $row = $this->mediaFileRepository->findLiveFileByPath(PathNormalizer::join($folder, $name));
                if ($row->isFailure()) {
                    return $row;
                }
                $id = RowCast::int($row->getValue()['media_file_id'] ?? null);
                if ($id < 1) {
                    $added = $this->rowOfAnUnlistedFile($part, PathNormalizer::join($folder, $name));
                    if ($added->isFailure()) {
                        return $added;
                    }
                    $id = $added->getValue();
                }
                if ($id < 1 || isset($found[$id])) {
                    continue;
                }
                $read = $this->mediaFileRepository->findFileById($id);
                if ($read->isFailure()) {
                    return $read;
                }
                $sidecar = $read->getValue();
                if ($sidecar !== null) {
                    $found[$id] = $sidecar;
                }
            }
        }

        return Result::successWithArray(array_values($found), '', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The row a file named for a part gets when the library has none yet, under the part's item,
     * or 0 for a path that holds no file. A row that cannot be written is a failure, because the
     * restore would otherwise put the original back beside a subtitle of no video.
     *
     * @return Result<int>
     */
    private function rowOfAnUnlistedFile(MediaFile $part, string $path): Result
    {
        if (!is_file(WindowsLongPath::forPhp($path))) {
            return Result::successWithInt(0, '', LogLevel::Debug);
        }
        $added = $this->lineage->recordAddedFile($part->id, $path)->log($this->resultHandler, __METHOD__);
        if ($added->isFailure()) {
            return $added;
        }

        return Result::successWithInt(RowCast::int($added->getValue()['new_media_file_id'] ?? null), '', LogLevel::Debug);
    }

    /**
     * The files a restore set aside with this video, which it rolled back, so a restore of the
     * video brings them back: the rows of its folder that are named for it, and the rows of its own
     * folder in the `Subs` folder there, that the same restore rolled back within a minute of it,
     * oldest first. A part of a split that a restore of the original set aside has its subtitle
     * files, its NFO file, and its thumbnail among them.
     *
     * @return Result<list<int>>
     */
    public function setAsideWith(MediaFile $video): Result
    {
        $at = $video->deletedAt === null ? null : DbClock::parse($video->deletedAt);
        if ($video->deletedReason !== DeleteReason::ROLLED_BACK || $at === null || !SidecarFiles::isVideo($video->filename)) {
            return Result::successWithArray([], '', LogLevel::Debug);
        }
        $rows = $this->mediaFileRepository->findDeletedBetween(
            DeleteReason::ROLLED_BACK,
            DbClock::fromTimestamp($at - self::ONE_INSTALL_SECONDS),
            DbClock::fromTimestamp($at + self::ONE_INSTALL_SECONDS),
        );
        if ($rows->isFailure()) {
            return $rows;
        }
        $beside = [];
        $ids = [];
        $ownSubs = strtolower(PathNormalizer::join(dirname($video->filePath), SidecarFiles::SUBS . '/' . SidecarFiles::stem($video->filename)));
        foreach ($rows->getValue() as $id => $path) {
            if ($id === $video->id) {
                continue;
            }
            if (PathNormalizer::sameFolder($path, $video->filePath)) {
                $beside[basename($path)][] = $id;
            } elseif (strtolower(dirname(PathNormalizer::normalize($path))) === $ownSubs) {
                $ids[] = $id;
            }
        }
        $besideNames = array_map('strval', array_keys($beside));
        foreach (SidecarFiles::sidecarNames($video->filename, $besideNames, SidecarFiles::ignoresCase(dirname($video->filePath), [$video->filename, ...$besideNames])) as $name) {
            foreach ($beside[$name] as $id) {
                $ids[] = $id;
            }
        }

        return Result::successWithArray($ids, '', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The live subtitle a join made of this one and the later parts' subtitles, or null. It has
     * this subtitle's suffix beside the file that replaced part 1, whichever was restored first.
     * A row the database did not answer about is a failure, because the restore would otherwise
     * put this subtitle back beside the joined one without moving that one aside.
     *
     * @return Result<MediaFile|null>
     */
    public function joinedFrom(MediaFile $subtitle): Result
    {
        if ($subtitle->deletedReason !== DeleteReason::JOINED || SidecarFiles::isVideo($subtitle->filename)) {
            return self::joined(null);
        }
        $parts = $this->mediaFileRepository->findVersionPathsWithTheirVideo($subtitle->mediaItemId);
        if ($parts->isFailure()) {
            return $parts;
        }
        foreach ($parts->getValue() as $partId => $partPath) {
            if (!PathNormalizer::sameFolder($partPath, $subtitle->filePath)
                || SidecarFiles::sidecarNames(basename($partPath), [$subtitle->filename], SidecarFiles::ignoresCase(dirname($partPath), [basename($partPath), $subtitle->filename])) === []) {
                continue;
            }
            $joined = $this->joinedBesideASuccessorOf($partId, $partPath, $subtitle);
            if ($joined->isFailure() || $joined->getValue() !== null) {
                return $joined;
            }
        }

        return self::joined(null);
    }

    /** @return Result<MediaFile|null> */
    private function joinedBesideASuccessorOf(int $partId, string $partPath, MediaFile $subtitle): Result
    {
        $seen = [$partId => true];
        $replacement = $this->mediaFileEventRepository->findForwardReplacement($partId);
        while ($replacement->isSuccess() && $replacement->getValue() !== null && !isset($seen[$replacement->getValue()])) {
            $nextId = $replacement->getValue();
            $seen[$nextId] = true;
            $nextRead = $this->mediaFileRepository->findFileById($nextId);
            if ($nextRead->isFailure()) {
                return $nextRead;
            }
            $next = $nextRead->getValue();
            if ($next === null) {
                return self::joined(null);
            }
            $path = PathNormalizer::join(dirname($subtitle->filePath), SidecarFiles::targetName($subtitle->filename, basename($partPath), $next->filename));
            $row = $path === $subtitle->filePath ? null : $this->mediaFileRepository->findLiveFileByPath($path);
            if ($row?->isFailure() === true) {
                return $row;
            }
            $rowId = RowCast::int($row?->getValue()['media_file_id'] ?? null);
            $joinedRead = $rowId < 1 ? null : $this->mediaFileRepository->findFileById($rowId);
            if ($joinedRead?->isFailure() === true) {
                return $joinedRead;
            }
            $joined = $joinedRead?->getValue();
            if ($joined !== null && self::madeTogether($joined, $next) && is_file(WindowsLongPath::forPhp($joined->filePath))) {
                return self::joined($joined);
            }
            $replacement = $this->mediaFileEventRepository->findForwardReplacement($nextId);
        }

        return $replacement->isFailure() ? $replacement : self::joined(null);
    }

    /** @return Result<MediaFile|null> */
    private static function joined(?MediaFile $file): Result
    {
        return Result::successWithNullableObject($file, MediaFile::class, '', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /** Whether the two rows are of one install, which registers both within moments. */
    private static function madeTogether(MediaFile $a, MediaFile $b): bool
    {
        return abs((DbClock::parse($a->createdAt) ?? 0) - (DbClock::parse($b->createdAt) ?? 0)) <= self::ONE_INSTALL_SECONDS;
    }
}
