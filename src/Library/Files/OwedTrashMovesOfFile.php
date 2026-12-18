<?php

declare(strict_types=1);

namespace App\Library\Files;

/**
 * Records the moves into the trash that a run made with a file and that no ledger records yet,
 * as Record Trash Moves would a few seconds later, so a restore of the file right after a run that
 * was stopped before it recorded them finds the NFO files that went with it.
 */
interface OwedTrashMovesOfFile
{
    /** Records each owed move of the file `$mediaFileId` whose run ended, and leaves the rest for Record Trash Moves. */
    public function record(int $mediaFileId): void;
}
