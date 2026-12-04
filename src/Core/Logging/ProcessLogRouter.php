<?php

declare(strict_types=1);

namespace App\Core\Logging;

/**
 * The per-process log's destination, re-pointable for the duration of one task job.
 *
 * It is the one place in the logging stack where the file a process writes to may change
 * after boot. `Config` resolves `$scriptName` once, in its constructor, and derives
 * `$logFile` from it, and both are boot-only because the sinks open against them. That is
 * correct for a process whose identity is known at boot. A scan's parallel lane children
 * inherit `TASK_HANDLE` with the parent's environment, so their `Config` resolves
 * `<handle>.log` at boot. `TASK_ID` beside it carries the task's key.
 *
 * The task worker and `bin/run.php --run` are the exceptions, and they run the job. Each
 * learns its task only after boot: the worker drains many jobs on one long-lived process, and
 * the command line resolves a handle or a key to a task. Without a redirect their output
 * never reaches the task-named log: a completed 27 h scan left its task log holding only the
 * lane children's lines, spanning their lifetime rather than the scan's, while every line the
 * parent logged existed only in the worker's own log and `app.log`.
 *
 * The Logger holds this router in place of the per-script {@see FileLogSink}. The router
 * forwards to that boot-time sink normally, and to a per-job sink while a job is running. It
 * is a redirect rather than a second destination, for four reasons:
 *
 *  - the byte volume per line is unchanged, because a line filed under a task log reaches
 *    `app.log` only at warning and above, as {@see AppLogSink} says;
 *  - the task-named file cannot be opened twice in one process, which would double every
 *    line and race two handles through rotation;
 *  - `task-worker.log` keeps the worker's own lifecycle of spawn, job claim, hydration and
 *    chaining, rather than becoming the task log;
 *  - nothing is lost, because every line is in the task log or in `app.log`, the
 *    source-tagged aggregate.
 *
 * A worker drains jobs for hours, so a latched redirection would misfile every later job.
 * The redirection is handed out as a {@see ProcessLogScope} token, which is idempotent and
 * `finally`-safe, and guarded by a generation counter so a stale token cannot restore over a
 * later job's redirection. Nothing here is memoized, and {@see write()} reads the current
 * destination on every record.
 */
final class ProcessLogRouter implements LogSink
{
    /** The boot-time per-script sink, installed by {@see LoggerFactory::create()}. */
    private ?LogSink $baseSink = null;

    /** The per-job destination while a scope is open. */
    private ?FileLogSink $jobSink = null;

    /** Bumped on each redirection, so a stale scope token cannot close a later one. */
    private int $generation = 0;

    /** True when the boot-time file is a task's log, as for a scan's lane child. */
    private bool $baseIsTaskLog = false;

    /**
     * Installs the boot-time destination, which is the per-script log.
     * {@see LoggerFactory::create()} calls it once, before the Logger is handed out.
     */
    public function useBaseSink(LogSink $sink, bool $isTaskLog = false): void
    {
        $this->baseSink = $sink;
        $this->baseIsTaskLog = $isTaskLog;
    }

    /**
     * True while this process's lines go to a task's log, which {@see AppLogSink} reads to
     * keep them out of `app.log` below warning.
     */
    public function filesUnderTaskLog(): bool
    {
        return $this->jobSink !== null || $this->baseIsTaskLog;
    }

    /**
     * Forwards the record to whichever destination is current.
     *
     * It never throws, because the sinks downstream degrade in place. A router with no base
     * sink and no redirection drops the line, which is reachable only before
     * {@see useBaseSink()} has run.
     */
    public function write(LogRecord $record): void
    {
        $sink = $this->jobSink ?? $this->baseSink;
        $sink?->write($record);
    }

    /**
     * Sends this process's log lines to `$sink` until the returned scope is closed.
     *
     * An already-open redirection is replaced and its file handle closed, rather than
     * nested. A job boundary is the only caller, and two live redirections would mean a job
     * never closed its own. The generation bump makes the superseded token a no-op, so
     * closing it later cannot pull the current job's log out from under it.
     */
    public function redirectTo(FileLogSink $sink): ProcessLogScope
    {
        $this->jobSink?->close();

        $this->jobSink = $sink;
        $this->generation++;
        $generation = $this->generation;

        return new ProcessLogScope(function () use ($generation): void {
            $this->restore($generation);
        });
    }

    /**
     * Close whichever files this router holds open, the boot-time one and any redirection.
     *
     * It leaves both installed, because a sink reopens on the next write. See
     * {@see Logger::closeFileSinks()}, which is the only caller and says why one exists.
     */
    public function close(): void
    {
        $this->jobSink?->close();
        if ($this->baseSink instanceof FileLogSink) {
            $this->baseSink->close();
        }
    }

    /**
     * Restores the boot-time destination for the redirection of `$generation`, closing its
     * file handle. A stale generation is a no-op, as {@see redirectTo()} says.
     */
    private function restore(int $generation): void
    {
        if ($this->jobSink === null || $generation !== $this->generation) {
            return;
        }

        $this->jobSink->close();
        $this->jobSink = null;
    }
}
