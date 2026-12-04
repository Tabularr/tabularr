<?php

declare(strict_types=1);

namespace App\Web\Services\Files;

/**
 * How a player's route names the file it plays, which {@see PlaybackSubjects} turns into the
 * file on disk.
 */
enum PlaybackSource
{
    /** `/ui/files/{mediaFileId}/...`, a library file or the trashed copy of a library row. */
    case LibraryFile;

    /** `/ui/staged/{id}/outputs/{index}/...`, an output that waits on the Staged Files page. */
    case StagedOutput;

    /** `/ui/trash-copies/{id}/...`, a copy a task run kept in the trash, by its copy id. */
    case TrashCopy;
}
