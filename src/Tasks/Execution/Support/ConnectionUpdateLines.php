<?php

declare(strict_types=1);

namespace App\Tasks\Execution\Support;

use App\Core\Logging\LogText;
use App\Core\Utils\CountFormatter;

/**
 * The lines a run's card shows while the run asks the connections to rescan what it changed,
 * which a run of the task worker and a run from the command line write alike.
 */
final class ConnectionUpdateLines
{
    /** The line while the run asks the connections about the title folder at `$titlePath`. */
    public static function started(string $titlePath): string
    {
        return 'Asking connections to rescan ' . LogText::name(basename($titlePath)) . '…';
    }

    /**
     * The line while the end of the run waits for `$app` to list `$titles` moved titles at their
     * new folders before it sends each its metadata refresh, which can take a minute.
     */
    public static function waits(int $titles, string $app): string
    {
        return $titles === 1
            ? sprintf('Waiting for %s to list 1 moved title at its new folder before it refreshes it.', $app)
            : sprintf('Waiting for %s to list %s moved titles at their new folders before it refreshes them.', $app, CountFormatter::format($titles));
    }

    /** The line once the connections were asked. */
    public static function finished(): string
    {
        return 'Connections asked.';
    }
}
