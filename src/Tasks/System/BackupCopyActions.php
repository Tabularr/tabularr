<?php

declare(strict_types=1);

namespace App\Tasks\System;

use App\Library\Files\TrashCopy;
use App\Library\Files\TrashCopyRole;
use App\Library\Restore\BackupCopyRestorer;
use App\Tasks\Staging\StagedOutputReturner;

/**
 * What Settings, Trash offers for one backup copy: Restore, Return to Staged Files, a version
 * restore, or a grayed-out button with its reason. The page asks once per rendered row, and the
 * launch asks again, so a state that moved on is refused with the same sentence.
 */
class BackupCopyActions
{
    public function __construct(
        private readonly BackupCopyRestorer $restorer,
        private readonly StagedOutputReturner $returner,
    ) {}

    /**
     * What the row offers from the copy's record alone, which Settings, Trash shows and launches
     * from without opening a path. The task's own check refuses with its reason when the disk
     * disagrees.
     */
    public function fromRecord(TrashCopy $copy): BackupCopyAction
    {
        if ($copy->role === TrashCopyRole::REJECTED) {
            return new BackupCopyAction(BackupCopyActionKind::ReturnToStaged, $copy->sourcePath, '');
        }
        if ($copy->role === TrashCopyRole::ORIGINAL && $copy->originalPath === null) {
            return new BackupCopyAction(BackupCopyActionKind::RestoreVersion, $copy->sourcePath, '');
        }
        $check = $this->restorer->checkRecord($copy);

        return new BackupCopyAction(BackupCopyActionKind::Restore, $check->destination ?? $copy->sourcePath, $check->refusal);
    }

    public function for(TrashCopy $copy): BackupCopyAction
    {
        if ($copy->role === TrashCopyRole::REJECTED) {
            $refusal = $this->returner->refusal($copy);

            return new BackupCopyAction(BackupCopyActionKind::ReturnToStaged, $copy->sourcePath, $refusal);
        }

        // Only a version older than the media ledger has this role, and a version restore makes
        // its row live again, which moving the bytes alone would not.
        if ($copy->role === TrashCopyRole::ORIGINAL && $copy->originalPath === null) {
            return new BackupCopyAction(BackupCopyActionKind::RestoreVersion, $copy->sourcePath, '');
        }

        $check = $this->restorer->check($copy);

        return new BackupCopyAction(BackupCopyActionKind::Restore, $check->destination ?? $copy->sourcePath, $check->refusal);
    }
}
