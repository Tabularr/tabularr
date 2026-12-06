<?php

declare(strict_types=1);

namespace App\Core\Logging;

use App\Core\Models\LogLevel;
use App\Core\Models\Result;

/**
 * Read access to {@see BootError}'s last-resort log, which is the one log file the viewer
 * cannot list.
 *
 * {@see BootError} writes to three places. `app.log` and the per-process log both live in
 * the configured log directory, so Settings, Logs lists them. The third is
 * `runtime/boot-error.log`, used when config.json or the log directory could not be
 * resolved, which is the situation where the operator most needs to read something.
 * {@see \App\Core\Logging\LogDirectoryLister} enumerates the configured directory, so that
 * file does not appear in the viewer.
 *
 * This class answers whether a boot error exists and what it says, for the health check and
 * the Status page, and clears the file once an operator has read it. Everything is read-only
 * apart from {@see clear()}, and nothing throws, because a boot log that cannot be read must
 * not become a second failure on top of the one it records.
 */
final class BootErrorLog
{
    /** How many trailing lines {@see tail()} returns, which is enough for a stack trace. */
    private const int TAIL_LINES = 40;

    /** The last-resort log's path, whether or not anything has been written to it. */
    public function path(): string
    {
        return BootError::fallbackLogPath();
    }

    /**
     * Whether a boot failure was recorded that never reached the normal logs.
     *
     * It tests size rather than existence, because {@see clear()} leaves an empty file
     * behind and reporting that as a fault would make the warning impossible to acknowledge.
     */
    public function hasEntries(): bool
    {
        $path = $this->path();

        return is_file($path) && (int) @filesize($path) > 0;
    }

    /** When the last boot error was written, or null when there is none. */
    public function lastWrittenAt(): ?int
    {
        if (!$this->hasEntries()) {
            return null;
        }

        $mtime = @filemtime($this->path());

        return $mtime === false ? null : $mtime;
    }

    /**
     * The trailing {@see TAIL_LINES} lines, oldest first.
     *
     * It reads the whole file rather than seeking backwards from the end. The file is
     * written only when boot failed, so it is a handful of kilobytes at worst, and a
     * seek-based reader would be more code than the thing it optimizes.
     *
     * @return list<string>
     */
    public function tail(): array
    {
        if (!$this->hasEntries()) {
            return [];
        }

        $contents = @file_get_contents($this->path());
        if (!is_string($contents) || $contents === '') {
            return [];
        }

        $lines = preg_split('/\R/', rtrim($contents, "\r\n"));
        if ($lines === false) {
            return [];
        }

        return array_values(array_slice($lines, -self::TAIL_LINES));
    }

    /**
     * Discards the recorded boot errors, once an operator has read them.
     *
     * It truncates rather than unlinks. {@see BootError} appends with `LOCK_EX` and never
     * creates a directory, so leaving the empty file in place keeps the target it expects
     * and does not race a concurrent panic write that would recreate the file and leave a
     * half-cleared log.
     *
     * @return Result<null>
     */
    public function clear(): Result
    {
        $path = $this->path();
        if (!is_file($path)) {
            return Result::success('No boot errors to clear.', LogLevel::Debug);
        }

        if (@file_put_contents($path, '', LOCK_EX) === false) {
            return Result::fileSystemFailure('Could not clear the boot error log at ' . LogText::path($path) . '.');
        }

        return Result::success('Boot error log cleared.', LogLevel::Info);
    }
}
