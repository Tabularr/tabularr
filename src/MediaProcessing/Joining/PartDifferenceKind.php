<?php

declare(strict_types=1);

namespace App\MediaProcessing\Joining;

/** What differs between two parts' tracks that keeps them from being joined. */
enum PartDifferenceKind
{
    /** One part has more tracks than another. */
    case TrackCount;

    /** The track at one position is of another type. */
    case TrackType;

    case Codec;

    case Dimensions;

    case FrameRate;

    case Channels;

    case SampleRate;

    case BitDepth;
}
