<?php

declare(strict_types=1);

namespace App\Tasks\Batch\Contracts;

/**
 * A processor that writes its moves and renames into the run's list for Undo itself, through
 * {@see \App\Tasks\User\Rename\RenameMoveList}, rather than through `writeMovesForUndo()` of
 * {@see RecordsMovesForUndoInterface}, as Rename Files, Rename from Template, and Rename to Episode
 * Order do. The batch processor writes down whether the run asks connections to rescan before the
 * run's first file, as it does with the first move of a task that takes the other contract, because a
 * run that took the choice from its option tiers stores it nowhere else, and its Undo asks the servers
 * as the run did. Every class of {@see \App\Tasks\User\Rename\RenameMoveList::TASK_CLASSES} takes one
 * of the two contracts.
 */
interface KeepsItsOwnUndoListInterface {}
