<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Checks;

/**
 * How a subtitle came to be checked for sync on its video, which `media_subtitle_checks.check_kind`
 * stores.
 */
enum SubtitleCheckKind: string
{
    /** A person marked the subtitle as checked on the New Subtitles page. */
    case Marked = 'marked';

    /** A person said the subtitle still fits its video after the video changed. */
    case StillInSync = 'still_in_sync';

    /** A person saved a timing change in Edit Subtitles, which they made while watching. */
    case TimingSaved = 'timing_saved';

    /**
     * A Tabularr task made a new video or subtitle from a checked one and kept its timing, such
     * as a remux or a cleaning that removes lines, so the check came along.
     */
    case Carried = 'carried';

    /** Tabularr embedded a checked subtitle file into its video, and the check moved into the track. */
    case Embedded = 'embedded';
}
