<?php

declare(strict_types=1);

namespace App\MediaServer\Plexmatch;

/**
 * Why a plan gives no file of a series a line, which the run that writes nothing says in plain
 * words. {@see PlexmatchPlan::noLine()} picks the cause that left the most files without one.
 */
enum PlexmatchNoLine: string
{
    /** Each number a line would give belongs to another file, which keeps its own number. */
    case Taken = 'taken';

    /**
     * Each number a line would give belongs to another file, which Plex shows right or which gets
     * no line itself, in a plan of the files Plex shows wrong.
     */
    case TakenShownRight = 'taken_shown_right';

    /** No file that is not right by its name has a sure episode in the order. */
    case Unsure = 'unsure';

    /** Each file that would need a line holds several episodes, and a line names only one. */
    case Doubles = 'doubles';

    /** Plex's own list of the order has the episode of each file it shows wrong at no number, or at several. */
    case NotListed = 'not_listed';

    /** Every file is right by its name. */
    case AllRight = 'all_right';
}
