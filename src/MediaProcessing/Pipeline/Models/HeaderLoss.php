<?php

declare(strict_types=1);

namespace App\MediaProcessing\Pipeline\Models;

/** The reason of a failed edit that left a person's own file changed. */
enum HeaderLoss
{
    /** The bytes the edit changed could not all be put back, so the file may be damaged. */
    case NotPutBack;
}
