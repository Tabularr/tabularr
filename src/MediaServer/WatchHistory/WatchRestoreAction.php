<?php

declare(strict_types=1);

namespace App\MediaServer\WatchHistory;

/** What a restore does with one account's state of one item. */
enum WatchRestoreAction: string
{
    /** It is as the save has it. */
    case Same = 'same';
    case Change = 'change';

    /** The account played it after the save. */
    case PlayedSince = 'played_since';

    /** The server holds more than the save, and the restore only adds. */
    case AlreadyMore = 'already_more';

    /** The change would take something away in a library the save does not cover. */
    case OutsideTheSave = 'outside';
}
