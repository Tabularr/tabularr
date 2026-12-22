<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Checks;

/**
 * Who wrote a new version of a subtitle file the New Subtitles page may hold. Tabularr's own work
 * never changes the state of a subtitle on the page, whatever it did to the lines, because the page
 * is for the subtitles that arrive from outside Tabularr. A person checks what a task did in
 * Staged Files and in Edit Subtitles.
 */
enum SubtitleRewrite: string
{
    /** A task of Tabularr's cleaned, retimed, converted, or edited the subtitle, so its state carries over. */
    case ByTabularr = 'by_tabularr';

    /** A person's script task wrote the subtitle, which is a change from outside Tabularr, so a checked one waits again. */
    case ByScript = 'by_script';
}
