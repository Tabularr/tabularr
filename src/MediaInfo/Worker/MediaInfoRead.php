<?php

declare(strict_types=1);

namespace App\MediaInfo\Worker;

use App\Config\SettingsRegistry;
use App\Core\Logging\LogText;
use App\Core\Models\Result;
use App\Core\Platform\HostPlatform;
use App\Core\Process\AbandonedChildren;
use App\Core\Process\CommandLine;
use App\Core\Process\CommandRunner;
use App\Core\Process\ProcessReadBytes;
use App\Core\Process\ToolCrash;
use App\Core\Process\WindowsProcessTree;
use App\Core\Utils\ProcessUtils;
use App\MediaInfo\MediaInfoParseSpeed;

/**
 * One `mediainfo` process reading one file, started and supervised by {@see MediaInfoReadPool}.
 *
 * On Linux and macOS its output is a non-blocking pipe the pool waits on with
 * `stream_select()`. On Windows a `proc_open()` pipe cannot be made non-blocking, as
 * {@see \App\Core\Process\CommandRunner::runWithTimeout()} records, and a socket in its place
 * lost the output of about one read in four when four ran at once on 2026-11-17. There the
 * output goes to a file, read back once the process has ended.
 */
final class MediaInfoRead
{
    private string $output = '';

    private bool $outputEnded = false;

    private ?int $exitCode = null;

    private ?int $signal = null;

    private ?float $termSentAt = null;

    /** Whether {@see hasEnded()} saw the process end, after which it answers without asking again. */
    private bool $ended = false;

    /** @var resource|null The output file's own handle, which answers how large it is now. */
    private $outputFile = null;

    private float $measuredAt = 0.0;

    private float $lastAskedAt;

    /** The system's count of the bytes the process asked for, or null when nobody counts them. */
    private ?ProcessReadBytes $readBytes = null;

    private int $bytesAsked = 0;

    private float $bytesGrewAt;

    /**
     * @param array{mediaFileId: int, filePath: string, sourceSize: int, sourceMtime: int} $item
     * @param resource $process
     * @param resource|null $pipe The output pipe, or null when the output goes to `$outputPath`.
     */
    private function __construct(
        public readonly array $item,
        public readonly MediaInfoParseSpeed $parseSpeed,
        public readonly float $startedAt,
        public readonly int $pid,
        private $process,
        private $pipe,
        private readonly ?string $outputPath,
        private readonly bool $windows,
    ) {
        $this->lastAskedAt = $startedAt;
        $this->bytesGrewAt = $startedAt;
    }

    /**
     * Starts `$command` for `$item`. On Windows `$outputPath` names the file its output goes to,
     * and on Linux `$memoryLimit` is the address space it may take.
     *
     * @param array{mediaFileId: int, filePath: string, sourceSize: int, sourceMtime: int} $item
     * @return Result<self>
     */
    public static function start(
        array $item,
        CommandLine $command,
        MediaInfoParseSpeed $parseSpeed,
        HostPlatform $platform,
        ?string $outputPath,
        float $now,
        ?int $memoryLimit = null,
        bool $countsBytes = false,
    ): Result {
        $windows = $platform->isWindows();
        // The null device is the host's, so a test can run the Windows shape on Linux.
        $null = HostPlatform::current()->isWindows() ? 'NUL' : '/dev/null';
        $descriptors = [
            0 => ['file', $null, 'r'],
            1 => $windows && $outputPath !== null ? ['file', $outputPath, 'w'] : ['pipe', 'w'],
            2 => ['file', $null, 'w'],
        ];
        $argv = $command->spawnArgv($windows);
        // A child keeps every descriptor this process holds without close-on-exec, the logs
        // and the databases among them, unless the shell that execs it closes them first.
        $spawned = $windows ? $argv : ProcessUtils::mediaToolArgv($argv, $memoryLimit);

        error_clear_last();
        // The UTF-8 locale, because mediainfo under the POSIX locale reads nothing from a path
        // that holds a character outside ASCII. CommandRunner::inheritedEnvironment() says more.
        $process = @proc_open($spawned, $descriptors, $pipes, null, CommandRunner::inheritedEnvironment(), ['bypass_shell' => true]);
        if (!is_resource($process)) {
            if ($outputPath !== null && is_file($outputPath)) {
                @unlink($outputPath);
            }

            return Result::commandFailure(sprintf(
                'MediaInfo could not be started for %s: %s',
                LogText::path($item['filePath']),
                error_get_last()['message'] ?? 'proc_open() failed',
            ));
        }

        $pipe = $pipes[1] ?? null;
        if (is_resource($pipe)) {
            stream_set_blocking($pipe, false);
        }

        $read = new self(
            $item,
            $parseSpeed,
            $now,
            (int) proc_get_status($process)['pid'],
            $process,
            is_resource($pipe) ? $pipe : null,
            $windows ? $outputPath : null,
            $windows,
        );
        if ($countsBytes) {
            $read->readBytes = ProcessReadBytes::open($read->pid);
        }

        return Result::successWithObject($read);
    }

    /**
     * Asks the system how many bytes the process has asked for, when the read was started to
     * count them. The pool asks on each pass before {@see hasEnded()}, because on Linux the
     * count goes away with the process once that reaps it.
     */
    public function countBytes(float $now): void
    {
        $bytes = $this->readBytes?->bytes();
        if ($bytes !== null && $bytes > $this->bytesAsked) {
            $this->bytesAsked = $bytes;
            $this->bytesGrewAt = $now;
        }
    }

    /** The bytes the process had asked for when {@see countBytes()} last asked. */
    public function bytesAsked(): int
    {
        return $this->bytesAsked;
    }

    /**
     * Whether the read has asked for no byte for `$seconds`, or, where nobody counts its
     * bytes, has run for `$uncountedSeconds`. Either is a read that waits rather than reads.
     */
    public function waitsWithoutReading(float $now, float $seconds, float $uncountedSeconds): bool
    {
        return $this->readBytes === null
            ? $now - $this->startedAt >= $uncountedSeconds
            : $now - $this->bytesGrewAt >= $seconds;
    }

    /**
     * The pipe to wait on, or null once it has ended or when the output goes to a file.
     *
     * @return resource|null
     */
    public function pipe()
    {
        return $this->outputEnded || !is_resource($this->pipe) ? null : $this->pipe;
    }

    /** Reads what the pipe holds now, and notes its end. It never waits. */
    public function readAvailable(): void
    {
        $pipe = $this->pipe();
        if ($pipe === null) {
            return;
        }
        while (true) {
            $chunk = @fread($pipe, 65536);
            if ($chunk === false || ($chunk === '' && feof($pipe))) {
                $this->outputEnded = true;

                return;
            }
            if ($chunk === '') {
                return;
            }
            $this->output .= $chunk;
            if (strlen($this->output) > SettingsRegistry::MEDIAINFO_OUTPUT_MAX_BYTES) {
                return;
            }
        }
    }

    /**
     * Whether the process has written more than {@see SettingsRegistry::MEDIAINFO_OUTPUT_MAX_BYTES}.
     * A file's size is asked of a handle, because Windows updates the one its name answers only
     * when the writer closes it, and at most ten times a second.
     */
    public function wroteTooMuch(float $now): bool
    {
        if ($this->outputPath === null) {
            return strlen($this->output) > SettingsRegistry::MEDIAINFO_OUTPUT_MAX_BYTES;
        }
        if ($now - $this->measuredAt < 0.1) {
            return false;
        }
        $this->measuredAt = $now;
        $this->outputFile ??= @fopen($this->outputPath, 'rb') ?: null;
        $stat = $this->outputFile === null ? false : fstat($this->outputFile);

        return $stat !== false && $stat['size'] > SettingsRegistry::MEDIAINFO_OUTPUT_MAX_BYTES;
    }

    /**
     * Whether the process has ended, and if so its output is whole and its handles closed.
     * `proc_get_status()` gives the exit code once, so it is kept on the first answer, and a
     * later call answers true from what was kept, because a wait on the read's share can ask
     * before the pool does.
     */
    public function hasEnded(): bool
    {
        if ($this->ended) {
            return true;
        }
        $status = proc_get_status($this->process);
        if ($status['running']) {
            return false;
        }
        $this->exitCode = $status['exitcode'];
        $this->signal = $status['signaled'] ? $status['termsig'] : null;
        if (is_resource($this->pipe)) {
            // The process has exited, so its end of the pipe is closed and every byte it wrote
            // is buffered, and this read reaches the end without waiting.
            $this->output .= (string) stream_get_contents($this->pipe, SettingsRegistry::MEDIAINFO_OUTPUT_MAX_BYTES + 1);
            fclose($this->pipe);
        }
        $this->outputEnded = true;
        $this->ended = true;
        // Reaped before the file is read, because Windows closes the child's handle to it
        // only by then.
        proc_close($this->process);
        $this->collectOutputFile();
        // The Windows handle answers after the process ended, which gives its whole count.
        $this->countBytes($this->bytesGrewAt);
        $this->readBytes?->close();

        return true;
    }

    /**
     * Asks the process to end: TERM off Windows, so mediainfo can exit on its own within the
     * kill grace, and an end of its whole tree on Windows, which has no TERM.
     */
    public function terminate(float $now): void
    {
        $this->termSentAt = $now;
        if ($this->windows) {
            if (!WindowsProcessTree::terminate($this->pid)) {
                @proc_terminate($this->process);
            }

            return;
        }
        @proc_terminate($this->process, 15);
    }

    /** When TERM was sent, or null before {@see terminate()}. */
    public function termSentAt(): ?float
    {
        return $this->termSentAt;
    }

    /**
     * Kills the process and stops waiting for it. One that has not ended within
     * {@see AbandonedChildren}'s grace, such as a read waiting in the kernel on a share that
     * stopped answering, is reaped later. Returns whether it ended within the grace.
     */
    public function abandon(): bool
    {
        $this->readBytes?->close();
        $this->closeOutputFile();
        if ($this->windows) {
            WindowsProcessTree::terminate($this->pid);
        }
        $ended = AbandonedChildren::end($this->process, 9, is_resource($this->pipe) ? $this->pipe : null);
        if (is_resource($this->pipe)) {
            @fclose($this->pipe);
        }
        $this->outputEnded = true;
        if ($this->outputPath !== null && is_file($this->outputPath)) {
            // A Windows process ended inside an SMB call holds the file until the call
            // returns, so the delete can fail and the process temp directory keeps it.
            @unlink($this->outputPath);
        }

        return $ended;
    }

    /**
     * Whether `$patience` seconds have passed since the read started or since the last time
     * this answered true.
     */
    public function quietFor(float $now, float $patience): bool
    {
        if ($now - $this->lastAskedAt < $patience) {
            return false;
        }
        $this->lastAskedAt = $now;

        return true;
    }

    /** What mediainfo wrote to its output, trimmed. */
    public function output(): string
    {
        return trim($this->output);
    }

    /** The exit code once {@see hasEnded()} answered true. */
    public function exitCode(): ?int
    {
        return $this->exitCode;
    }

    /** The signal that ended the process, or null when it exited on its own. */
    public function signal(): ?int
    {
        return $this->signal;
    }

    private function collectOutputFile(): void
    {
        $this->closeOutputFile();
        if ($this->outputPath === null || !is_file($this->outputPath)) {
            return;
        }
        $this->output .= (string) @file_get_contents($this->outputPath, false, null, 0, SettingsRegistry::MEDIAINFO_OUTPUT_MAX_BYTES + 1);
        @unlink($this->outputPath);
    }

    /** Closed before the file is deleted, because on Windows a delete loses to an open handle. */
    private function closeOutputFile(): void
    {
        if ($this->outputFile !== null) {
            fclose($this->outputFile);
            $this->outputFile = null;
        }
    }

    /** Whether the output kept, once {@see hasEnded()} answered true, is past the limit. */
    public function isPastLimit(): bool
    {
        return strlen($this->output) > SettingsRegistry::MEDIAINFO_OUTPUT_MAX_BYTES;
    }

    /** Whether the process ended by a fault of its own, once {@see hasEnded()} answered true. */
    public function crashed(): bool
    {
        return ToolCrash::is($this->signal, $this->exitCode, $this->windows);
    }
}
