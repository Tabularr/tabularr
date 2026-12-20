<?php

declare(strict_types=1);

namespace App\Tasks\Batch\Contracts;

/**
 * A processor that brings files back into the library that a task moved out of it, as the Undo of
 * Move Files does.
 *
 * The file it takes is never registered where it is, also when a library was made of that folder
 * since and no scan has read it yet, because the record it had in the library it goes back to is the
 * file's own. See {@see \App\Library\Services\ReturningFiles}.
 */
interface TakesFilesBackInterface extends TakesFilesOutsideLibrariesInterface {}
