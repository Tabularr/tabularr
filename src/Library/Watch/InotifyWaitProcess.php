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
use App\Core\Utils\CountFormatter;

/**
 * The Linux {@see WatchBackend}, an adapter around a long-running `inotifywait -m` subprocess,
 * and the single place that touches `proc_open`, its pipes and the process lifecycle. Raw
 * process I/O is confined here, so the {@see WatchDuty} loop works in parsed event and error
 * lines rather than file handles.
 *
 * It is stateful per spawn and holds a plain path list, so {@see WatchBackendFactory} creates
 * one per watch generation and the duty discards it on restart.
 */
final class InotifyWaitProcess implements WatchBackend
{
    /** The event line format, `<events>|<full path>`, one per line. */
    private const string FORMAT = '%e|%w%f';

    /** Filesystem events that warrant a title scan or recovery from lost events. */
    private const array EVENTS = ['create', 'close_write', 'moved_to', 'moved_from', 'delete', 'q_overflow'];

    /** @var resource|null */
    private $process = null;

    /** @var resource|null */
    private $stdout = null;

    /** @var resource|null */
    private $stderr = null;

    private string $stdoutBuffer = '';
    private string $stderrBuffer = '';

    /** @param list<string> $paths Absolute library paths to watch recursively. */
    public function __construct(
        private readonly array $paths,
    ) {}

    public function name(): string
    {
        return LogChannel::INOTIFYWAIT;
    }

    /**
     * `inotifywait -m -r` adds a watch for each folder created or moved in under a watched one.
     * Measured on Debian 13 on 2026-11-26, a file written into a new season folder and one
     * inside a show folder moved in from outside were both reported. A restart instead watches
     * nothing for as long as its watches take to set up, 5.7 s for 12,000 folders read cold.
     */
    public function watchesNewDirectories(): bool
    {
        return true;
    }

    public function hasWatchLimit(): bool
    {
        return true;
    }

    /**
     * Spawns `inotifywait` watching every configured path recursively. The command is an
     * array, so a path with spaces needs no shell escaping.
     *
     * @return Result<null>
     */
    public function start(): Result
    {
        if ($this->paths === []) {
            return Result::invalidArgumentFailure('No paths to watch.', LogLevel::Warning)->withCategory(LogCategory::forClass(self::class));
        }

        $command = $this->command();

        $descriptors = [
            0 => ['file', '/dev/null', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];
        $pipes = [];
        $process = @proc_open($command, $descriptors, $pipes);
        if (!is_resource($process)) {
            return Result::commandFailure('Failed to start inotifywait.')->withCategory(LogCategory::forClass(self::class));
        }

        $this->process = $process;
        $this->stdout = $pipes[1];
        $this->stderr = $pipes[2];
        stream_set_blocking($this->stdout, false);
        stream_set_blocking($this->stderr, false);

        return Result::success('Filesystem monitoring started for ' . CountFormatter::withNoun(count($this->paths), 'folder', 'folders') . '.')->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The argv `inotifywait` is spawned with.
     *
     * There is no `-q`, because inotifywait prints "Setting up watches.", "Watches
     * established." and the upper-limit failure to stderr, and the runner classifies those
     * into a positive confirmation and an actionable watch-limit error.
     *
     * `--exclude` keeps events from being generated. A task writes its output into a `.tmp/`
     * directory beside the source file, at {@see TempDirectoryNames::OUTPUT} and inside the
     * tree this watches, so a 40 GB remux generates thousands of `close_write` and `create`
     * events for a file no scan will look at. Dropping them in PHP works, and
     * {@see \App\Library\Exclusions\ScanExclusionPolicy} does, at the cost of
     * inotifywait formatting every one of those events, sending it across a pipe and having it
     * parsed before it is thrown away. The policy check stays as the guarantee and this is the
     * optimization.
     *
     * A library's trash, at {@see TrashDirectoryNames::DIRECTORY}, is excluded the same way.
     * Every move to trash and every retention pass changes it, and nothing in it is ever a
     * change to the library.
     *
     * The same pattern drops the file a write probe creates in a library root, named by
     * {@see TempDirectoryNames::WRITE_PROBE_PREFIX}, which exists for a few milliseconds and
     * is never a change to the library.
     *
     * The pattern is a POSIX extended regex, inotifywait's rather than PCRE's, which is why
     * the escaping is spelled out rather than left to `preg_quote()`. inotifywait keeps only
     * one `--exclude`, so every name shares one alternation. It is matched against the whole
     * path and anchored on segment boundaries, so a title folder called `.tmpfoo` or
     * `.trashcan` keeps its events.
     *
     * @return list<string>
     */
    private function command(): array
    {
        $special = '.\\[](){}*+?|^$';
        $outputTemp = addcslashes(TempDirectoryNames::OUTPUT, $special);
        $trash = addcslashes(TrashDirectoryNames::DIRECTORY, $special);
        $writeProbe = addcslashes(TempDirectoryNames::WRITE_PROBE_PREFIX, $special);

        $command = [
            'inotifywait',
            '-m',
            '-r',
            '--exclude',
            '(^|/)((' . $outputTemp . '|' . $trash . ')(/|$)|' . $writeProbe . '[^/]*$)',
            '--format',
            self::FORMAT,
        ];
        foreach (self::EVENTS as $event) {
            $command[] = '-e';
            $command[] = $event;
        }
        foreach ($this->paths as $path) {
            $command[] = $path;
        }

        return $command;
    }

    /**
     * Blocks up to $timeoutSeconds for output, returning the complete lines read since the
     * last call. A partial trailing line stays buffered for the next call.
     *
     * @return array{events: list<string>, errors: list<string>}
     * @phpstan-impure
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

        return [
            'events' => array_map(self::translateOverflow(...), $this->extractLines($this->stdoutBuffer)),
            'errors' => $this->extractLines($this->stderrBuffer),
        ];
    }

    /**
     * The line with inotify's `Q_OVERFLOW` token renamed to `OVERFLOW`, the token every
     * backend writes, and its path left as printed. An overflow's path is empty.
     */
    private static function translateOverflow(string $line): string
    {
        $pipePos = strpos($line, '|');
        if ($pipePos === false) {
            return $line;
        }
        $tokens = array_map(
            static fn(string $event): string => $event === 'Q_OVERFLOW' ? 'OVERFLOW' : $event,
            explode(',', substr($line, 0, $pipePos)),
        );

        return implode(',', $tokens) . substr($line, $pipePos);
    }

    /** Whether the inotifywait child is still alive. */
    public function isRunning(): bool
    {
        if (!is_resource($this->process)) {
            return false;
        }
        $status = proc_get_status($this->process);
        return $status['running'] === true;
    }

    /**
     * Terminates the child and closes every handle. It is idempotent.
     *
     * The child is reaped only once it has exited, and SIGKILL follows a SIGTERM it outlives.
     * A child setting up watches on a share that does not answer waits in the kernel, and a
     * blocking reap would hold the background runner there with it.
     */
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

    /**
     * Whether the child exits within `$seconds`, reaping it when it does.
     *
     * @param resource $process
     */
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
     * Splits every newline-terminated line out of $buffer, leaving a partial trailing line
     * behind for the next read.
     *
     * @return list<string>
     */
    private function extractLines(string &$buffer): array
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
