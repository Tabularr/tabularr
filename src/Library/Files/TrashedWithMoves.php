<?php

declare(strict_types=1);

namespace App\Library\Files;

/**
 * Records the files a run moved to the trash with another file, such as a video's NFO files, which
 * the run's own ledger never records, because each has no output of its own. The batch that moved
 * them asks once it has recorded its own files, so a run that ends normally leaves none of them to
 * Record Trash Moves, whose notice says the run ended before it recorded them.
 */
interface TrashedWithMoves
{
    /**
     * Records each move of a file that went with another that this process made and finished. A
     * move a Delete Title run holds for its title waits for the title's release, and one a Staged
     * Files row names waits for its Accept or Reject.
     */
    public function recordMovedHere(): void;
}
