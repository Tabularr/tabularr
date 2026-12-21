<?php

declare(strict_types=1);

namespace App\Tasks\Batch\Contracts;

use App\Core\Models\Result;
use App\Tasks\Results\TaskResultRecorder;

/**
 * A task that knows where each of its files goes before it works on the file, as a run of a plan does,
 * so the batch processor has it write down the moves of a batch of files before the first of them moves:
 * the title folders the media servers are owed for, what Sonarr and Radarr record for each file, and the
 * run's Undo list, each with one sync of the disk in place of two syncs for each file.
 * {@see \App\Tasks\Batch\Processors\AbstractBatchProcessor} gives both methods, and the task says where its
 * files go through its `movesAheadOf()`.
 */
interface WritesMovesAheadInterface extends RecordsMovesForUndoInterface
{
    /**
     * Writes down the moves of these files ahead, which a failure leaves each file to write as it moves.
     *
     * @param list<string> $paths
     * @return Result<null>
     */
    public function writeMovesAhead(array $paths, ?TaskResultRecorder $recorder): Result;

    /** Takes each move written down ahead that its file did not make out of the Undo list again. */
    public function settleMovesAhead(): void;
}
