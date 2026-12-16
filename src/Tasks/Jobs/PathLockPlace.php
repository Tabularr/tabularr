<?php

declare(strict_types=1);

namespace App\Tasks\Jobs;

/** Where a lock stands against the paths of a run that wants to start. */
enum PathLockPlace
{
    /** On one of the run's own paths. */
    case OnThePath;

    /** On a folder above one of them. */
    case Above;

    /** On a file or folder under one of them. */
    case Under;
}
