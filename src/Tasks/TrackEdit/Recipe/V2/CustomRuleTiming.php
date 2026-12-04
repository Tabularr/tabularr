<?php

declare(strict_types=1);

namespace App\Tasks\TrackEdit\Recipe\V2;

/**
 * When a custom rule runs. Before reads the file as it is and wins over the standard rules.
 * After reads their result and overwrites it.
 *
 * An After rule runs once the default track, the kept tracks and the names are decided, so
 * it may change only titles and the flags no standard rule decides from.
 */
enum CustomRuleTiming: string
{
    case Before = 'before';
    case After = 'after';

    /** @var list<string> The flags an After rule leaves, because the standard rules decide from them. */
    public const array FLAGS_AFTER_LEAVES = ['default', 'forced'];
}
