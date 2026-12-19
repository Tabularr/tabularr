<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Conversion;

/**
 * Why a conversion workflow looked at a subtitle track and left it as it was.
 *
 * The workflow records the case and a task's report words it, so the reason reaches the
 * task monitor without the workflow knowing how a file report reads.
 */
enum TrackLeftReason: string
{
    /** An ASS track whose styling SRT cannot keep, with converting styled tracks off. */
    case Styled = 'styled';
    /** The extracted track holds no text. */
    case Empty = 'empty';
    /** The converter refused the track. */
    case ConversionFailed = 'conversion_failed';
    /** Cleaning found nothing to change in the track. */
    case AlreadyClean = 'already_clean';
    /** The track's language is outside the cleaner's selected languages. */
    case OutsideCleaningLanguages = 'outside_cleaning_languages';
    /** The rewrite found the new track equal to the one in the video. */
    case SameAsVideo = 'same_as_video';
    /** Every cue of the track scores as an ad, so the cleaner keeps the track whole. */
    case EveryCueIsAnAd = 'every_cue_is_an_ad';
    /** The video already holds the SRT track an earlier run added beside the track. */
    case AlreadyAdded = 'already_added';
}
