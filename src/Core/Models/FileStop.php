<?php

declare(strict_types=1);

namespace App\Core\Models;

/**
 * A stop of the work on one file, after which the run goes on to the next file. The file fails, and
 * its failure keeps its level.
 */
enum FileStop implements WorkStop
{
    /** The file's time limit passed. */
    case TimeLimit;
}
