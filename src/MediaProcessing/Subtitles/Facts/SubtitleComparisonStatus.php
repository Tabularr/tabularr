<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Facts;

/** Where the timing comparison of one subtitle with another subtitle of its video stands. */
enum SubtitleComparisonStatus: string
{
    /** The comparison found the offset and the speed that line the subtitle up with the other one. */
    case Found = 'found';

    /** The comparison ran, but no offset fits clearly enough to say how far apart the two are. */
    case Unsure = 'unsure';

    /**
     * The video has no other text subtitle, inside it or beside it, to compare with. It is kept,
     * so the video is not looked at again on every request, and it shows nothing, because only a
     * comparison that ran has something to say about the timing.
     */
    case NoReference = 'no_reference';

    /** Tabularr has not compared the subtitle yet. This is never kept. */
    case Pending = 'pending';

    /** The subtitle it compares with is being extracted from the video. This is never kept. */
    case Waiting = 'waiting';

    /** Whether the comparison has an answer to keep, which a pending or a waiting one has not. */
    public function isSettled(): bool
    {
        return $this === self::Found || $this === self::Unsure || $this === self::NoReference;
    }
}
