<?php

declare(strict_types=1);

namespace App\Web\Http;

use App\Core\Utils\ProcessUtils;

/**
 * A process that keeps a file PHP proved open for the web server, and ends on its own.
 *
 * On Linux the web server opens a handed-off file as `/proc/PID/fd/3` of this process, so it
 * opens the file PHP proved however its path changes. The holder is `sleep` under bash: it
 * inherits the handle as descriptor 3, closes every other descriptor it inherited, and exits
 * {@see KEEP_SECONDS} after the last hand-off it serves, 15 s at most, so the file closes then
 * whatever the PHP threads do next and its drive can unmount. bash prints the pid once the holder exists, and the holder is proved to
 * hold the same file before its name is used.
 *
 * A host without bash or without `/proc/self/fd` starts no holder, and PHP streams the file.
 * The loop that closes inherited descriptors walks `/proc/self/fd`, so without it a holder
 * would keep every file the process had open without close-on-exec, the app's logs and other
 * served files among them, for 15 s.
 *
 * A PHP thread cannot hold the file instead. The server opens it after PHP's response ends,
 * so the thread would have to keep the handle past the request and close it on a later one,
 * and a thread that serves nothing more keeps it until the server stops. Measured on Debian 13
 * on 2026-11-12: two films stayed open two minutes after their serves, and `umount` answered
 * that the target was busy. In classic mode the handle closed with the request, before the
 * server opened its number, and the server sent whatever the process had opened under that
 * number since: the app's log, a write probe and the database's write-ahead log.
 *
 * A holder the server opens after it ended has no descriptor 3 left, so the serve fails. Its
 * pid is not used again within seconds while Linux counts pids to 4,194,304.
 */
final class FileHolder
{
    /** How long a holder keeps the file after any hand-off it serves. The server opens it as PHP's response ends. */
    public const int KEEP_SECONDS = 10;

    /** How long after it starts a holder serves later hand-offs of the same file from its thread. */
    public const int SHARE_SECONDS = 5;

    /** The descriptor the file has in the holder. */
    public const int DESCRIPTOR = 3;

    /** How long PHP waits for bash to name the holder before it streams the file itself. */
    private const float START_SECONDS = 2.0;

    /**
     * The holders this thread started within {@see SHARE_SECONDS}, by their file's device and
     * inode: the pid, its start mark and when it started, in monotonic seconds.
     *
     * @var array<string, array{0: int, 1: string, 2: float}>
     */
    private static array $started = [];

    private function __construct() {}

    /**
     * A holder of the open file `$handle` that keeps it at least {@see KEEP_SECONDS} more, or
     * null when none could start: the one this thread started for the same file within
     * {@see SHARE_SECONDS}, or a new one, which lives for both together.
     *
     * Each holder costs a fork of the whole server. Measured on Debian 13 on 2026-11-12 with
     * 2,000 Range requests of one film, 64 at a time: a holder for each put the median first
     * byte at 270 ms and `/api/health` at 250 ms, against 15 ms and 3 ms without holders.
     * A player seeking through a film asks for the same file again and again. A holder is
     * shared only while its start mark and its descriptor 3 still name the file proved now,
     * so a pid taken by another process is not.
     *
     * @param resource $handle
     * @param float|null $now Monotonic seconds, `hrtime()` when null. A test passes its own.
     * @param string|null $bash As {@see hold()} takes it.
     */
    public static function holderOf(mixed $handle, ?float $now = null, ?string $bash = null): ?int
    {
        $now ??= hrtime(true) / 1e9;
        $opened = @fstat($handle);
        if (!is_array($opened)) {
            return null;
        }
        self::$started = array_filter(self::$started, static fn(array $holder): bool => $now - $holder[2] <= self::SHARE_SECONDS);
        $key = $opened['dev'] . ':' . $opened['ino'];
        $shared = self::$started[$key] ?? null;
        if ($shared !== null && ProcessUtils::startMarkOf($shared[0]) === $shared[1] && self::holds($shared[0], $opened)) {
            return $shared[0];
        }
        unset(self::$started[$key]);
        $pid = self::hold($handle, self::KEEP_SECONDS + self::SHARE_SECONDS, $bash);
        $mark = $pid === null ? null : ProcessUtils::startMarkOf($pid);
        if ($pid !== null && $mark !== null) {
            self::$started[$key] = [$pid, $mark, $now];
        }

        return $pid;
    }

    /**
     * The bash script that starts the holder. The loop closes every inherited descriptor past
     * 3, as {@see \App\Core\Utils\ProcessUtils::shellWithFdCleanup()} does past 2, because a
     * file inherited here, a log or another served file, would stay open while the holder runs.
     */
    public static function script(int $seconds = self::KEEP_SECONDS): string
    {
        return 'for f in /proc/self/fd/[0-9]*; do [ -e "$f" ] || continue; n=${f##*/}; '
            . '[ "$n" -le ' . self::DESCRIPTOR . ' ] || eval "exec $n>&-" 2>/dev/null; done; '
            . 'sleep ' . max(1, $seconds) . ' </dev/null >/dev/null 2>&1 & echo $!';
    }

    /**
     * Starts a holder of the open file `$handle`, and returns its pid, or null when none could
     * start or it does not hold that file.
     *
     * @param resource $handle
     * @param int $seconds How long the holder keeps the file. A test passes less.
     * @param string|null $bash Where bash is, `''` for none, {@see ProcessUtils::bashPath()} when null.
     */
    public static function hold(mixed $handle, int $seconds = self::KEEP_SECONDS, ?string $bash = null): ?int
    {
        $bash ??= ProcessUtils::bashPath();
        $opened = @fstat($handle);
        if ($bash === '' || !is_array($opened) || !is_dir('/proc/self/fd')) {
            return null;
        }
        $pipes = [];
        $process = @proc_open(
            [$bash, '-c', self::script($seconds)],
            [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w'], self::DESCRIPTOR => $handle],
            $pipes,
        );
        if (!is_resource($process)) {
            return null;
        }
        $line = isset($pipes[1]) && is_resource($pipes[1]) ? self::readLine($pipes[1]) : '';
        if (isset($pipes[1]) && is_resource($pipes[1])) {
            fclose($pipes[1]);
        }
        proc_close($process);
        $pid = ctype_digit($line) ? (int) $line : 0;

        return $pid > 1 && self::holds($pid, $opened) ? $pid : null;
    }

    /**
     * Whether descriptor 3 of process `$pid` is the file `$opened` describes.
     *
     * A thread-safe PHP resolves every path through its realpath cache, which keeps
     * `/proc/PID/fd/3` as the file's own path for 2 minutes. Measured on Debian 13 on
     * 2026-11-12: a holder 2 s gone still read as holding its file. The entry is cleared first.
     *
     * @param array<array-key, mixed> $opened An `fstat()` answer.
     */
    private static function holds(int $pid, array $opened): bool
    {
        $descriptor = '/proc/' . $pid . '/fd/' . self::DESCRIPTOR;
        clearstatcache(true, $descriptor);
        $held = @stat($descriptor);

        return is_array($held) && $held['dev'] === ($opened['dev'] ?? null) && $held['ino'] === ($opened['ino'] ?? null);
    }

    /** @param resource $output */
    private static function readLine(mixed $output): string
    {
        stream_set_blocking($output, false);
        $deadline = hrtime(true) + (int) (self::START_SECONDS * 1e9);
        $line = '';
        while (!str_contains($line, "\n") && !feof($output) && hrtime(true) < $deadline) {
            $read = [$output];
            $none = null;
            if (@stream_select($read, $none, $none, 0, 50_000) === 1) {
                $line .= (string) fread($output, 64);
            }
        }

        return trim($line);
    }
}
