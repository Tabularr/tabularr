<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles;

use App\Core\Files\FileTransfer;
use App\Core\Files\HardLinkCount;
use App\Core\Files\OutputRoom;
use App\Core\Files\TransferOptions;
use App\Core\Models\Result;
use App\Core\Process\WindowsLongPath;
use App\Core\Utils\ResultHandler;
use App\Library\Cleanup\TrashFailure;
use App\Library\Cleanup\TrashFolder;
use App\Library\Cleanup\TrashPathProvider;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Pipeline\Services\FileInstaller;

/**
 * Installs a subtitle file a task changed under its own name, with its original kept in the trash.
 *
 * A file with other names, or a link to one, is written where it stands, so every name sees the
 * change, and a caller asks {@see \App\MediaProcessing\Pipeline\Services\HardLinkGuard} first. Any
 * other file is replaced, which never leaves part of one and needs no right to write the old file.
 */
class SubtitleFileInstall
{
    public function __construct(
        private readonly FileTransfer      $fileTransfer,
        private readonly TrashPathProvider $trashPathProvider,
        private readonly FileInstaller     $fileInstaller,
        private readonly ResultHandler     $resultHandler,
    ) {}

    /**
     * Copies the original to the trash, installs `$text`, and records the edit. A linked file that
     * refuses the write is left as it is, and no copy of it goes to the trash. So is a file whose
     * disk, or the trash's, lacks the room an output needs, which is asked for both before either
     * is written, as an output that waits in Staged Files asks for its own.
     *
     * @return Result<null>
     */
    public function install(TaskRunFile $taskRunFile, string $text, string $label): Result
    {
        $path = $taskRunFile->getRealPath();
        $options = TransferOptions::labeled($label);
        $linked = is_link(WindowsLongPath::forPhp($path)) || HardLinkCount::of($path) > 1;
        if ($linked) {
            $opens = $this->fileTransfer->opensForRewrite($path, $options)->log($this->resultHandler, __METHOD__);
            if ($opens->isFailure()) {
                return Result::fileSystemFailure('Could not write the subtitle')->withCause($opens);
            }
        }
        // The room for the changed text and for the copy of the original is asked for before either
        // is written or a folder is made in the trash, so a full disk leaves both as they were.
        $room = $this->fileTransfer->roomToReplaceContents($path, $text)->log($this->resultHandler, __METHOD__);
        if ($room->isFailure()) {
            return Result::fileSystemFailure('Could not write the subtitle')->withCause($room);
        }
        // A copy a stopped run left there with the same bytes and time is taken as this run's own.
        $archive = $this->trashPathProvider->getTrashVariantFileReusing($path, $path, 'ORIGINAL', TrashFolder::ofTheRun(), copy: OutputRoom::trashCopyOf($path))->log($this->resultHandler, __METHOD__);
        if ($archive->isFailure()) {
            return Result::fileSystemFailure($archive->getFailureReason() === TrashFailure::NoRoom ? 'Could not write the subtitle' : 'Could not archive the original subtitle')->withCause($archive);
        }
        $original = $archive->getValue()->path;
        $copied = $archive->getValue()->alreadyThere
            ? Result::success()
            : $this->fileTransfer->copy($path, $original, TransferOptions::labeled('trash-original-subtitle'))->log($this->resultHandler, __METHOD__);
        if ($copied->isFailure()) {
            return Result::fileSystemFailure('Could not archive the original subtitle')->withCause($copied);
        }
        $taskRunFile->addTrashFile('original_subtitle', $this->trashPathProvider->toTrashRelative($original), originalPath: $path);
        $written = $this->fileTransfer->replaceContents($path, $text, $options)->log($this->resultHandler, __METHOD__);
        if ($written->isFailure()) {
            return Result::fileSystemFailure('Could not write the subtitle')->withCause($written);
        }
        $recorded = $this->fileInstaller->recordInPlaceEdit($taskRunFile, $original)->log($this->resultHandler, __METHOD__);

        return $recorded->isFailure()
            ? Result::fileSystemFailure('Could not record the subtitle edit')->withCause($recorded)
            : Result::success();
    }
}
