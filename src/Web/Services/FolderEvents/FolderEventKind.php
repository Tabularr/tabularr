<?php

declare(strict_types=1);

namespace App\Web\Services\FolderEvents;

/** What happened to the files of one folder history event. */
enum FolderEventKind: string
{
    /** The first files found in the folder, which says nothing about when they were downloaded. */
    case Added = 'added';

    case Found = 'found';
    case Returned = 'returned';
    case Missing = 'missing';
    case Moved = 'moved';
    case Renamed = 'renamed';

    /** A later version of the same file took its place. */
    case Replaced = 'replaced';

    /** The file changed on disk at its own path. */
    case Changed = 'changed';

    /** A task changed the file or what is recorded about it. */
    case Task = 'task';

    case Tagged = 'tagged';
    case Trashed = 'trashed';
    case Restored = 'restored';

    /** The file's content went into other files, as a split or an embedded subtitle does. */
    case Consumed = 'consumed';

    /** The row ended for another reason, which the event's reason names. */
    case Removed = 'removed';
}
