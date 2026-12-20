<?php

declare(strict_types=1);

namespace App\Tasks\Staging;

use App\Core\Files\FileStamp;
use App\Core\Files\FileTransfer;
use App\Core\Files\LongNamePolicy;
use App\Core\Files\TransferOptions;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\ReaderMessage;
use App\Core\Process\WindowsLongPath;
use App\Core\Utils\ListWords;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Library\Rename\SidecarFiles;
use App\Tasks\Batch\Results\OutputKind;

/**
 * Puts back every move a split's install made, wherever the install stopped, so the folder holds
 * the original and the files that go to the trash with it, such as its subtitles, its NFO file,
 * and its `.trickplay` pictures, as it did before the split, and the parts wait in `.tmp/` again,
 * from where Reject moves them to the trash as it moves any rejected output. Reject of a split
 * whose run stopped while it installed, or whose Accept failed after it placed a part, calls it.
 *
 * The install places the parts and their subtitles first and then sends the original and its
 * files to the trash, as docs/FILE_RESTORE.md "A split stopped while it installs" gives, so the
 * undo brings the original's files back from the trash first, in the reverse order, and takes the
 * parts out of the folder only once every one of them is back, so the folder never holds neither
 * the original nor the parts, and then removes each folder a part's subtitle left empty, such as
 * the part's own folder in a `Subs` folder. Each move is undone only when it was made: its source is gone and
 * its destination holds a file. The original and each subtitle the split cut get back the modified
 * time the row records. An NFO file or a picture records no time, and keeps its own because
 * {@see FileTransfer} carries a file's time into its trash copy and back, also on another disk.
 *
 * A part in the folder is the split's own only while the parts hold together the bytes the row
 * recorded when the split was made, because a part's name is an episode's name and a media
 * manager may have put another file there since. When they do not, nothing is moved and the
 * sentence names the parts, so the row stays for the person to look at.
 */
class SplitInstallUndo
{
    public function __construct(
        private readonly FileTransfer    $fileTransfer,
        private readonly LongNamePolicy  $longNamePolicy,
        private readonly ResultHandler   $resultHandler,
        private readonly LoggerInterface $logger,
    ) {}

    /**
     * Undoes the moves, and returns one sentence for each move that could not be undone, which
     * names where the file is. An empty list means the folder is as it was before the split, or
     * that the row is not a split's.
     *
     * @return list<string>
     */
    public function undo(StagedOutput $row): array
    {
        if (!array_any($row->files, static fn(StagedFile $file): bool => $file->role === StagedFileRole::Part)) {
            return [];
        }
        foreach ($row->files as $file) {
            $this->fileTransfer->forgetFormerName($file->tempPath, $this->placedPath($file) ?? $file->finalPath);
        }

        $placed = [];
        foreach ($row->files as $file) {
            if (!StagedOutputInstaller::isPlaced($file) || is_file(WindowsLongPath::forPhp($file->tempPath))) {
                continue;
            }
            $path = $this->placedPath($file);
            if ($path !== null) {
                $placed[] = [$file, $path];
            }
        }
        $trashed = array_values(array_filter(
            $row->files,
            static fn(StagedFile $file): bool => self::goesWithTheOriginal($file)
                && !file_exists(WindowsLongPath::forPhp($file->tempPath))
                && is_file(WindowsLongPath::forPhp($file->finalPath)),
        ));
        if ($placed === [] && $trashed === []) {
            return [];
        }

        $notTheSplits = $this->notTheSplitsParts($row, $placed);
        if ($notTheSplits !== null) {
            return [$notTheSplits];
        }

        $left = [];
        foreach (array_reverse($trashed) as $file) {
            $left = [...$left, ...$this->backFromTrash($file, self::recordedStamp($row, $file))];
        }
        if ($left !== []) {
            return $left;
        }
        foreach ($placed as [$file, $path]) {
            $left = [...$left, ...$this->backToTemp($file, $path)];
        }
        $this->removePartFolders($row, $placed);

        return $left;
    }

    /**
     * Removes each folder below the original's folder that held a part's subtitle and is empty
     * now, such as the part's own folder in a `Subs` folder, which the install made for it. A
     * folder that holds anything else stays.
     *
     * @param list<array{StagedFile, string}> $placed
     */
    private function removePartFolders(StagedOutput $row, array $placed): void
    {
        $original = array_find($row->files, static fn(StagedFile $file): bool => $file->role === StagedFileRole::Archive && ($file->kind ?? OutputKind::Trash) === OutputKind::Trash);
        if ($original === null) {
            return;
        }
        $folder = PathNormalizer::normalize(dirname($original->tempPath));
        $emptied = [];
        foreach ($placed as [, $path]) {
            for ($parent = PathNormalizer::normalize(dirname($path)); str_starts_with($parent, $folder . '/'); $parent = dirname($parent)) {
                $emptied[] = $parent;
            }
        }
        if ($emptied !== []) {
            $this->fileTransfer->removeCreatedFolders($emptied);
        }
    }

    /** Whether the file is the split's original or a file that goes to the trash with it. */
    private static function goesWithTheOriginal(StagedFile $file): bool
    {
        return $file->role === StagedFileRole::Archive && in_array($file->kind ?? OutputKind::Trash, [OutputKind::Trash, OutputKind::TrashConsumed], true);
    }

    /**
     * A sentence that names the parts in the folder when the parts, in the folder and in `.tmp/`,
     * do not hold the bytes the row recorded, or null when they do.
     *
     * @param list<array{StagedFile, string}> $placed
     */
    private function notTheSplitsParts(StagedOutput $row, array $placed): ?string
    {
        if ($placed === []) {
            return null;
        }
        $placedPaths = [];
        foreach ($placed as [$file, $path]) {
            $placedPaths[$file->tempPath] = $path;
        }
        $bytes = 0;
        foreach ($row->files as $file) {
            if (!$file->role->holdsTemp()) {
                continue;
            }
            $now = FileStamp::of(isset($placedPaths[$file->tempPath]) ? $placedPaths[$file->tempPath] : $file->tempPath);
            $bytes += $now === null ? 0 : $now->size;
        }
        if ($bytes === $row->bytes) {
            return null;
        }

        return sprintf(
            'The folder was not put back, because the parts in it, %s, are not all the files the split made, and one of them may be another file under the name of a part. Move away each one that is not a part of the split, and Reject again.',
            ListWords::joined(array_map(static fn(array $entry): string => basename($entry[1]), $placed)),
        );
    }

    /**
     * The size and time a file of the original had when the file was split, or null when nothing
     * records them. The row records the original's own, and an entry records those of a subtitle
     * the split cut, but an NFO file or a picture moves as it is and records none.
     */
    private static function recordedStamp(StagedOutput $row, StagedFile $file): ?FileStamp
    {
        if ($file->sourceStamp() !== null) {
            return $file->sourceStamp();
        }

        return ($file->kind ?? OutputKind::Trash) === OutputKind::Trash ? $row->sourceStamp() : null;
    }

    /**
     * Moves a file of the original from its trash path back to its place in the folder, with the
     * time `$recorded` gives when there is one, and otherwise with the time of its trash copy.
     *
     * @return list<string>
     */
    private function backFromTrash(StagedFile $file, ?FileStamp $recorded): array
    {
        if ($recorded !== null && FileStamp::ofWithoutEdges($file->finalPath)?->size !== $recorded->size) {
            return [];
        }
        $folder = $this->fileTransfer->createDirectory(dirname($file->tempPath))->log($this->resultHandler, __METHOD__);
        $moved = $folder->isFailure()
            ? $folder
            : $this->fileTransfer->move($file->finalPath, $file->tempPath, TransferOptions::labeled('staged-put-back')->preservingMtime())
                ->log($this->resultHandler, __METHOD__);
        if ($moved->isFailure()) {
            return [sprintf('%s stays in the trash at %s. %s', basename($file->tempPath), $file->finalPath, ReaderMessage::of($moved))];
        }
        if ($recorded !== null) {
            $this->fileTransfer->setModifiedTime($file->tempPath, $recorded->mtime);
        }
        $this->logger->info('Put back from the trash: ' . LogText::path($file->tempPath), LogCategory::forClass(self::class));

        return [];
    }

    /**
     * Moves a part or a part's subtitle from its place in the folder back to `.tmp/`.
     *
     * @return list<string>
     */
    private function backToTemp(StagedFile $file, string $placed): array
    {
        $folder = $this->fileTransfer->createDirectory(dirname($file->tempPath))->log($this->resultHandler, __METHOD__);
        $moved = $folder->isFailure()
            ? $folder
            : $this->fileTransfer->move($placed, $file->tempPath, TransferOptions::labeled('staged-take-back'))->log($this->resultHandler, __METHOD__);
        if ($moved->isFailure()) {
            return [sprintf('%s stays in the folder. %s', basename($placed), ReaderMessage::of($moved))];
        }
        $this->logger->info('Took a part out of the folder: ' . $placed, LogCategory::forClass(self::class));

        return [];
    }

    /** Where the install placed the file, its final name or that name fitted, or null when it is at neither. */
    private function placedPath(StagedFile $file): ?string
    {
        if ($file->finalPath === '') {
            return null;
        }
        if (is_file(WindowsLongPath::forPhp($file->finalPath))) {
            return $file->finalPath;
        }
        $fitted = $this->longNamePolicy->fit($file->finalPath, SidecarFiles::isVideo(basename($file->finalPath)) ? [] : null);

        return $fitted->isSuccess() && is_file(WindowsLongPath::forPhp($fitted->getValue())) ? $fitted->getValue() : null;
    }
}
