<?php

declare(strict_types=1);

namespace App\Core\Models;

use App\Core\ScriptTaskApi;

/**
 * The log level a Result carries.
 *
 * It is the one level vocabulary for Result logging. ResultHandler maps each case onto a
 * Logger method in its exhaustive write() match.
 */
#[ScriptTaskApi('A Result factory takes a level.')]
enum LogLevel: string
{
    case Echo = 'echo';
    case Debug = 'debug';
    case Verbose = 'verbose';
    case Info = 'info';
    case Notice = 'notice';
    case Warning = 'warning';
    case Error = 'error';
}
