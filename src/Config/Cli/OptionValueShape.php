<?php

declare(strict_types=1);

namespace App\Config\Cli;

/**
 * How {@see TaskOptionArgParser} reads one `--option key=value`, chosen by the type the task
 * declares for that key.
 */
enum OptionValueShape
{
    /** A JSON list, or the comma shorthand `en,eng`. */
    case List;

    /** A JSON scalar such as `true` or `5000`, else the value as written. */
    case Scalar;

    /** The value as written, so JSON inside it stays text. */
    case Text;
}
