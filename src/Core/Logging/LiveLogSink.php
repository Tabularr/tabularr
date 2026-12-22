<?php

declare(strict_types=1);

namespace App\Core\Logging;

use App\Config\AppDataRoot;
use App\Config\SettingsRegistry;
use App\Core\Utils\DbClock;
use App\Core\Utils\DisplayUtils;
use App\Core\Utils\MonotonicClock;

/**
 * The live channel's file: `<runtime dir>/live/job-<id>.log`, which the task log viewer
 * follows while the job runs.
 *
 * Every process of a job appends to it, the worker and the lane children that inherit
 * `TASK_JOB_ID`. It holds the records the saved log will hold, at `task_log_level`, and the
 * debug records a viewer asks for. A viewer asks by touching `job-<id>.watch`, and a
 * process writes debug while that file is under
 * {@see SettingsRegistry::LIVE_LOG_WATCH_SECONDS} old. The file is
 * removed when the run ends, and nothing durable reads it.
 *
 * Beside it, `job-<id>.active` is touched whenever a process of the job logs a line, at any
 * level and whether or not any channel writes the line, at most every
 * {@see SettingsRegistry::RUN_WORKER_ACTIVITY_MARK_SECONDS}. Its time is when the run last
 * did something, which the background runner reads to tell the Task Dashboard a working
 * run from a stuck one.
 *
 * Invariant: the job's own records only. A record outside a job, or of a job this process
 * has ended, is dropped, so a finished job's file is never recreated by a closing line.
 */
final class LiveLogSink implements LogSink
{
    private ?string $directory;
    /** @var resource|null */
    private $handle = null;
    private int $handleJobId = 0;
    private int $endedJobId = 0;
    private bool $detail = false;
    private float $detailCheckedAt = 0.0;
    private int $detailJobId = 0;
    private ?float $activeMarkedAt = null;
    private int $activeMarkJobId = 0;

    /**
     * @param string|null $directory The live directory, or null for `<runtime dir>/live`.
     * @param int $maxBytes The rotation size, which a test lowers.
     * @param (\Closure(): int)|null $currentJobId This process's job, or null for `TASK_JOB_ID`.
     */
    public function __construct(
        private readonly MonotonicClock $monotonicClock,
        ?string $directory = null,
        private readonly int $maxBytes = SettingsRegistry::LIVE_LOG_MAX_BYTES,
        private readonly ?\Closure $currentJobId = null,
    ) {
        $this->directory = $directory;
    }

    public function directory(): string
    {
        return $this->directory ??= AppDataRoot::runtimeDir() . '/' . AppDataRoot::LIVE_LOGS_FOLDER;
    }

    public function logFile(int $jobId): string
    {
        return $this->directory() . '/job-' . $jobId . '.log';
    }

    public function watchFile(int $jobId): string
    {
        return $this->directory() . '/job-' . $jobId . '.watch';
    }

    /** The file whose time says when a process of the job last logged a line. */
    public function activeFile(int $jobId): string
    {
        return $this->directory() . '/job-' . $jobId . '.active';
    }

    /**
     * When the run last showed it was working, as a Unix time: the latest of its row's last write
     * `$rowWrittenAt`, naive UTC, which every change to its card's line makes, the mark every line
     * it logs leaves, debug lines included, and its live file's last write. It is 0 when none of
     * them can be read. A run that writes only debug lines, which no file holds, reads as working
     * by its mark.
     */
    public function lastActiveAt(int $jobId, string $rowWrittenAt): int
    {
        $times = [$rowWrittenAt !== '' ? (DbClock::parse($rowWrittenAt) ?? 0) : 0];
        foreach ([$this->activeFile($jobId), $this->logFile($jobId)] as $file) {
            clearstatcache(true, $file);
            $times[] = (int) @filemtime($file);
        }

        return max($times);
    }

    /**
     * Marks that this process's job is working, because it is about to log a line. It reads
     * the job and the clock on every call and touches the file once for each job and then at
     * most every {@see SettingsRegistry::RUN_WORKER_ACTIVITY_MARK_SECONDS}, because the logger
     * calls it for every line, debug lines included, before it decides whether any channel
     * writes it.
     */
    public function markActive(): void
    {
        $now = $this->monotonicClock->now();
        $jobId = $this->currentJobId !== null ? ($this->currentJobId)() : max(0, (int) getenv('TASK_JOB_ID'));
        // A worker logs before it takes a run, so a new job is marked at once.
        if ($jobId === $this->activeMarkJobId && $this->activeMarkedAt !== null && $now - $this->activeMarkedAt < SettingsRegistry::RUN_WORKER_ACTIVITY_MARK_SECONDS) {
            return;
        }
        $this->activeMarkedAt = $now;
        $this->activeMarkJobId = $jobId;
        if ($jobId <= 0 || $jobId === $this->endedJobId) {
            return;
        }
        $directory = $this->directory();
        if (!is_dir($directory)) {
            @mkdir($directory, 0755, true);
        }
        @touch($this->activeFile($jobId));
    }

    /** Asks the job's processes for debug records for the next few seconds. */
    public function watch(int $jobId): void
    {
        if ($jobId <= 0) {
            return;
        }
        $directory = $this->directory();
        if (!is_dir($directory)) {
            @mkdir($directory, 0755, true);
        }
        @touch($this->watchFile($jobId));
    }

    /**
     * Whether a viewer is asking this process's job for debug records.
     *
     * The answer is kept for {@see SettingsRegistry::LIVE_LOG_WATCH_RECHECK_SECONDS}, because
     * the logger asks before every record and a stat per debug line would cost more than the
     * line. It is kept for one job only. A process logs before it creates or takes its job,
     * and an answer from then would keep a short run's debug lines from a viewer who asked.
     */
    public function detailActive(): bool
    {
        $jobId = $this->currentJobId !== null ? ($this->currentJobId)() : max(0, (int) getenv('TASK_JOB_ID'));
        $now = $this->monotonicClock->now();
        if ($jobId === $this->detailJobId && $now - $this->detailCheckedAt < SettingsRegistry::LIVE_LOG_WATCH_RECHECK_SECONDS) {
            return $this->detail;
        }
        $this->detailCheckedAt = $now;
        $this->detailJobId = $jobId;

        if ($jobId <= 0 || $jobId === $this->endedJobId) {
            return $this->detail = false;
        }
        $path = $this->watchFile($jobId);
        clearstatcache(true, $path);
        $touched = @filemtime($path);

        return $this->detail = $touched !== false && time() - $touched < SettingsRegistry::LIVE_LOG_WATCH_SECONDS;
    }

    public function write(LogRecord $record): void
    {
        if ($record->jobId <= 0 || $record->jobId === $this->endedJobId) {
            return;
        }

        $line = DisplayUtils::stripColor($record->toLine());
        if (mb_strlen($line) > SettingsRegistry::LIVE_LOG_MAX_LINE_CHARACTERS) {
            $line = mb_substr($line, 0, SettingsRegistry::LIVE_LOG_MAX_LINE_CHARACTERS) . '…';
        }
        $this->append($record->jobId, $line . PHP_EOL);
    }

    /**
     * Ends the job's live file: this process stops writing it, and the file, its watch
     * marker and the file its children keep for the saved log are removed, along with any
     * left from a crash.
     */
    public function end(int $jobId): void
    {
        if ($jobId <= 0) {
            return;
        }
        $this->endedJobId = $jobId;
        $this->detail = false;
        $this->close();
        foreach ([$this->logFile($jobId), $this->logFile($jobId) . '.1', $this->watchFile($jobId), $this->activeFile($jobId), $this->directory() . '/' . JobChildLog::fileName($jobId)] as $path) {
            if (is_file($path)) {
                @unlink($path);
            }
        }
        $this->removeStale();
    }

    private function append(int $jobId, string $line): void
    {
        if ($this->handleJobId !== $jobId) {
            $this->close();
        }
        if (!is_resource($this->handle) && !$this->open($jobId)) {
            return;
        }
        $handle = $this->handle;
        // The calls under the lock raise no diagnostic, so a full disk loses the line rather
        // than ending the run through the CLI error handler. FileLogSink says why it matters.
        if (!is_resource($handle) || !@flock($handle, LOCK_EX)) {
            return;
        }
        // The size is read under the lock, because every process of the job appends here.
        $size = fstat($handle)['size'] ?? 0;
        if ($size + strlen($line) > $this->maxBytes) {
            @flock($handle, LOCK_UN);
            if (!$this->rotate($jobId, strlen($line))) {
                return;
            }
            $handle = $this->handle;
            if (!is_resource($handle) || !@flock($handle, LOCK_EX)) {
                return;
            }
        }
        $written = @fwrite($handle, $line);
        if ($written !== false && $written < strlen($line)) {
            LogFileAppend::cutShortWrite($handle, $written);
        }
        @flock($handle, LOCK_UN);
    }

    private function open(int $jobId): bool
    {
        $directory = $this->directory();
        if (!is_dir($directory)) {
            @mkdir($directory, 0755, true);
        }
        $handle = @fopen($this->logFile($jobId), LogPaths::APPEND_MODE);
        if ($handle === false) {
            return false;
        }
        $this->handle = $handle;
        $this->handleJobId = $jobId;

        return true;
    }

    /**
     * Moves the full file to `.1`, replacing the one before, and opens a new one.
     *
     * Another process of the job may have moved it already, because a rename succeeds while
     * other handles are open on Linux and on Windows alike, and those handles go on writing
     * into `.1`. A file at the path with room for the line is that process's new one, so this
     * opens it rather than moving it aside. A rename that fails leaves the file full, and the
     * line is dropped.
     */
    private function rotate(int $jobId, int $lineBytes): bool
    {
        $this->close();
        $path = $this->logFile($jobId);
        if ($this->full($path, $lineBytes) && !@rename($path, $path . '.1') && $this->full($path, $lineBytes)) {
            return false;
        }

        return $this->open($jobId);
    }

    /**
     * Whether the file at the path has no room for the line. It reads the disk, which
     * another process changes, so two calls can answer differently.
     *
     * @phpstan-impure
     */
    private function full(string $path, int $lineBytes): bool
    {
        clearstatcache(true, $path);
        $size = @filesize($path);

        return $size !== false && $size + $lineBytes > $this->maxBytes;
    }

    private function close(): void
    {
        if (is_resource($this->handle)) {
            @fclose($this->handle);
        }
        $this->handle = null;
        $this->handleJobId = 0;
    }

    private function removeStale(): void
    {
        $paths = glob($this->directory() . '/job-*');
        $cutoff = time() - SettingsRegistry::LIVE_LOG_STALE_SECONDS;
        foreach ($paths === false ? [] : $paths as $path) {
            $modified = @filemtime($path);
            if ($modified !== false && $modified < $cutoff) {
                @unlink($path);
            }
        }
    }
}
