<?php

declare(strict_types=1);

namespace App\MediaInfo\Compare;

use App\MediaInfo\Display\MediaInfoDisplayLabels;

/**
 * The kinds of track a compare pairs, in the order it lists them. Each value is the
 * {@see MediaInfoDisplayLabels} kind of the same name.
 */
enum TrackKind: string
{
    case Video = MediaInfoDisplayLabels::KIND_VIDEO;
    case Audio = MediaInfoDisplayLabels::KIND_AUDIO;
    case Text = MediaInfoDisplayLabels::KIND_TEXT;
}
