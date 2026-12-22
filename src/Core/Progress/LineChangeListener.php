<?php

declare(strict_types=1);

namespace App\Core\Progress;

/**
 * A progress listener that writes the next line it is given even inside its cadence window,
 * because that line says the run moved to other work.
 *
 * A task's line is written at most every few tenths of a second, and a line given inside that
 * window waits for the next one. A line that starts work which calls no listener for a long while,
 * such as fetching a chunk of titles from a provider, would then wait that long, and the run's card
 * would keep saying what the run did before. A service calls {@see writeNextLine()} right before
 * such a line, and asks nothing of a listener that does not implement this interface.
 */
interface LineChangeListener
{
    /** Writes the next line the listener is given at once, whatever its cadence. */
    public function writeNextLine(): void;
}
