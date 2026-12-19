<?php

declare(strict_types=1);

namespace App\Tasks\Batch\Results;

/**
 * The name the task monitor and Staged Files show for a subtitle track a run wrote: its number
 * among the subtitle tracks of the video, counted from 1 as Edit Tracks counts it, and its title,
 * such as "Subtitle 4, English (Converted from ASS)".
 */
final class SubtitleOutputName
{
    /** @param int $ordinal The track's place among the subtitle tracks, counted from 0. */
    public static function of(int $ordinal, string $title): string
    {
        $number = 'Subtitle ' . ($ordinal + 1);

        return trim($title) === '' ? $number : $number . ', ' . trim($title);
    }
}
