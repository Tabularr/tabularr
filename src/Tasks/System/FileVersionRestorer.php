<?php

declare(strict_types=1);

namespace App\Tasks\System;

use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Library\Cleanup\TrashFolder;
use App\Library\Files\TrashCopyRepository;
use App\Library\Restore\FileRestoreService;
use App\Tasks\TrackEdit\TrackPropertyReverter;

/**
 * Restores an ended file version through {@see FileRestoreService}, for the media page's
 * Restore and for {@see FileRestoreSystemTask}, with the trash path a run recorded for a
 * version older than `media_file_trash_entries`.
 */
final class FileVersionRestorer
{
    public function __construct(
        private readonly FileRestoreService $fileRestoreService,
        private readonly TrashCopyRepository $trashCopies,
        private readonly ResultHandler $resultHandler,
        private readonly TrackPropertyReverter $trackPropertyReverter,
    ) {}

    /**
     * Puts the version back on disk and makes its row the live one. A version an in-place track
     * edit replaced has no copy, so its old properties are written back into the file instead.
     * A live version, a version whose bytes are gone and a refused destination are failures.
     * A file the restore moves out of the way goes to `$folder`, the restoring task's folder of
     * the trash.
     *
     * @return Result<array{restored_media_file_id: int, restored_path: string, superseded_media_file_id: int|null, source_path: string, subtitles?: string}>
     */
    public function restore(int $mediaFileId, TrashFolder $folder): Result
    {
        $revert = $this->trackPropertyReverter->check($mediaFileId);
        if ($revert->hasRecord) {
            return $this->trackPropertyReverter->revert($revert)->log($this->resultHandler, __METHOD__);
        }

        $restored = $this->fileRestoreService
            ->restore($mediaFileId, $folder, $this->recordedOriginalCopy($mediaFileId))
            ->log($this->resultHandler, __METHOD__);
        if ($restored->isSuccess()) {
            $this->trashCopies->deleteOriginalCopiesOf($mediaFileId)->log($this->resultHandler, __METHOD__);
        }

        return $restored;
    }

    /**
     * The trash path a run recorded for this file's original in `task_trash_copies`, or null.
     *
     * It is consulted only for a version older than `media_file_trash_entries`, whose run
     * recorded the copy in runtime.db and which R38 carried across. The trash path builder
     * uniquifies collisions, so such a copy is not always named after the original, and the
     * run's own record is the closest thing to the truth that survives. A miss means the
     * resolver falls back to the original filename.
     */
    private function recordedOriginalCopy(int $mediaFileId): ?string
    {
        $found = $this->trashCopies->originalCopyOf($mediaFileId)->log($this->resultHandler, __METHOD__);
        if ($found->isFailure()) {
            return null;
        }
        $path = trim($found->getValue());

        return $path !== '' ? $path : null;
    }
}
