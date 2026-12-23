<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Checks;

/**
 * How a subtitle came to be checked for sync on its video, which `media_subtitle_checks.check_kind`
 * stores. A check counts by its subtitle and its video whatever its kind. A stored kind that no
 * case names, such as `timing_saved` on a check that a timing saved in Edit Subtitles recorded,
 * reads as {@see self::Marked} in {@see SubtitleCheck::fromRow()}, because a person's action made
 * that check, so it stays a check.
 */
enum SubtitleCheckKind: string
{
    /** A person marked the subtitle as checked on the New Subtitles page, or with the task Mark New Subtitles as Checked. */
    case Marked = 'marked';

    /** A person said the subtitle still fits its video after the video changed. */
    case StillInSync = 'still_in_sync';

    /**
     * Tabularr made a new video or subtitle from a checked one, such as a remux, a sync, or a part
     * of a split, so the check a person made came along.
     */
    case Carried = 'carried';

    /** Tabularr embedded a checked subtitle file into its video, and the check moved into the track. */
    case Embedded = 'embedded';
}
