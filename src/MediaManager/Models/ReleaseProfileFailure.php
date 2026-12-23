<?php

declare(strict_types=1);

namespace App\MediaManager\Models;

/** Why a release profile was not added, for a caller that has to say more than that it failed. */
enum ReleaseProfileFailure
{
    /** The media manager kept the new profile without its tag, and Tabularr deleted that profile again. */
    case KeptWithoutTag;

    /**
     * The media manager kept the new profile without its tag, or did not show it, and Tabularr could
     * not delete it, so a person has to look at it.
     */
    case LeftWithoutTag;
}
