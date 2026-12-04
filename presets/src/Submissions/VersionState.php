<?php

declare(strict_types=1);

namespace PresetSite\Submissions;

/**
 * Where a version of a preset is on its way.
 */
enum VersionState: string
{
    case Waiting = 'waiting';

    /** It was approved. One of a preset's approved versions is public, and the older ones can be downloaded. */
    case Approved = 'approved';

    case Refused = 'refused';

    /** It was public, or waited for a place beside one that was, and the preset was taken down. */
    case Removed = 'removed';
}
