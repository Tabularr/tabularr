<?php

declare(strict_types=1);

namespace App\MediaManager;

/** Why a command failed, which tells one the media manager ran from one that never reached it. */
enum MediaManagerCommandFailureReason
{
    /** The media manager took the command and ended it as failed. */
    case RanUnsuccessfully;
}
