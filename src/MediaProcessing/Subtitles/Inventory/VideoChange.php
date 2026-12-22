<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Inventory;

/**
 * How a video was replaced, which decides what {@see EmbeddedTrackCarry} does with the checks of
 * its subtitle tracks.
 */
enum VideoChange
{
    /** A task of Tabularr's made the new video from the old one and kept its timing, as a remux does. */
    case KeptTiming;

    /** A task of Tabularr's cut, split, or joined the video, so every cue may sit elsewhere. */
    case Cut;

    /**
     * The video came from outside Tabularr, such as an upgrade by Sonarr or a video a person's
     * script task made, so it may have another intro or frame rate.
     */
    case Outside;
}
