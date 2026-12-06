<?php

declare(strict_types=1);

namespace App\Tasks\Staging;

use App\Core\Files\FileStamp;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Process\WindowsLongPath;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Library\Cleanup\TrashFolder;
use App\Library\Cleanup\TrashPathProvider;
use App\Library\Files\TrashCopyRole;
use App\Library\Files\TrashRecordHint;
use App\Library\Rename\SidecarFiles;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Pipeline\Services\FileInstaller;
use App\MediaProcessing\Splitting\SplitCompanionFiles;
use App\MediaProcessing\Splitting\SplitSidecarRows;
use App\Tasks\Batch\Results\OutputKind;

/**
 * Brings a staged row's list of files up to date just before its install, so every file the
 * install moves is named in the row, with the path it moves to, before the first move. The
 * caller writes the list it returns to the row, because a run that stops partway leaves only what
 * the row names for Accept and Reject to find.
 *
 * - A join gets the trash path of part 1 when its row has none, and an entry for each file named
 *   after part 1, such as an NFO file or a thumbnail a media manager wrote while the join waited,
 *   which takes the joined file's name. docs/FILE_RESTORE.md "A join stopped while it installs"
 *   gives the order these moves take.
 * - A split gets an entry for each file that describes the original and is not named yet, such as
 *   an NFO file, a thumbnail, or a picture in the original's Jellyfin `.trickplay` folder that
 *   arrived while the split waited, so it goes to the trash with the original and comes back on
 *   Restore. Each one gets its `media_files` row as {@see SplitSidecarRows} gives one.
 * - A file still in the folder whose trash path another file took meanwhile gets a new trash path.
 *
 * A file that has already left its place was moved by an earlier attempt, so nothing is added for
 * it and its trash path stays.
 */
class StagedInstallPreparer
{
    public function __construct(
        private readonly TrashPathProvider $trashPaths,
        private readonly FileInstaller     $fileInstaller,
        private readonly SidecarFiles      $sidecarFiles,
        private readonly SplitSidecarRows  $sidecarRows,
        private readonly ResultHandler     $resultHandler,
    ) {}

    /**
     * The row's files, with what is listed now added.
     *
     * @param list<StagedFile> $files
     * @return Result<list<StagedFile>>
     */
    public function prepare(array $files, TaskRunFile $original): Result
    {
        $fresh = $this->freshTrashPaths($files);
        if ($fresh->isFailure()) {
            return $fresh;
        }
        $files = $fresh->getValue();
        $joined = array_find($files, static fn(StagedFile $file): bool => $file->role === StagedFileRole::Joined);
        if ($joined !== null) {
            return $this->forJoin($files, $joined, $original);
        }
        if (array_any($files, static fn(StagedFile $file): bool => $file->role === StagedFileRole::Part)) {
            return $this->forSplit($files);
        }

        return Result::successWithArray($files, '', LogLevel::Debug);
    }

    /**
     * Part 1's trash path, and the files named after part 1 that take the joined file's name.
     *
     * @param list<StagedFile> $files
     * @return Result<list<StagedFile>>
     */
    private function forJoin(array $files, StagedFile $joined, TaskRunFile $original): Result
    {
        $partOne = $original->getEffectivePath();
        if (!is_file(WindowsLongPath::forPhp($partOne))) {
            return Result::successWithArray($files, 'Part 1 has already left its folder.', LogLevel::Debug);
        }
        $joinedPath = $this->fileInstaller->joinedPath($original, $joined->finalPath)->log($this->resultHandler, __METHOD__);
        if ($joinedPath->isFailure()) {
            return $joinedPath;
        }
        if (!array_any($files, static fn(StagedFile $file): bool => $file->role === StagedFileRole::ReplacedPart)) {
            $trash = $this->trashPaths->getTrashFile($partOne, TrashFolder::ofTheRun(), self::partOneHint($partOne, $joinedPath->getValue()))->log($this->resultHandler, __METHOD__);
            if ($trash->isFailure()) {
                return Result::fileSystemFailure("Could not choose part 1's trash path")->withCause($trash);
            }
            $stamp = FileStamp::of($partOne);
            $files[] = new StagedFile($partOne, $trash->getValue(), StagedFileRole::ReplacedPart, sourceSize: $stamp?->size, sourceMtime: $stamp?->mtime, sourceIdentity: $stamp?->identity, sourceEdges: StagedFile::edgesOf($stamp));
        }

        $named = [];
        foreach ($files as $file) {
            if (in_array($file->role, [StagedFileRole::Archive, StagedFileRole::FollowingSidecar], true)) {
                $named[] = $file->tempPath;
            }
        }
        $planned = $this->fileInstaller->planJoinedSidecars($partOne, $joinedPath->getValue(), $named)->log($this->resultHandler, __METHOD__);
        if ($planned->isFailure()) {
            return Result::fileSystemFailure('Could not list the files named after part 1')->withCause($planned);
        }
        foreach ($planned->getValue() as $move) {
            $files[] = new StagedFile($move->oldPath, $move->newPath, StagedFileRole::FollowingSidecar);
        }

        return Result::successWithArray($files, '', LogLevel::Debug);
    }

    /**
     * An entry for each file that describes the original and is not named yet.
     *
     * @param list<StagedFile> $files
     * @return Result<list<StagedFile>>
     */
    private function forSplit(array $files): Result
    {
        $original = array_find($files, static fn(StagedFile $file): bool => $file->role === StagedFileRole::Archive && ($file->kind ?? OutputKind::Trash) === OutputKind::Trash);
        if ($original === null || !is_file(WindowsLongPath::forPhp($original->tempPath))) {
            return Result::successWithArray($files, 'The original has already left its folder.', LogLevel::Debug);
        }
        $names = $this->sidecarFiles->folderNames(dirname($original->tempPath))->log($this->resultHandler, __METHOD__);
        if ($names->isFailure()) {
            return Result::fileSystemFailure('Could not list the folder of the original')->withCause($names);
        }
        $named = [];
        foreach ($files as $file) {
            $named[PathNormalizer::onDiskKey($file->tempPath)] = true;
        }
        $added = [];
        foreach (SplitCompanionFiles::of($original->tempPath, $names->getValue()) as $path) {
            if (isset($named[PathNormalizer::onDiskKey($path)])) {
                continue;
            }
            $trash = $this->trashPaths->getTrashFile($path, TrashFolder::ofTheRun())->log($this->resultHandler, __METHOD__);
            if ($trash->isFailure()) {
                return Result::fileSystemFailure('Could not choose the trash path of ' . LogText::name(basename($path)))->withCause($trash);
            }
            // As it is when it moves, so one written again before then refuses nothing.
            $files[] = new StagedFile($path, $trash->getValue(), StagedFileRole::Archive, OutputKind::TrashConsumed);
            $added[] = $path;
        }
        if ($added !== []) {
            $this->sidecarRows->track($added);
        }

        return Result::successWithArray($files, '', LogLevel::Debug);
    }

    /**
     * The files, each one still in the folder whose trash path holds another file now given a new
     * trash path. A copy a stopped attempt made ahead is that file's own and keeps its path.
     *
     * @param list<StagedFile> $files
     * @return Result<list<StagedFile>>
     */
    private function freshTrashPaths(array $files): Result
    {
        foreach ($files as $index => $file) {
            if (!in_array($file->role, [StagedFileRole::Archive, StagedFileRole::ReplacedPart], true)
                || !is_file(WindowsLongPath::forPhp($file->tempPath))
                || !file_exists(WindowsLongPath::forPhp($file->finalPath))
                || StagedOutputInstaller::isCopiedAhead($file)) {
                continue;
            }
            $joined = array_find($files, static fn(StagedFile $entry): bool => $entry->role === StagedFileRole::Joined);
            $hint = $file->role === StagedFileRole::ReplacedPart && $joined !== null ? self::partOneHint($file->tempPath, $joined->finalPath) : null;
            $trash = $this->trashPaths->getTrashFile($file->tempPath, TrashFolder::ofTheRun(), $hint)->log($this->resultHandler, __METHOD__);
            if ($trash->isFailure()) {
                return Result::fileSystemFailure('Could not choose a new trash path for ' . LogText::name(basename($file->tempPath)))->withCause($trash)
                    ->withCategory(LogCategory::forClass(self::class));
            }
            $files[$index] = $file->withFinalPath($trash->getValue());
        }

        return Result::successWithArray(array_values($files), '', LogLevel::Debug);
    }

    /**
     * Part 1 goes to the trash as the file the joined file replaces, so a run that ends after the
     * move and before its record has part 1 recorded in the trash as a replaced version.
     */
    private static function partOneHint(string $partOne, string $joinedPath): TrashRecordHint
    {
        return new TrashRecordHint(role: TrashCopyRole::REPLACED, originalPath: $partOne, takenBy: $joinedPath);
    }
}
