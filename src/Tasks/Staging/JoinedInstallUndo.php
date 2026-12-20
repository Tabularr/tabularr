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
use App\Core\Utils\ResultHandler;
use App\Library\Rename\SidecarFiles;
use App\Tasks\Batch\Results\OutputKind;

/**
 * Puts back every move a join's install made, wherever the install stopped, so part 1, the later
 * parts, and their subtitles are in their folder again and the joined file and the joined
 * subtitles wait in `.tmp/` as they did before the install. An install that fails before part 1
 * has gone calls it, and so does Reject of a join whose run stopped while it installed.
 *
 * The moves are undone in the reverse order of the install, which docs/FILE_RESTORE.md "A join
 * stopped while it installs" gives, and each one only when it was made: its source is gone and its
 * destination holds the file. A part in the trash is told by its size, because a move between
 * disks dates the trash copy to the move, and it gets back the modified time its row records. A
 * copy made ahead to a trash on another disk, whose part is still in the folder, is deleted, so
 * the trash holds nothing of a join that was put back.
 */
class JoinedInstallUndo
{
    public function __construct(
        private readonly FileTransfer    $fileTransfer,
        private readonly LongNamePolicy  $longNamePolicy,
        private readonly ResultHandler   $resultHandler,
        private readonly LoggerInterface $logger,
    ) {}

    /**
     * Undoes the moves, and returns one sentence for each move that could not be undone, which
     * names where the file is. An empty list means the folder is as it was before the install.
     *
     * @param list<StagedFile> $files
     * @return list<string>
     */
    public function undo(array $files): array
    {
        foreach ($files as $file) {
            $this->fileTransfer->forgetFormerName($file->tempPath, $this->placedPath($file) ?? $file->finalPath);
        }
        $left = [];
        foreach ($files as $file) {
            if (StagedOutputInstaller::isCopiedAhead($file) && !@unlink(WindowsLongPath::forPhp($file->finalPath))) {
                $left[] = sprintf('A copy of %s stays in the trash at %s.', basename($file->tempPath), $file->finalPath);
            }
        }
        foreach ($files as $file) {
            if ($file->role === StagedFileRole::ReplacedPart) {
                $left = [...$left, ...$this->backFromTrash($file)];
            }
        }
        foreach ($files as $file) {
            if ($file->role === StagedFileRole::FollowingSidecar && $this->wasMoved($file->tempPath, $file->finalPath)) {
                $renamed = $this->fileTransfer->rename($file->finalPath, $file->tempPath)->log($this->resultHandler, __METHOD__);
                if ($renamed->isFailure()) {
                    $left[] = sprintf('%s keeps the joined name %s.', basename($file->tempPath), basename($file->finalPath));
                }
            }
        }
        foreach ($files as $file) {
            if ($file->role === StagedFileRole::Archive && $file->kind === OutputKind::TrashJoined) {
                $left = [...$left, ...$this->backFromTrash($file)];
            }
        }
        foreach ([StagedFileRole::Joined, StagedFileRole::JoinedSidecar] as $role) {
            foreach ($files as $file) {
                if ($file->role === $role) {
                    $left = [...$left, ...$this->backToTemp($file)];
                }
            }
        }

        return $left;
    }

    /**
     * Moves a part from its trash path back to its place in the folder, with the time its row
     * records.
     *
     * @return list<string>
     */
    private function backFromTrash(StagedFile $file): array
    {
        $recorded = $file->sourceStamp();
        if ($recorded === null || is_file(WindowsLongPath::forPhp($file->tempPath)) || FileStamp::ofWithoutEdges($file->finalPath)?->size !== $recorded->size) {
            return [];
        }
        $moved = $this->fileTransfer->move($file->finalPath, $file->tempPath, TransferOptions::labeled('staged-put-back')->preservingMtime())
            ->log($this->resultHandler, __METHOD__);
        if ($moved->isFailure()) {
            return [sprintf('%s stays in the trash at %s. %s', basename($file->tempPath), $file->finalPath, ReaderMessage::of($moved))];
        }
        $this->fileTransfer->setModifiedTime($file->tempPath, $recorded->mtime);
        $this->logger->info('Put back from the trash: ' . LogText::path($file->tempPath), LogCategory::forClass(self::class));

        return [];
    }

    /**
     * Moves the joined file or a joined subtitle from its place in the folder back to `.tmp/`.
     *
     * @return list<string>
     */
    private function backToTemp(StagedFile $file): array
    {
        $placed = $this->placedPath($file);
        if ($placed === null || is_file(WindowsLongPath::forPhp($file->tempPath))) {
            return [];
        }
        $folder = $this->fileTransfer->createDirectory(dirname($file->tempPath))->log($this->resultHandler, __METHOD__);
        $moved = $folder->isFailure()
            ? $folder
            : $this->fileTransfer->move($placed, $file->tempPath, TransferOptions::labeled('staged-take-back'))->log($this->resultHandler, __METHOD__);
        if ($moved->isFailure()) {
            return [sprintf('%s stays in the folder. %s', basename($placed), ReaderMessage::of($moved))];
        }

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

    private function wasMoved(string $from, string $to): bool
    {
        return !file_exists(WindowsLongPath::forPhp($from)) && file_exists(WindowsLongPath::forPhp($to));
    }
}
