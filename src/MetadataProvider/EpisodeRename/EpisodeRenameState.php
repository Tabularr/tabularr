<?php

declare(strict_types=1);

namespace App\MetadataProvider\EpisodeRename;

/** What a rename to an episode order does with one file, or why it leaves the file. */
enum EpisodeRenameState
{
    /** It takes the order's number. */
    case Rename;

    /** It has the order's number. */
    case Same;

    /** A special the order does not hold, which no series waits for. */
    case KeptSpecial;

    /** The order does not list its episode, or no match is known. */
    case NotHeld;

    /** A person has to say which episode it is. */
    case Review;

    /** Its episodes are not next to each other in the order. */
    case Apart;

    /** Another file would have the same number. The detail is the path of that file where it keeps its number for a reason of its own. */
    case Conflict;

    /** Its name holds no number that can be written over. */
    case NoNumber;

    /** A folder below its season folder is named after an episode. */
    case FolderNumber;

    /** The new name is longer than its folder allows. */
    case TooLong;

    /** Another file has the new name. The detail is the path of that file where it is one of the series that keeps its name for a reason of its own. */
    case NameTaken;

    /** It needs a new number and the run does not hold it. */
    case NotInRun;

    /** Whether a file in this state keeps its whole series from being renamed. */
    public function stops(): bool
    {
        return match ($this) {
            self::Rename, self::Same, self::KeptSpecial => false,
            default => true,
        };
    }
}
