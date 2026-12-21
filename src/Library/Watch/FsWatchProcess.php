<?php

declare(strict_types=1);

namespace App\Library\Watch;

use App\Config\SettingsRegistry;
use App\Core\Files\TempDirectoryNames;
use App\Core\Files\TrashDirectoryNames;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LogChannel;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Platform\HostPlatform;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\PathNormalizer;

/**
 * The macOS {@see WatchBackend}, a long-running `fswatch` child reading FSEvents, whose lines
 * are turned into the `<events>|<path>` vocabulary {@see WatchDuty} reads.
 *
 * FSEvents coalesces, so one line carries every flag a path collected within the latency, and
 * it reports both ends of a rename with the one flag `Renamed`. The translation follows the
 * lines measured on macOS 27 on 2026-11-10, on APFS, case-sensitive APFS and exFAT:
 *
 * | fswatch flag | Token |
 * |---|---|
 * | `Created` | `CREATE` |
 * | `Updated` | `CLOSE_WRITE` |
 * | `Removed` | `DELETE` |
 * | `Renamed` | `MOVED_TO` when the path exists, else `MOVED_FROM` |
 * | `IsDir` | `ISDIR` |
 * | `Overflow`, or `PlatformSpecific` with no item flag, FSEvents' must-scan and dropped signal | `OVERFLOW` on a watched root, else `CREATE,ISDIR` on the folder |
 *
 * A line with none of these, such as a chmod, is dropped, as inotifywait never reports one.
 * `PlatformSpecific` beside `IsFile` or `IsDir` is a clone on that item, which `cp -c` and a
 * Finder copy on APFS raise on the copy and its source, so the rest of its line is read as usual.
 *
 * FSEvents names a path as the disk stores it, with a link resolved and the stored case and
 * Unicode form, however the root was given. {@see onConfiguredRoot()} puts the root back in
 * the spelling the duty matches. FSEvents follows folders created later, so the duty needs no
 * periodic restart, and it has no per-user watch limit.
 */
final class FsWatchProcess implements WatchBackend
{
    /** The line format, `<flags>|<path>`, with the flags joined by commas. */
    private const string FORMAT = '%f|%p';

    /** @var resource|null */
    private $process = null;

    /** @var resource|null */
    private $stdout = null;

    /** @var resource|null */
    private $stderr = null;

    private string $stdoutBuffer = '';
    private string $stderrBuffer = '';

    /** @var list<array{string, list<string>}> */
    private readonly array $rootSpellings;

    /** @param list<string> $paths Absolute library paths to watch recursively. */
    public function __construct(
        private readonly array $paths,
        private readonly string $binary = 'fswatch',
    ) {
        $this->rootSpellings = self::rootSpellings($paths);
    }

    /**
     * Each watched root with the spellings FSEvents may report it by: as configured, and its
     * real path when a link leads to it. Read once, because the duty passes roots that exist.
     *
     * @param list<string> $roots
     * @return list<array{string, list<string>}>
     */
    public static function rootSpellings(array $roots): array
    {
        $spellings = [];
        foreach ($roots as $root) {
            $real = @realpath($root);
            $spellings[] = [$root, is_string($real) && $real !== $root ? [$root, $real] : [$root]];
        }

        return $spellings;
    }

    public function name(): string
    {
        return LogChannel::FSWATCH;
    }

    public function watchesNewDirectories(): bool
    {
        return true;
    }

    public function hasWatchLimit(): bool
    {
        return false;
    }

    /** @return Result<null> */
    public function start(): Result
    {
        if ($this->paths === []) {
            return Result::invalidArgumentFailure('No paths to watch.', LogLevel::Warning)->withCategory(LogCategory::forClass(self::class));
        }

        $descriptors = [
            0 => ['file', '/dev/null', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];
        $pipes = [];
        $process = @proc_open($this->command(), $descriptors, $pipes);
        if (!is_resource($process)) {
            return Result::commandFailure('Failed to start fswatch.')->withCategory(LogCategory::forClass(self::class));
        }

        $this->process = $process;
        $this->stdout = $pipes[1];
        $this->stderr = $pipes[2];
        stream_set_blocking($this->stdout, false);
        stream_set_blocking($this->stderr, false);

        return Result::success('Filesystem monitoring started for ' . CountFormatter::withNoun(count($this->paths), 'folder', 'folders') . '.')->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The argv `fswatch` is spawned with.
     *
     * `-E -e` drops the task output folders, the trash and the write probe before they cross
     * the pipe, with the pattern {@see InotifyWaitProcess} uses, which is also a POSIX
     * extended regex matched against the whole path. A latency of one second is fswatch's
     * default, named so the coalescing window is visible here.
     *
     * @return list<string>
     */
    public function command(): array
    {
        $special = '.\\[](){}*+?|^$';
        $outputTemp = addcslashes(TempDirectoryNames::OUTPUT, $special);
        $trash = addcslashes(TrashDirectoryNames::DIRECTORY, $special);
        $writeProbe = addcslashes(TempDirectoryNames::WRITE_PROBE_PREFIX, $special);

        return [
            $this->binary,
            '-r',
            '-E',
            '-e',
            '(^|/)((' . $outputTemp . '|' . $trash . ')(/|$)|' . $writeProbe . '[^/]*$)',
            '--event-flag-separator=,',
            '--format=' . self::FORMAT,
            '--latency=1',
            ...$this->paths,
        ];
    }

    /**
     * @return array{events: list<string>, errors: list<string>}
     */
    public function readLines(float $timeoutSeconds): array
    {
        $empty = ['events' => [], 'errors' => []];
        if (!is_resource($this->stdout) || !is_resource($this->stderr)) {
            return $empty;
        }

        $read = [$this->stdout, $this->stderr];
        $write = null;
        $except = null;
        $seconds = (int) floor($timeoutSeconds);
        $microseconds = (int) (($timeoutSeconds - $seconds) * 1_000_000);
        $ready = @stream_select($read, $write, $except, $seconds, $microseconds);
        if ($ready === false || $ready === 0) {
            return $empty;
        }

        foreach ($read as $stream) {
            $chunk = fread($stream, 65536);
            if ($chunk === false || $chunk === '') {
                continue;
            }
            if ($stream === $this->stdout) {
                $this->stdoutBuffer .= $chunk;
            } else {
                $this->stderrBuffer .= $chunk;
            }
        }

        $events = [];
        foreach (self::extractLines($this->stdoutBuffer) as $line) {
            $translated = self::translate($line, $this->rootSpellings, static fn(string $path): bool => @file_exists($path));
            if ($translated !== null) {
                $events[] = $translated;
            }
        }

        return ['events' => $events, 'errors' => self::extractLines($this->stderrBuffer)];
    }

    /**
     * One fswatch line in the duty's vocabulary, or null when nothing in it calls for a scan.
     *
     * @param list<array{string, list<string>}> $roots The watched roots, as {@see rootSpellings()} gives them.
     * @param \Closure(string): bool $exists Whether a path exists now, which decides a rename's end.
     */
    public static function translate(string $line, array $roots, \Closure $exists): ?string
    {
        $pipePos = strpos($line, '|');
        if ($pipePos === false) {
            return null;
        }
        $flags = explode(',', substr($line, 0, $pipePos));
        $path = self::onConfiguredRoot(substr($line, $pipePos + 1), $roots);
        $isItem = array_intersect($flags, ['IsFile', 'IsDir', 'IsSymLink', 'Link']) !== [];

        if (in_array('Overflow', $flags, true) || (!$isItem && in_array('PlatformSpecific', $flags, true))) {
            $normalized = PathNormalizer::normalize($path);
            foreach ($roots as [$root]) {
                if ($path === '' || PathNormalizer::normalize($root) === $normalized) {
                    return 'OVERFLOW|' . $path;
                }
            }

            return 'CREATE,ISDIR|' . $path;
        }

        $tokens = [];
        foreach ($flags as $flag) {
            $token = match ($flag) {
                'Created' => 'CREATE',
                'Updated' => 'CLOSE_WRITE',
                'Removed' => 'DELETE',
                'Renamed' => $exists($path) ? 'MOVED_TO' : 'MOVED_FROM',
                default => null,
            };
            if ($token !== null && !in_array($token, $tokens, true)) {
                $tokens[] = $token;
            }
        }
        if ($tokens === [] || $path === '') {
            return null;
        }
        if (in_array('IsDir', $flags, true)) {
            $tokens[] = 'ISDIR';
        }

        return implode(',', $tokens) . '|' . $path;
    }

    /**
     * The path with its watched root in the root's configured spelling, or the path as given
     * when no root holds it.
     *
     * FSEvents reports the real path as the disk stores it, measured on macOS 27 with
     * fswatch 1.22: a root watched through a link, as `real/MOVIES`, or composed while Finder
     * stored it decomposed came back in the resolved, stored spelling. The duty matches roots
     * byte for byte, so every event under such a root would be dropped. A root is compared by
     * its macOS on-disk key, which folds case and composes to NFC as APFS does, and the
     * deepest root that matches wins. The components below it keep the disk's bytes, which
     * the scan's walk reads too.
     *
     * @param list<array{string, list<string>}> $roots The watched roots, as {@see rootSpellings()} gives them.
     */
    public static function onConfiguredRoot(string $path, array $roots): string
    {
        $components = explode('/', PathNormalizer::normalize($path));
        $best = null;
        $bestDepth = 0;
        foreach ($roots as [$root, $spellings]) {
            foreach ($spellings as $spelling) {
                $normalized = PathNormalizer::normalize($spelling);
                $depth = count(explode('/', $normalized));
                if ($normalized === '' || $depth <= $bestDepth || $depth > count($components)) {
                    continue;
                }
                $head = implode('/', array_slice($components, 0, $depth));
                if (PathNormalizer::onDiskKey($head, HostPlatform::MacOs) === PathNormalizer::onDiskKey($normalized, HostPlatform::MacOs)) {
                    $best = $root;
                    $bestDepth = $depth;
                }
            }
        }
        if ($best === null) {
            return $path;
        }

        return implode('/', [PathNormalizer::normalize($best), ...array_slice($components, $bestDepth)]);
    }

    public function isRunning(): bool
    {
        if (!is_resource($this->process)) {
            return false;
        }

        return proc_get_status($this->process)['running'] === true;
    }

    /** Terminates the child and closes every handle, SIGKILL following a SIGTERM it outlives. */
    public function stop(): void
    {
        foreach ([$this->stdout, $this->stderr] as $pipe) {
            if (is_resource($pipe)) {
                fclose($pipe);
            }
        }
        $this->stdout = null;
        $this->stderr = null;

        if (is_resource($this->process)) {
            proc_terminate($this->process);
            if (!$this->exitsWithin($this->process, SettingsRegistry::WATCHER_STOP_GRACE_SECONDS)) {
                proc_terminate($this->process, 9);
                $this->exitsWithin($this->process, SettingsRegistry::WATCHER_STOP_GRACE_SECONDS);
            }
        }
        $this->process = null;
    }

    /** @param resource $process */
    private function exitsWithin($process, float $seconds): bool
    {
        $deadline = hrtime(true) + (int) ($seconds * 1e9);
        while (true) {
            if (proc_get_status($process)['running'] === false) {
                proc_close($process);

                return true;
            }
            if (hrtime(true) >= $deadline) {
                return false;
            }
            usleep(10_000);
        }
    }

    /**
     * Every newline-terminated line in the buffer, leaving a partial trailing line behind.
     *
     * @return list<string>
     */
    private static function extractLines(string &$buffer): array
    {
        $lines = [];
        while (($newlinePos = strpos($buffer, "\n")) !== false) {
            $line = rtrim(substr($buffer, 0, $newlinePos), "\r");
            $buffer = substr($buffer, $newlinePos + 1);
            if ($line !== '') {
                $lines[] = $line;
            }
        }

        return $lines;
    }
}
