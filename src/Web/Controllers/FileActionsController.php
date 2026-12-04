<?php

declare(strict_types=1);

namespace App\Web\Controllers;

use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\ReaderMessage;
use App\Core\Utils\ResultHandler;
use App\Library\Files\MediaFileRepository;
use App\Tasks\System\FileRestoreLauncher;
use App\Web\Http\ApiResponder;
use App\Web\Http\Request;
use App\Web\Http\Response;

/**
 * Restores an ended file version from the trash.
 *
 * Move, copy and rename live in {@see PathActionController}, and Move to Trash in
 * {@see SelectionTrashController}, the Delete dialog.
 */
final class FileActionsController
{
    public function __construct(
        private readonly LoggerInterface                  $logger,
        private readonly FileRestoreLauncher             $fileRestoreLauncher,
        private readonly MediaFileRepository             $mediaFileRepository,
        private readonly ResultHandler                   $resultHandler,
    ) {}

    /**
     * POST /ui/files/{mediaFileId}/restore
     *
     * Queues Restore File Version for the ended version named by `{mediaFileId}`, the soft-deleted
     * row rather than the replacement that took its place. It answers the job id, and the
     * page follows the job to its end.
     *
     * An unknown version and the live version are refused here, because the job would only
     * fail on them. A refused launch answers 409 with the task engine's reason.
     */
    public function restore(Request $request): Response
    {
        $mediaFileId = $request->getIntRoute('mediaFileId', 0);
        $this->logger->debug('restore: mediaFileId=' . $mediaFileId, LogCategory::forClass(self::class));

        if ($mediaFileId < 1) {
            $this->logger->notice('restore invalid media_file_id=' . $mediaFileId, LogCategory::forClass(self::class));
            return ApiResponder::error('Invalid media_file_id', 400, 'validation_error');
        }

        $read = $this->mediaFileRepository->findFileById($mediaFileId)->log($this->resultHandler, __METHOD__);
        if ($read->isFailure()) {
            return ApiResponder::error(ReaderMessage::of($read), 503, 'db_error');
        }
        $version = $read->getValue();
        if ($version === null) {
            $this->logger->notice('restore unknown media_file_id=' . $mediaFileId, LogCategory::forClass(self::class));
            return ApiResponder::error('Tabularr has no record of this version.', 404, 'restore_failed');
        }
        if ($version->deletedAt === null) {
            $this->logger->notice('restore refused for the live media_file_id=' . $mediaFileId, LogCategory::forClass(self::class));
            return ApiResponder::error('This version is already the live file, so there is nothing to restore.', 409, 'restore_failed');
        }

        $launched = $this->fileRestoreLauncher->launch($mediaFileId, $version->filePath, 'manual');
        if ($launched->isFailureOrNoOp()) {
            // 409, not 500: a read-only library or a path outside every library is a state
            // the user can act on.
            return ApiResponder::error(ReaderMessage::of($launched), 409, 'restore_failed');
        }

        /** @var array<string, mixed> $payload */
        $payload = $launched->getValue();

        return ApiResponder::ok($payload);
    }
}
