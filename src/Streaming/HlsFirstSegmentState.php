<?php

declare(strict_types=1);

namespace App\Streaming;

/** What the first segment of an HLS session says about the whole session. */
enum HlsFirstSegmentState
{
    /** ffmpeg has written no picture yet and can still write one. */
    case Waiting;

    /** The segment holds a picture, or the file has no video to hold one of. */
    case Ready;

    /** ffmpeg is past the segment or has ended, and the segment holds no picture or was never written. */
    case NoPicture;
}
