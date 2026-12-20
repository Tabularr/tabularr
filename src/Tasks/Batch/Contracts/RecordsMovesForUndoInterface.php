<?php

declare(strict_types=1);

namespace App\Tasks\Batch\Contracts;

/**
 * A processor whose moves and renames are written down for Undo, as the rename tasks write
 * their own, so the run's Undo on the Tasks page and in the task monitor puts each file back.
 *
 * The processor calls `writeMovesForUndo()` of
 * {@see \App\Tasks\Batch\Processors\AbstractBatchProcessor} right before it moves a file, which puts the
 * move into the run's {@see \App\Tasks\User\Rename\RenameMoveList} on the disk, so Undo knows the move of a
 * computer that lost its power right after it. Once the processor returns, the batch takes out a move that
 * was not made, and adds what the outputs of the outcome declare beyond it: each sidecar that followed the
 * file, and a move that was not written down before.
 * A processor that makes folders for its moves writes them down itself with
 * {@see \App\Tasks\User\Rename\RenameMoveList::recordMadeFolders()}, so the Undo removes only the
 * folders the run made when it leaves them empty. Every class that takes this contract is listed
 * in {@see \App\Tasks\User\Rename\RenameMoveList::TASK_CLASSES}, which the Undo reads.
 */
interface RecordsMovesForUndoInterface {}
