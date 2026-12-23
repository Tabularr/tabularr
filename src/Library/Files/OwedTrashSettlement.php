<?php

declare(strict_types=1);

namespace App\Library\Files;

/** What settling one owed trash record did, which the run that settles it counts and reports. */
enum OwedTrashSettlement: string
{
    /** The file's row now says it is in the trash, with the copy's path. */
    case RecordedFile = 'recorded_file';

    /** The copy is now a backup copy in `task_trash_copies`. */
    case RecordedCopy = 'recorded_copy';

    /** A file held for a title that was never removed went back where it was. */
    case PutBack = 'put_back';

    /** A copy of a subtitle track, kept for a change of its video that never happened, was deleted. */
    case TakenBack = 'taken_back';

    /** Nothing reached the trash, so the record was taken back. */
    case NothingMoved = 'nothing_moved';

    /** A ledger had recorded the copy already. */
    case AlreadyRecorded = 'already_recorded';

    /** The trash or the library did not answer, so the record waits for a later pass. */
    case Waiting = 'waiting';
}
