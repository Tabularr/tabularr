<?php

declare(strict_types=1);

namespace App\MediaProcessing\Conversion;

/** The step at which {@see MkvConversion} stopped, which the task that asked for it words for a person. */
enum MkvConversionFailure
{
    /** MediaInfo could not read the original. */
    case OriginalUnread;

    /** MediaInfo read the original and found no duration to check the output against. */
    case OriginalWithoutDuration;

    case Remux;

    /** The output lacks frames of the video that could not be put back. The message says how many. */
    case FramesMissing;

    case OutputUnread;
    case OutputWithoutDuration;

    /** The message holds the two durations. */
    case DurationDiffers;

    /** The output is longer by the seconds the original's edit list hides at its start. The message says how many. */
    case HiddenStart;

    case Install;
}
