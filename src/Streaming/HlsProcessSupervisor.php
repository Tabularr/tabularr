<?php

declare(strict_types=1);

namespace App\Streaming;

use App\Core\Logging\LogCategory;
use App\Core\Models\Result;
use App\Core\Platform\HostPlatform;
use App\Core\Process\CommandLine;
use App\Core\Process\CommandRedactor;
use App\Core\Process\DetachedProcess;
use App\Core\Process\PosixStop;
use App\Core\Process\ProcessIdentity;
use App\Core\Process\ProcessPresence;
use App\Core\Process\WindowsProcessTree;
use App\Core\Utils\ProcessUtils;
use App\Core\Utils\ResultHandler;

/**
 * Owns the lifecycle of the detached ffmpeg process behind an HLS session: launching
 * it, recording its PID in the session's lock file, and stopping it.
 *
 * The platform fork is deliberate. Windows and POSIX spawn, track and kill background
 * processes by different mechanisms. See ProcessUtils::shellWithFdCleanup() for the
 * POSIX descriptor handling.
 */
class HlsProcessSupervisor
{
    public const string CANCELLATION_FILE = '.hls.canceled';

    /** What a lock starts with once its ffmpeg was stopped. */
    private const string STOPPED = 'stopped:';

    public function __construct(
        private readonly ResultHandler $resultHandler,
    ) {}

    /**
     * Launches a command in the background, fully detached from this PHP process and
     * with inherited fds closed. The session lock serializes launch with cancellation.
     *
     * This cannot go through CommandRunner, which runs a command to completion and
     * hands back its output. The process launched here outlives the request.
     */
    public function launchDetached(CommandLine $cmd, string $lockPath, mixed $sessionLock = null): void
    {
        $lockHandle = $sessionLock ?? $this->acquireSessionLock($lockPath);
        if (!is_resource($lockHandle)) {
            return;
        }
        $ownsLock = $sessionLock === null;

        $cancellationPath = dirname($lockPath) . DIRECTORY_SEPARATOR . self::CANCELLATION_FILE;
        if (is_file($cancellationPath)) {
            if ($ownsLock) {
                $this->releaseSessionLock($lockHandle);
            }
            return;
        }

        $spawn = $this->spawnDetached($cmd);
        $pid = 0;
        if ($spawn->isFailure()) {
            $this->resultHandler->log($spawn, __METHOD__);
        } else {
            $pid = (int) $spawn->getValue();
        }

        if ($pid > 0 && is_file($cancellationPath)) {
            $this->stopPid($pid);
            $pid = 0;
        }

        // The start mark goes beside the pid, so a lock that outlives a restart never names
        // the program that has the pid since.
        @ftruncate($lockHandle, 0);
        @rewind($lockHandle);
        @fwrite($lockHandle, $pid > 0 ? self::lockText($this->identityOf($pid)) : 'ts:' . time());
        @fflush($lockHandle);
        if ($ownsLock) {
            $this->releaseSessionLock($lockHandle);
        }
    }

    /**
     * Starts the command detached and returns the PID of the process that runs it.
     *
     * The only seam on this class. The operating system refusing a process is the one
     * outcome a test cannot hold still, and production never overrides it.
     *
     * @return Result<int>
     */
    protected function spawnDetached(CommandLine $cmd): Result
    {
        // Rendered, not argv, because both branches below need a command line. Windows
        // hands it to CreateProcess under bypass_shell, where CommandLine's Windows
        // quoting is the matching parser. POSIX embeds it in a shell script, where its
        // escapeshellarg() quoting is correct. CommandLine's docblock says why the two
        // renderings are not interchangeable.
        if (HostPlatform::current()->isWindows()) {
            // Spawned through DetachedProcess, which uses proc_open with bypass_shell,
            // rather than `start /B cmd /C`. That indirection reports cmd.exe's pid, and
            // cmd.exe exits at once, so the lock would hold no addressable process and
            // every later liveness check and stop would be a no-op while the transcode
            // ran on.
            return DetachedProcess::spawnWindowsReturningPid(CommandLine::fromPrefix($cmd->spawnArgv(true))->render(), 'NUL');
        }

        // stdout reports the background process PID to this request. Writing the lock
        // from the shell creates a gap where cancellation can delete it before the PID
        // is known, leaving a running process with no addressable lock.
        $spawnCommand = ProcessUtils::detachedShellCommand(CommandLine::fromPrefix($cmd->spawnArgv(false))->render(), '/dev/null', true);
        $pidText = trim((string) @shell_exec($spawnCommand));
        if (!ctype_digit($pidText) || (int) $pidText <= 0) {
            return Result::commandFailure('The detached shell reported no pid for: ' . CommandRedactor::redact($cmd->render()))
                ->withCategory(LogCategory::forClass(self::class));
        }

        return Result::successWithInt((int) $pidText);
    }

    /** Marks a session as canceled and stops a process that already has a PID. */
    public function cancelSession(string $sessionDir): bool
    {
        if (!is_dir($sessionDir) && !@mkdir($sessionDir, 0775, true) && !is_dir($sessionDir)) {
            return false;
        }

        @file_put_contents(
            $sessionDir . DIRECTORY_SEPARATOR . self::CANCELLATION_FILE,
            'canceled:' . time(),
        );

        return $this->stopProcessFromLock($sessionDir . DIRECTORY_SEPARATOR . '.hls.lock');
    }

    /**
     * Says whether a session was canceled before or during process launch.
     * @phpstan-impure
     */
    public function isSessionCanceled(string $sessionDir): bool
    {
        return is_file($sessionDir . DIRECTORY_SEPARATOR . self::CANCELLATION_FILE);
    }

    /** Stops the process named by a lock while serializing against a concurrent launch. */
    public function stopProcessFromLock(string $lockPath, mixed $sessionLock = null): bool
    {
        $lockHandle = $sessionLock ?? $this->acquireSessionLock($lockPath);
        if (!is_resource($lockHandle)) {
            return false;
        }
        $ownsLock = $sessionLock === null;

        @rewind($lockHandle);
        $process = self::parseProcess((string) stream_get_contents($lockHandle));
        // Only the recorded ffmpeg is signaled. A pid another program has since, or one whose
        // start cannot be confirmed, is left alone.
        $stopped = $process !== null && $this->presenceOf($process, true) === ProcessPresence::Running;

        // The stop is written down before the signal. ffmpeg closes its list of segments as it
        // ends, so a request that read the lock in between would take it for one that had read its
        // file to the end.
        @ftruncate($lockHandle, 0);
        @rewind($lockHandle);
        @fwrite($lockHandle, self::STOPPED . time());
        @fflush($lockHandle);
        if ($process !== null && $stopped) {
            $this->stopPid($process->pid);
        }
        if ($ownsLock) {
            $this->releaseSessionLock($lockHandle);
        }

        return $stopped;
    }

    /**
     * Reads the background ffmpeg PID from a session's lock file.
     *
     * Returns null when the lock holds only the 'ts:' placeholder written before the PID
     * is known, and when the pid now belongs to a process that started at another time than
     * the recorded ffmpeg, because that ffmpeg ended. The caller treats "no PID yet" as
     * distinct from "not running".
     */
    public function readPidFromLock(string $lockPath): ?int
    {
        $process = self::parseProcess((string) @file_get_contents($lockPath));
        if ($process === null || ($process->startMark !== '' && $this->presenceOf($process, false) === ProcessPresence::Gone)) {
            return null;
        }

        return $process->pid;
    }

    /**
     * Whether the ffmpeg of the session has ended, by itself or by a stop. False for the
     * placeholder written before a launch, because that ffmpeg has yet to start.
     */
    public function hasEnded(string $lockPath): bool
    {
        $text = (string) @file_get_contents($lockPath);
        $process = self::parseProcess($text);

        return $process === null
            ? str_starts_with($text, self::STOPPED)
            : $this->presenceOf($process, false) === ProcessPresence::Gone;
    }

    /**
     * Whether the ffmpeg of the session ended and nobody here stopped it, which is how one ends
     * that has read its whole file. One that failed, or that another program ended, ends this way
     * too.
     */
    public function endedByItself(string $lockPath): bool
    {
        $process = self::parseProcess((string) @file_get_contents($lockPath));

        return $process !== null && $this->presenceOf($process, false) === ProcessPresence::Gone;
    }

    /** The process that has `$pid` now, with its start mark. A seam, as {@see spawnDetached()} is. */
    protected function identityOf(int $pid): ProcessIdentity
    {
        return ProcessIdentity::of($pid);
    }

    /**
     * What the process table says about a process a lock names, read by starting a program
     * where the mark needs one when `$bySpawning`, which a stop asks for. A seam for a test.
     */
    protected function presenceOf(ProcessIdentity $process, bool $bySpawning): ProcessPresence
    {
        return $bySpawning ? $process->presenceBySpawning() : $process->presence();
    }

    /** The lock text that names a running ffmpeg: its pid, and its start mark on a line of its own. */
    public static function lockText(ProcessIdentity $process): string
    {
        return 'pid:' . $process->pid . ($process->startMark !== '' ? "\nstart:" . $process->startMark : '');
    }

    /** The process a lock names, or null for a placeholder, a stop, or anything else. */
    private static function parseProcess(string $raw): ?ProcessIdentity
    {
        $lines = preg_split('/\R/', trim($raw)) ?: [];
        if (preg_match('/^pid:(\d+)$/', $lines[0] ?? '', $matches) !== 1 || (int) $matches[1] <= 0) {
            return null;
        }
        $start = $lines[1] ?? '';

        return new ProcessIdentity((int) $matches[1], str_starts_with($start, 'start:') ? substr($start, 6) : '');
    }

    /** Checks whether a PID is currently alive. */
    public function isPidRunning(int $pid): bool
    {
        return ProcessUtils::isAlive($pid);
    }

    /**
     * Stops a running PID using best-effort platform commands, and waits until it has ended, at most
     * twice {@see \App\Config\SettingsRegistry::PROCESS_END_GRACE_SECONDS}.
     *
     * FFmpeg itself is killed at once. Asked to end, it first writes out the segment it is in, which
     * took it 90 to 580 ms on a Debian 13 guest, and nobody wants that segment: a closed player's
     * segments are deleted, and so is the one a seek cuts off. A program that stands in FFmpeg's
     * place, such as a script that runs FFmpeg in a container, is asked first, because it cannot
     * pass SIGKILL on.
     */
    public function stopPid(int $pid): void
    {
        if ($pid <= 0) {
            return;
        }
        if (HostPlatform::current()->isWindows()) {
            WindowsProcessTree::terminate($pid);
            return;
        }
        if (function_exists('posix_kill')) {
            $signal = static fn(int $number): bool => @posix_kill($pid, $number);
            $isRunning = static fn(): bool => ProcessUtils::isAliveWithoutSpawning($pid) === true;
            self::isFfmpegItself($pid) ? PosixStop::kill($signal, $isRunning) : PosixStop::end($signal, $isRunning);
            return;
        }
        @exec('kill ' . (int) $pid . ' >/dev/null 2>&1');
    }

    /**
     * Whether the program the process runs is FFmpeg rather than a script or a loader in its place.
     * Only Linux tells it without starting a program, so every other host answers false.
     */
    private static function isFfmpegItself(int $pid): bool
    {
        $program = HostPlatform::current() === HostPlatform::Linux ? @readlink('/proc/' . $pid . '/exe') : false;

        return is_string($program) && str_starts_with(basename($program), 'ffmpeg');
    }

    /** Opens and locks the stable session file until the caller releases it. */
    public function acquireSessionLock(string $lockPath): mixed
    {
        $lockHandle = @fopen($lockPath, 'c+');
        if (!is_resource($lockHandle)) {
            return false;
        }
        if (!@flock($lockHandle, LOCK_EX)) {
            @fclose($lockHandle);
            return false;
        }

        return $lockHandle;
    }

    /** Releases and closes a session lock handle. */
    public function releaseSessionLock(mixed $lockHandle): void
    {
        if (!is_resource($lockHandle)) {
            return;
        }
        @flock($lockHandle, LOCK_UN);
        @fclose($lockHandle);
    }
}
