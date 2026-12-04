<?php

declare(strict_types=1);

namespace App\MediaManager\Models;

/**
 * Whether the folder matches, the path update is accepted, or this run sends no update.
 *
 * `HoldsAnotherTitle` refuses the rename: the folder's own id names a live title, and the
 * media manager holds another one, so its suggested name is the other title's.
 */
enum MediaManagerFolderRenameState
{
    case AlreadyMatches;
    case Requested;
    case AlreadyRequested;
    case Unsupported;
    case HoldsAnotherTitle;
}
