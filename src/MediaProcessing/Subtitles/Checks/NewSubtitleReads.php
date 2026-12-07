<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Checks;

/**
 * Reads what rows of New Subtitles lack before their alerts are known: the facts of a subtitle
 * file's content, the cues of a track inside a video, and the comparison of the timing with
 * another subtitle of the video, as the page's own read after it draws does, and keeps the kinds
 * of alert of each row it read through {@see NewSubtitleAlertRepository}.
 *
 * Read New Subtitles calls it, so a row's alerts are known before a person opens the page, and
 * the page draws them with no read of its own. The delivery layer implements it, because the
 * page's rows are worked out there, and the kernel binds it.
 */
interface NewSubtitleReads
{
    /**
     * Reads these rows and keeps the kinds of alert of each, and answers the ids of the rows that
     * wait for the tracks of a video to be extracted, whose extraction the read started. Such a
     * row is kept as Not Read only when `$keepWaiting` is true, which is the last read a run
     * gives it, so a run that comes back to it reads it once its video is extracted.
     *
     * @param list<NewSubtitleListing> $listings
     * @return list<int>
     */
    public function readRows(array $listings, bool $keepWaiting): array;
}
