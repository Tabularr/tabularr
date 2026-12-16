<?php

declare(strict_types=1);

namespace App\Tasks\Execution\Support;

/** What {@see StaleTargetResolver} found out about a file that is gone from its path. */
enum MovedTargetState
{
    /** The file is at another path, and the run may work on it there. */
    case Found;

    /** The file went to the trash, so there is no file to work on. */
    case InTrash;

    /** Another file took its place, and the task takes files out of the library, so it must not take that one. */
    case Replaced;

    /** Another run of the same task holds the file at its new path. */
    case HeldByAnotherRun;

    /** The library does not say where the file went, or names more than one file that could be it. */
    case Unknown;
}
