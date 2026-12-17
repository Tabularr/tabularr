<?php

declare(strict_types=1);

namespace App\Tasks\SubtitleApply;

use App\Core\Utils\ListWords;

/**
 * The sentence of a run's closing line that names the files a run from Edit Subtitles left
 * because they changed after the dialog read them, which the toast shows. It names at most
 * {@see ListWords::LISTED} files and counts the rest, because the Task Dashboard row, the toast,
 * the Events page, and a notification show the sentence, and each file's row names it.
 */
final class ChangedFilesNote
{
    /** @param list<string> $names The file names, in the run's order. */
    public static function of(array $names): string
    {
        return match (count($names)) {
            0       => '',
            1       => 'The file ' . $names[0] . ' changed after Edit Subtitles read it, so it was left as it is. Open it in Edit Subtitles again.',
            default => 'The files ' . ListWords::bounded($names) . ' changed after Edit Subtitles read them, so they were left as they are. Open them in Edit Subtitles again.',
        };
    }
}
