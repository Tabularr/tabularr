<?php

declare(strict_types=1);

namespace App\Core\Logging;

/**
 * The sink of the shared `app.log`, which leaves out a line a task log already holds.
 *
 * A process filing its lines under a task's own log, such as a scan's lane child or the
 * worker running a job, writes each line there. Below warning the same line in `app.log`
 * only doubles the bytes: one first scan wrote 20.4 million lines to both files, 8.2 GB, and
 * rotated `app.log` every 30 seconds. A warning or an error still reaches `app.log`, so the
 * aggregate keeps every fault whichever process logged it.
 *
 * {@see ProcessLogRouter::filesUnderTaskLog()} answers per record, because a worker files
 * under a task log only while it runs a job.
 */
final readonly class AppLogSink implements LogSink
{
    public function __construct(
        private FileLogSink $file,
        private ProcessLogRouter $router,
    ) {}

    #[\Override]
    public function write(LogRecord $record): void
    {
        if ($this->router->filesUnderTaskLog() && !LogThreshold::Warning->allows($record->level)) {
            return;
        }
        $this->file->write($record);
    }

    /** Releases the file, which reopens on the next write. */
    public function close(): void
    {
        $this->file->close();
    }
}
