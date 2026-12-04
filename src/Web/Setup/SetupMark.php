<?php

declare(strict_types=1);

namespace App\Web\Setup;

/** How a checklist line stands: set, set in a way worth a look, or not set yet. */
enum SetupMark: string
{
    case Done = 'done';
    case Warn = 'warn';
    case Todo = 'todo';
}
