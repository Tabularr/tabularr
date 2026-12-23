<?php

declare(strict_types=1);

namespace App\Core\Models;

/**
 * A stop of the whole run, which leaves the file in work for the next run. It is a
 * {@see SkipReason}, so every failure that wraps it is logged at Info, because the file did not fail.
 */
enum RunStop implements WorkStop, SkipReason
{
    /** The run's time limit passed. */
    case TimeLimit;

    /** A person pressed Stop. */
    case Stop;
}
