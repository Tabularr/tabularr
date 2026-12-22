<?php

declare(strict_types=1);

namespace App\Core\Progress;

/**
 * Asks a progress listener to write the next line at once, right before a line that starts work
 * which calls no listener for a while, such as a request to a server, a wait, or a write of many
 * rows. A line given within the cadence of the line before waits for the next one, so without this
 * the run's card would keep saying what the run did before for as long as that work takes. A
 * listener that does not implement {@see LineChangeListener} is asked nothing.
 */
final class LineChange
{
    public static function before(WorkProgressListener $progress): void
    {
        if ($progress instanceof LineChangeListener) {
            $progress->writeNextLine();
        }
    }
}
