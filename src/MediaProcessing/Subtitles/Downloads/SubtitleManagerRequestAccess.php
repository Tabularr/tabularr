<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Downloads;

use App\Core\Files\WritePolicy;
use App\Core\Files\WriteRefusal;

/**
 * Whether Library Access lets a request to the subtitle manager change a subtitle file.
 *
 * Delete and Blacklist and Ask Bazarr to Sync make the subtitle manager delete or rewrite the
 * file, as Delete Title makes Sonarr delete one, so Library Access set to Read Only, for every
 * library or for the subtitle's own, stops them. Whether Tabularr itself can write in the folder
 * does not, because the subtitle manager changes the file, often as another user.
 */
final class SubtitleManagerRequestAccess
{
    /** Why Library Access stops a request about this subtitle file, or empty when it lets it go. */
    public static function refusal(WritePolicy $writePolicy, string $path): string
    {
        $verdict = $writePolicy->verdictFor($path);

        return in_array($verdict->refusal, [WriteRefusal::GlobalReadOnly, WriteRefusal::LibraryReadOnly], true) ? $verdict->message : '';
    }
}
