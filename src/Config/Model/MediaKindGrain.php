<?php

declare(strict_types=1);

namespace App\Config\Model;

/**
 * The levels a file's identity is measured at, which {@see MediaKind::grain()} answers.
 *
 * A movie is one title. A series is a title of seasons and episodes, and an album a title of
 * discs and tracks, so both carry a volume and an entry number. See docs/MEDIA_IDENTITY.md.
 */
enum MediaKindGrain
{
    case Title;
    case VolumeAndEntry;
}
