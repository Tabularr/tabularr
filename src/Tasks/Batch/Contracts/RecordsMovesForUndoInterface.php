<?php

declare(strict_types=1);

namespace App\Tasks\Batch\Contracts;

/**
 * A processor whose moves and renames the batch writes down for Undo, as the rename tasks write
 * their own, so the run's Undo on the Tasks page and in the task monitor puts each file back.
 *
 * {@see \App\Tasks\Batch\Processors\AbstractBatchProcessor} writes each file's move into the run's
 * {@see \App\Tasks\User\Rename\RenameMoveList} right after the processor returns it, from the
 * outputs the outcome declares: a move from the file's path to the path its
 * {@see \App\Tasks\Batch\Results\OutputKind::Move} output names, and each sidecar that followed it.
 * A processor that makes folders for its moves writes them down itself with
 * {@see \App\Tasks\User\Rename\RenameMoveList::recordMadeFolders()}, so the Undo removes only the
 * folders the run made when it leaves them empty. Every class that takes this contract is listed
 * in {@see \App\Tasks\User\Rename\RenameMoveList::TASK_CLASSES}, which the Undo reads.
 */
interface RecordsMovesForUndoInterface {}
