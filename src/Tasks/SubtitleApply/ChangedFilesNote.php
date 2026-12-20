<?php

declare(strict_types=1);

namespace App\Tasks\SubtitleApply;

use App\Core\Utils\ListWords;
use App\Core\Utils\NameMark;

/**
 * The sentence that names the files a run from Edit Subtitles left because they changed after
 * the dialog read them, which the run's closing line and the dialog's toast show. It names at most
 * {@see ListWords::LISTED} files and counts the rest, because the Task Dashboard row, the toast,
 * the Events page, and a notification show the sentence, and each file's row names it.
 */
final class ChangedFilesNote
{
    /**
     * The reason a file's row gives, `{file}` its file name, which Edit Subtitles finds the files a
     * run left by. {@see SkipsFilesOffThePlan} declares the same text as a literal, because a skip
     * reason is one, and `ChangedFilesNoteTest` keeps the two equal.
     */
    public const string REASON = '{file} changed after ' . NameMark::OPEN . 'Edit Subtitles' . NameMark::CLOSE . ' read it, so it was left as it is. Open it in ' . NameMark::OPEN . 'Edit Subtitles' . NameMark::CLOSE . ' again';

    /** The reason of one file's row, as the task fills {@see REASON} for it. */
    public static function reasonFor(string $fileName): string
    {
        return str_replace('{file}', $fileName, self::REASON);
    }

    /** @param list<string> $names The file names, in the run's order. */
    public static function of(array $names): string
    {
        return match (count($names)) {
            0       => '',
            1       => 'The file ' . $names[0] . NameMark::fromStars(' changed after *Edit Subtitles* read it, so it was left as it is. Open it in *Edit Subtitles* again.'),
            default => 'The files ' . ListWords::bounded($names) . NameMark::fromStars(' changed after *Edit Subtitles* read them, so they were left as they are. Open them in *Edit Subtitles* again.'),
        };
    }
}
