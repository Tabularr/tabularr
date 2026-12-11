<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Timing;

/** Why {@see SpeechAligner} did not line a subtitle up with the speech of its video. */
enum SpeechRefusal: string
{
    /** The subtitle has fewer spoken lines than {@see SpeechAligner::MIN_SPOKEN_LINES}. */
    case TooFewLines = 'too_few_lines';

    /**
     * The time the subtitle's lines span, disc by disc, covers less than
     * {@see SpeechAligner::MIN_PART_COVERAGE} of the video, or less than
     * {@see SpeechAligner::MIN_COVERAGE} with a whole-file ratio under
     * {@see SpeechAligner::PART_RATIO}, so the subtitle belongs to a part of the video or to
     * another cut and no change is sure enough.
     */
    case CoversTooLittle = 'covers_too_little';

    /** The best change does not beat the best one at least two seconds away by the ratio its piece needs. */
    case NotClearlyBest = 'not_clearly_best';

    /** No one shift fits, and too few stretches of the subtitle line up on their own to make pieces of it. */
    case NoPiecesAgree = 'no_pieces_agree';

    /**
     * The video has no audio track in the film's original language, and a dub is timed to its own
     * speech. The aligner never sees which language a track holds, so the caller that picks the
     * track refuses with {@see SpeechAlignment::dubOnly()} before any profile is read.
     */
    case DubOnly = 'dub_only';

    /**
     * The parts the search found cross one another over more than
     * {@see SpeechAligner::MAX_CROSSING_SHARE} of the subtitle's lines, so that many lines would
     * start before a line of another part the file lists above them.
     */
    case PartsCross = 'parts_cross';
}
