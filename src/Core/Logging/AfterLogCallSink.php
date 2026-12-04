<?php

declare(strict_types=1);

namespace App\Core\Logging;

/**
 * A sink that acts once a log call has reached every sink.
 *
 * {@see Logger::log()} calls it after the call's last line is written and no file lock is
 * held, so the sink can do I/O that logs lines of its own without splitting the call's.
 */
interface AfterLogCallSink
{
    public function afterLogCall(): void;
}
