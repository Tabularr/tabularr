<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Facts;

/** Where the timing comparison of one subtitle with a subtitle track inside its video stands. */
enum SubtitleComparisonStatus: string
{
    /** The comparison found the offset and the speed that line the subtitle up with the other one. */
    case Found = 'found';

    /** The comparison ran, but no offset fits clearly enough to say how far apart the two are. */
    case Unsure = 'unsure';

    /**
     * The video holds no text track that a check against the audio found in sync, so there is
     * nothing to compare with. It is kept, so the video is not looked at again on every request,
     * and it shows nothing, because only a comparison that ran has something to say about the timing.
     */
    case NoReference = 'no_reference';

    /** Tabularr has not compared the subtitle yet with the track it has to compare it with. This is never kept. */
    case Pending = 'pending';

    /** The subtitle it compares with is being extracted from the video. This is never kept. */
    case Waiting = 'waiting';

    /**
     * There is nothing to compare the subtitle with, and Tabularr has not counted its lines yet,
     * which May be forced needs. This is never kept.
     */
    case Uncounted = 'uncounted';

    /**
     * There is nothing to compare the subtitle with, and the subtitle is a track that is being
     * extracted from the video, so its lines can be counted. This is never kept.
     */
    case Counting = 'counting';

    /** Whether the comparison has an answer to keep, which only one that ended has. */
    public function isSettled(): bool
    {
        return $this === self::Found || $this === self::Unsure || $this === self::NoReference;
    }

    /** Whether a track is being extracted from the video, whose end lets the comparison go on. */
    public function waitsForExtraction(): bool
    {
        return $this === self::Waiting || $this === self::Counting;
    }

    /** Whether the subtitle's lines are still to be counted while there is nothing to compare its timing with. */
    public function countsLinesOnly(): bool
    {
        return $this === self::Uncounted || $this === self::Counting;
    }
}
