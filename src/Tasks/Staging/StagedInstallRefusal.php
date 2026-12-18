<?php

declare(strict_types=1);

namespace App\Tasks\Staging;

/**
 * Why {@see StagedOutputInstaller} refused or failed an install, which it attaches to its failure
 * so Accept Staged Output can give the Tasks page row a sentence that says why without a file's
 * name. The failures box groups a run's files by that first line, so the sentence that names the
 * file stays in the file's details.
 */
enum StagedInstallRefusal
{
    /** A file took a name the output goes to after the output was staged. */
    case NameTaken;

    /** A file the install moves is no longer there. */
    case FileGone;

    /** A file the install moves changed after the output was staged. */
    case FileChanged;

    /** A subtitle file of the original was not cut with it, so no part would get it. */
    case SubtitlesNotCut;

    /** The trash cannot take a file the install moves there. */
    case TrashRefused;

    /** The row does not say where part 1 of a join goes. */
    case RowIncomplete;

    /** A file could not be moved into place, and every move was put back. */
    case NotMoved;

    /** A file could not be moved into place, and part of the output could not be put back. */
    case PartlyPutBack;
}
