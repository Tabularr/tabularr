<?php

declare(strict_types=1);

namespace App\Core\Files;

use App\Config\AppDataRoot;
use App\Core\Utils\Json;
use App\Core\Utils\ProcessUtils;

/**
 * The shares a process found silent, one small file per share, read by every process and thread.
 *
 * FrankenPHP runs each PHP thread with its own objects, so a mark {@see UnreachableRootGuard}
 * keeps in memory reaches one thread. Each thread then waited the patience once and kept a
 * child of its own on the share. Measured on Debian 13 on 2026-11-11: a second thread waited
 * 3 s on a share another thread had marked 81 s before, and two children watched it. A record
 * here carries the mark to every thread, the task workers and the background runner.
 *
 * A record names when the mark expires, the child that watches the share, when that child
 * started and the question it asks. Times are wall-clock seconds, because a record outlives the
 * process that wrote it. A record that cannot be read or written leaves each process with its
 * own marks.
 *
 * A record outlives its watch when the server restarts, and the watch's pid can go to another
 * process. The start tells them apart, so such a record is not watched and the next question
 * asks the share. Measured on Debian 13 on 2026-11-12: a record whose pid had gone to another
 * process held its answering share silent past the mark's 5 minutes.
 */
class SilentShares
{
    /** The folder under the data root's runtime directory that holds the records. */
    public const string DIRECTORY = AppDataRoot::SILENT_SHARES_FOLDER;

    /**
     * @param string $directory Where the records live, under the data root's runtime directory.
     * @param \Closure(): float|null $now The wall clock in seconds, `microtime(true)` when null.
     * @param \Closure(int): ?bool|null $alive Whether a pid is a live process, or null when the host cannot tell,
     *        {@see ProcessUtils::isAliveWithoutSpawning()} when null.
     * @param \Closure(int): ?string|null $startOf When a pid's process started, or null when the host cannot tell,
     *        {@see ProcessUtils::startMarkOf()} when null.
     */
    public function __construct(
        private readonly string    $directory,
        private readonly ?\Closure $now = null,
        private readonly ?\Closure $alive = null,
        private readonly ?\Closure $startOf = null,
    ) {}

    /**
     * The record of `$root`, or null when there is none: the seconds its mark has left, which
     * are 0 or less once it expired, the pid of its watch, 0 for none, when the watch started,
     * '' when unknown, and the watch's question.
     *
     * @return array{left: float, watch: int, started: string, question: array{0: string, 1: string, 2?: int}}|null
     */
    public function read(string $root): ?array
    {
        $handle = @fopen($this->pathOf($root), 'rb');
        if ($handle === false) {
            return null;
        }
        try {
            if (!@flock($handle, LOCK_SH)) {
                return null;
            }
            $record = Json::decodeStoredArrayOrEmpty((string) stream_get_contents($handle));
        } finally {
            @flock($handle, LOCK_UN);
            @fclose($handle);
        }

        return self::parsed($record, $root, $this->wallClock());
    }

    /**
     * Records `$root` as silent for `$seconds` more, watched by the child with pid `$watch`, 0
     * for none, which asks `$question`.
     *
     * @param array{0: string, 1: string, 2?: int} $question
     * @param string|null $started When the watch started, as a record read back says, or null
     *        to read it now from the running watch.
     */
    public function write(string $root, float $seconds, int $watch, array $question, ?string $started = null): void
    {
        $started ??= $watch > 0 ? ($this->startOf ?? ProcessUtils::startMarkOf(...))($watch) ?? '' : '';
        if (!is_dir($this->directory) && !@mkdir($this->directory, 0775, true) && !is_dir($this->directory)) {
            return;
        }
        $json = Json::encodeStored([
            'root' => $root,
            'until' => $this->wallClock() + $seconds,
            'watch' => max(0, $watch),
            'started' => $started,
            'question' => $question,
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($json === null) {
            return;
        }
        // 'c' opens without truncating, so a reader holding the shared lock never sees the
        // file emptied before this writer holds the exclusive one.
        $handle = @fopen($this->pathOf($root), 'cb');
        if ($handle === false) {
            return;
        }
        try {
            if (!@flock($handle, LOCK_EX)) {
                return;
            }
            @ftruncate($handle, 0);
            @fwrite($handle, $json);
            @fflush($handle);
        } finally {
            @flock($handle, LOCK_UN);
            @fclose($handle);
        }
    }

    /** Forgets the record of `$root`, because its share answered. */
    public function clear(string $root): void
    {
        $path = $this->pathOf($root);
        if (is_file($path)) {
            @unlink($path);
        }
    }

    /**
     * Every record, by root.
     *
     * @return array<string, array{left: float, watch: int, started: string, question: array{0: string, 1: string, 2?: int}}>
     */
    public function all(): array
    {
        $records = [];
        foreach (glob($this->directory . '/*.json') ?: [] as $file) {
            $record = Json::decodeStoredArrayOrEmpty((string) @file_get_contents($file));
            $root = is_string($record['root'] ?? null) ? $record['root'] : null;
            if ($root === null || $file !== $this->pathOf($root)) {
                continue;
            }
            $parsed = self::parsed($record, $root, $this->wallClock());
            if ($parsed !== null) {
                $records[$root] = $parsed;
            }
        }

        return $records;
    }

    /**
     * Whether the watch with pid `$pid`, which started at `$started`, still runs, or null when
     * this host cannot tell. A child that exited and waits to be reaped does not run, and nor
     * does a process that took the pid later. A record with no start, '', is trusted by its pid
     * only on a host that cannot read when a process started.
     */
    public function watching(int $pid, string $started = ''): ?bool
    {
        if ($pid < 1) {
            return false;
        }
        $alive = $this->alive !== null ? ($this->alive)($pid) : ProcessUtils::isAliveWithoutSpawning($pid);
        if ($alive !== true) {
            return $alive;
        }
        $startOf = $this->startOf ?? ProcessUtils::startMarkOf(...);
        if ($startOf((int) getmypid()) === null) {
            return true;
        }

        return $startOf($pid) === $started;
    }

    private function pathOf(string $root): string
    {
        return $this->directory . '/' . sha1($root) . '.json';
    }

    private function wallClock(): float
    {
        return $this->now !== null ? ($this->now)() : microtime(true);
    }

    /**
     * @param array<array-key, mixed> $record
     * @return array{left: float, watch: int, started: string, question: array{0: string, 1: string, 2?: int}}|null
     */
    private static function parsed(array $record, string $root, float $now): ?array
    {
        $until = $record['until'] ?? null;
        $watch = $record['watch'] ?? null;
        $question = $record['question'] ?? null;
        if (($record['root'] ?? null) !== $root || !(is_float($until) || is_int($until)) || !is_int($watch) || !is_array($question)) {
            return null;
        }
        $op = $question[0] ?? null;
        $path = $question[1] ?? null;
        $limit = $question[2] ?? null;
        if (!is_string($op) || !is_string($path)) {
            return null;
        }

        return [
            'left' => (float) $until - $now,
            'watch' => $watch,
            'started' => is_string($record['started'] ?? null) ? $record['started'] : '',
            'question' => is_int($limit) ? [$op, $path, $limit] : [$op, $path],
        ];
    }
}
