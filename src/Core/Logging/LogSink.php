<?php

declare(strict_types=1);

namespace App\Core\Logging;

/**
 * A destination for log records.
 *
 * Logger dispatches every record that clears the global threshold to every registered sink.
 * A sink may filter further, such as with a floor of info, and never throws. A broken sink
 * degrades rather than interrupting the work being logged, under locked decision 1.
 */
interface LogSink
{
    public function write(LogRecord $record): void;
}
