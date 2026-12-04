<?php

declare(strict_types=1);

namespace App\Tasks\Execution\Models;

/**
 * Where a task's code comes from: the program, or a script file the user put in the data
 * root's `tasks/` folder. The value is what `/api/v1` answers as a task's `origin`.
 */
enum TaskOrigin: string
{
    /** A task the program ships. */
    case BuiltIn = 'built_in';

    /** A task a script file in `tasks/` declares. */
    case Script = 'script';
}
