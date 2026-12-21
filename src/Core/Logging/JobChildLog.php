<?php

declare(strict_types=1);

namespace App\Core\Logging;

use App\Config\AppDataRoot;
use App\Config\SettingsRegistry;
use App\Core\Utils\Json;
use App\Core\Utils\NameMark;

/**
 * The lines a job's child processes keep for its saved log:
 * `<runtime dir>/live/job-<id>.children.log`.
 *
 * A child of a job, such as a scan lane or Read Missing MediaInfo's child, inherits `TASK_JOB_ID` and writes its records to the job's live log, but only the process
 * that runs the job writes the saved log, from its own memory. So each child appends here
 * the records its capture gate admits, and the job's own process merges them in by time
 * when it saves the log. Each entry is one JSON line holding the time it was written and
 * the log line, so a line that holds a line break stays one entry.
 *
 * Invariant: the file holds at most {@see SettingsRegistry::JOB_CHILD_LOG_MAX_BYTES} and
 * one closing entry that says the rest was left out.
 */
final class JobChildLog
{
    private ?string $directory;
    /** @var resource|null */
    private $handle = null;
    private int $handleJobId = 0;

    /**
     * @param string|null $directory The live directory, or null for `<runtime dir>/live`.
     * @param int $maxBytes The size past which entries are left out, which a test lowers.
     */
    public function __construct(?string $directory = null, private readonly int $maxBytes = SettingsRegistry::JOB_CHILD_LOG_MAX_BYTES)
    {
        $this->directory = $directory;
    }

    public function path(int $jobId): string
    {
        return ($this->directory ??= AppDataRoot::runtimeDir() . '/' . AppDataRoot::LIVE_LOGS_FOLDER) . '/' . self::fileName($jobId);
    }

    /** The file's name in the live directory, which {@see LiveLogSink::end()} removes with the rest. */
    public static function fileName(int $jobId): string
    {
        return 'job-' . $jobId . '.children.log';
    }

    /** Adds a line written at `$at`, in seconds since the epoch, to the job's file. */
    public function append(int $jobId, float $at, string $line): void
    {
        if ($jobId <= 0 || $line === '') {
            return;
        }
        $entry = Json::encodeDisplayValue([$at, $line]);
        if ($entry === null) {
            return;
        }
        $handle = $this->open($jobId);
        // The calls under the lock raise no diagnostic, so a full disk loses the line rather
        // than ending the child through the CLI error handler.
        if ($handle === null || !@flock($handle, LOCK_EX)) {
            return;
        }
        // The size is read under the lock, because every child of the job appends here.
        $size = fstat($handle)['size'] ?? 0;
        $text = null;
        if ($size + strlen($entry) + 1 <= $this->maxBytes) {
            $text = $entry . "\n";
        } elseif (!$this->endsWithTheCutLine($handle, $size)) {
            $text = $this->cutEntry($at) . "\n";
        }
        if ($text !== null) {
            // A write that filled the disk keeps part of the entry, which the next entry would
            // join and make unreadable too, so the part is cut off again.
            $written = @fwrite($handle, $text);
            if ($written !== false && $written < strlen($text)) {
                LogFileAppend::cutShortWrite($handle, $written);
            }
        }
        @flock($handle, LOCK_UN);
    }

    /**
     * The job's entries in time order, as time and line, and the file emptied, so the next
     * save starts from the lines written after this one.
     *
     * The file is emptied under the lock rather than removed, because a child may hold it
     * open, and Windows refuses to remove a file another process has open.
     *
     * @return list<array{0: float, 1: string}>
     */
    public function take(int $jobId): array
    {
        $this->close();
        $path = $this->path($jobId);
        if (!is_file($path)) {
            return [];
        }
        $handle = @fopen($path, 'r+b');
        if ($handle === false) {
            return [];
        }
        if (!@flock($handle, LOCK_EX)) {
            fclose($handle);
            return [];
        }
        $raw = @stream_get_contents($handle);
        @ftruncate($handle, 0);
        @flock($handle, LOCK_UN);
        fclose($handle);
        if ($raw === false) {
            return [];
        }

        $entries = [];
        foreach (explode("\n", $raw) as $text) {
            if (trim($text) === '') {
                continue;
            }
            // A line that does not decode was cut short by a crash, and only it is lost.
            $entry = Json::decodeValue($text, $error);
            if (is_array($entry) && is_numeric($entry[0] ?? null) && is_string($entry[1] ?? null)) {
                $entries[] = [(float) $entry[0], $entry[1]];
            }
        }
        // The file is in the order the children took the lock, and a child takes its time
        // before the lock, so 64 children on 4 cores strayed up to 32 ms from time order. Each
        // child's own times only rise, so a stable sort keeps every child's order.
        usort($entries, static fn(array $a, array $b): int => $a[0] <=> $b[0]);

        return $entries;
    }

    /** Removes the job's file, for a run whose saved log comes from elsewhere. */
    public function discard(int $jobId): void
    {
        $this->close();
        $path = $this->path($jobId);
        if (is_file($path)) {
            @unlink($path);
        }
    }

    /** @return resource|null */
    private function open(int $jobId)
    {
        if ($this->handleJobId === $jobId && is_resource($this->handle)) {
            return $this->handle;
        }
        $this->close();
        $path = $this->path($jobId);
        $directory = dirname($path);
        if (!is_dir($directory)) {
            @mkdir($directory, 0755, true);
        }
        // Read as well as append, because a full file is read for its closing entry, and
        // close-on-exec, so a process this child starts never holds the file open.
        $handle = @fopen($path, 'a+be');
        if ($handle === false) {
            return null;
        }
        $this->handle = $handle;
        $this->handleJobId = $jobId;

        return $handle;
    }

    private function close(): void
    {
        if (is_resource($this->handle)) {
            @fclose($this->handle);
        }
        $this->handle = null;
        $this->handleJobId = 0;
    }

    /** @param resource $handle */
    private function endsWithTheCutLine($handle, int $size): bool
    {
        $tail = $this->cutText() . "\"]\n";
        if ($size < strlen($tail)) {
            return false;
        }
        @fseek($handle, $size - strlen($tail));
        $read = @fread($handle, strlen($tail));
        @fseek($handle, 0, SEEK_END);

        return $read === $tail;
    }

    private function cutEntry(float $at): string
    {
        return (string) Json::encodeDisplayValue([$at, $this->cutText()]);
    }

    private function cutText(): string
    {
        return NameMark::fromStars('[TaskLogCapture] Later lines from the child processes are left out of this log, because they passed its size limit. The task\'s log file keeps them, unless *Write to Log File* was off for the run.');
    }
}
