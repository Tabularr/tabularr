<?php

declare(strict_types=1);

namespace App\Tasks\System;

use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Library\Files\OwedTrashMovesOfFile;
use App\Library\Files\OwedTrashRecords;
use App\Library\Files\OwedTrashRecordSettler;
use App\Library\Files\TrashedWithMoves;
use App\Tasks\Staging\StagedOutputRepository;
use Override;

/**
 * Records the owed moves of one file as {@see RecordTrashMovesSystemTask} records every owed
 * move: only a move whose run ended, and never one a Staged Files row holds for its Accept or
 * Reject. A restore asks for it before it looks for the NFO files trashed with the file.
 *
 * It also records the moves of files that went to the trash with another file that this
 * process made, for the batch that made them, see {@see TrashedWithMoves}.
 */
final class OwedTrashMovesOfFileRecorder implements OwedTrashMovesOfFile, TrashedWithMoves
{
    public function __construct(
        private readonly OwedTrashRecords $records,
        private readonly OwedTrashRecordOwners $owners,
        private readonly OwedTrashRecordSettler $settler,
        private readonly StagedOutputRepository $stagedOutputs,
        private readonly ResultHandler $resultHandler,
    ) {}

    #[Override]
    public function record(int $mediaFileId): void
    {
        if ($mediaFileId < 1) {
            return;
        }
        $found = $this->records->ofFile($mediaFileId)->log($this->resultHandler, __METHOD__);
        if ($found->isFailure() || $found->getValue() === []) {
            return;
        }
        $held = $this->stagedOutputs->heldTrashPathKeys()->log($this->resultHandler, __METHOD__);
        if ($held->isFailure()) {
            return;
        }
        $owners = clone $this->owners;
        $this->settler->reset();
        $now = time();
        foreach ($found->getValue() as $record) {
            if ($owners->isOver($record, $now) && !isset($held->getValue()[PathNormalizer::onDiskKey($record->trashPath)])) {
                $this->settler->settle($record, $record->runTaskKey, $record->videoBefore !== null && $this->stagedOutputs->mayWaitAt($record->anchorPath, $record->runTaskKey))->log($this->resultHandler, __METHOD__);
            }
        }
    }

    #[Override]
    public function recordMovedHere(): void
    {
        $found = $this->records->movedWithHere()->log($this->resultHandler, __METHOD__);
        if ($found->isFailure() || $found->getValue() === []) {
            return;
        }
        $held = $this->stagedOutputs->heldTrashPathKeys()->log($this->resultHandler, __METHOD__);
        if ($held->isFailure()) {
            return;
        }
        $this->settler->reset();
        foreach ($found->getValue() as $record) {
            if (!isset($held->getValue()[PathNormalizer::onDiskKey($record->trashPath)])) {
                $this->settler->settleMovedHere($record, $record->runTaskKey)->log($this->resultHandler, __METHOD__);
            }
        }
    }
}
