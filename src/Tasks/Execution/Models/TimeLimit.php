<?php

declare(strict_types=1);

namespace App\Tasks\Execution\Models;

/** Identifies the elapsed-time limit that stops task work. */
enum TimeLimit
{
    case PerFile;
    case PerRun;
}
