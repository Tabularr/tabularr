<?php

declare(strict_types=1);

namespace App\Core\Process;

use App\Config\AppDataRoot;
use App\Config\SettingsRegistry;
use App\Core\Logging\ConsoleOutput;
use App\Core\Platform\HostPlatform;
use Closure;

/**
 * How a process on Windows is asked to stop, which Windows does with a console's Ctrl+C and
 * Ctrl+Break where Linux and macOS send a signal.
 *
 * A task worker runs in a hidden console of its own, which the `cmd.exe` that
 * {@see NonInheritingSpawn} starts it through opens, and a run on the command line runs in the
 * console of the person who started it. {@see onStop()} sets the handler that PHP runs for a
 * Ctrl+C or a Ctrl+Break of that console, through `sapi_windows_set_ctrl_handler()`, so the
 * process writes the results it holds before it ends, as the handler of SIGINT, SIGTERM, and
 * SIGUSR1 does on Linux. PHP runs the handler on its own thread between two steps of the script,
 * so a worker that waits on a tool takes it once the wait returns, which a tool that writes its
 * progress does at least once a second.
 *
 * {@see ask()} sends the Ctrl+Break, which only a process attached to the console can do, so it
 * starts `bin/windows/console-stop.php`, which leaves the console it was given, attaches to the
 * worker's, and sends it there. The Ctrl+Break reaches every process of that console, the worker's
 * tools and its `cmd.exe` among them, as a Ctrl+C in a terminal on Linux reaches every process of
 * the terminal's foreground group. A tool ends on it and `cmd.exe` goes on to copy the worker's
 * output to its log, measured on Windows 10 and 11 on 2026-12-22.
 */
final class WindowsConsoleStop
{
    /**
     * The exit code of a process a Ctrl+C or a Ctrl+Break ended, `STATUS_CONTROL_C_EXIT`, which a
     * worker that stopped on one ends with too.
     */
    public const int STOPPED_EXIT_CODE = 0xC000013A;

    /** `CTRL_BREAK_EVENT`, which, unlike Ctrl+C, a process started in a group of its own also receives. */
    public const int CTRL_BREAK_EVENT = 1;

    /** The helper's path under the program folder. */
    public const string HELPER = 'bin/windows/console-stop.php';

    /** The handler {@see onStop()} set, or null while this process takes no stop. */
    private static ?Closure $handler = null;

    /** How many {@see quietly()} calls run now, one inside another. */
    private static int $quiet = 0;

    /** The stop that came while {@see quietly()} ran, as whether it was a Ctrl+C, or null. */
    private static ?bool $waiting = null;

    private function __construct() {}

    /**
     * Whether this process takes a Ctrl+C or a Ctrl+Break through a handler of its own, which
     * only PHP's command-line program on Windows can.
     */
    public static function takesStops(): bool
    {
        return HostPlatform::current()->isWindows()
            && PHP_SAPI === 'cli'
            && function_exists('sapi_windows_set_ctrl_handler');
    }

    /**
     * Sets `$handler` to run on a Ctrl+C or a Ctrl+Break of this process's console, in place of
     * Windows' own handling, which ends the process at once. The handler gets whether the event
     * was a Ctrl+C, which a person presses, or a Ctrl+Break, which {@see ask()} sends.
     *
     * @param Closure(bool): void $handler
     */
    public static function onStop(Closure $handler): bool
    {
        if (!self::takesStops()) {
            return false;
        }
        self::$handler = $handler;
        try {
            return sapi_windows_set_ctrl_handler(static function (int $event): void {
                self::take($event !== self::CTRL_BREAK_EVENT);
            });
            // @phpstan-ignore catch.swallowedException
        } catch (\Throwable) {
            // PHP refuses a handler outside its main thread, so the process keeps Windows' own handling.
            return false;
        }
    }

    /**
     * Runs `$work` with a stop waiting until the work is done, as `RunStopWrites::quietly()` keeps
     * the stop signals waiting on Linux, so the handler never runs in the middle of a write it
     * would otherwise lose. A stop that came meanwhile runs the handler once the outermost call ends.
     *
     * @template T
     * @param Closure(): T $work
     * @return T
     */
    public static function quietly(Closure $work): mixed
    {
        self::$quiet++;
        try {
            return $work();
        } finally {
            self::$quiet--;
            if (self::$quiet === 0 && self::$waiting !== null) {
                $ctrlC = self::$waiting;
                self::$waiting = null;
                self::take($ctrlC);
            }
        }
    }

    /** Whether a stop came while {@see quietly()} runs and waits for its work to end. */
    public static function isWaiting(): bool
    {
        return self::$waiting !== null;
    }

    /** Runs the handler for a stop, or keeps the stop for later while {@see quietly()} runs. */
    private static function take(bool $ctrlC): void
    {
        if (self::$quiet > 0) {
            self::$waiting ??= $ctrlC;

            return;
        }
        $handler = self::$handler;
        if ($handler !== null) {
            $handler($ctrlC);
        }
    }

    /**
     * Gives a Ctrl+C or a Ctrl+Break back to Windows' own handling, which ends the process. PHP
     * takes its handler away only when it is given a callable with `false`, because with null it
     * keeps its handler and leaves it without a callable, so every later Ctrl+C would be ignored.
     */
    public static function stopTaking(): void
    {
        self::$handler = null;
        self::$waiting = null;
        if (!self::takesStops()) {
            return;
        }
        try {
            sapi_windows_set_ctrl_handler(static function (int $event): void {}, false);
            // @phpstan-ignore catch.swallowedException
        } catch (\Throwable) {
            // A process that set no handler has nothing to give back.
        }
    }

    /**
     * Ends this process at once with {@see STOPPED_EXIT_CODE}, as Windows does on a Ctrl+C, so no
     * shutdown function runs, as none runs in a process a signal ended on Linux, and none can say
     * the run failed after its handler said why it stopped.
     */
    public static function endThisProcess(): never
    {
        try {
            $kernel32 = \FFI::cdef('void *GetCurrentProcess(void); int TerminateProcess(void *hProcess, unsigned int uExitCode);', 'kernel32.dll');
            // @phpstan-ignore method.notFound, method.notFound (bound dynamically by the cdef above)
            $kernel32->TerminateProcess($kernel32->GetCurrentProcess(), self::STOPPED_EXIT_CODE);
            // @phpstan-ignore catch.swallowedException
        } catch (\Throwable) {
            // Without FFI the process ends through PHP, which runs its shutdown functions.
        }
        exit(1);
    }

    /**
     * Sends a Ctrl+Break to the console of the process `$pid`, and says whether it was sent. It
     * waits for the helper that sends it, which takes about a tenth of a second, and not for the
     * process to end.
     */
    public static function ask(int $pid): bool
    {
        if ($pid < 1 || !HostPlatform::current()->isWindows()) {
            return false;
        }
        $helper = AppDataRoot::programRoot() . '/' . self::HELPER;
        if (!is_file($helper)) {
            return false;
        }
        // Nothing reads the helper's console, so its log lines stay off it.
        $environment = ProcessEnvironment::forChild([ConsoleOutput::ENV_VAR => '1']);
        if ($environment->isFailure()) {
            return false;
        }
        $pipes = [];
        $process = @proc_open(
            [...PhpCliCommand::prefix(), $helper, (string) $pid],
            [0 => ['file', 'NUL', 'r'], 1 => ['file', 'NUL', 'w'], 2 => ['file', 'NUL', 'w']],
            $pipes,
            null,
            $environment->getValue(),
            ['bypass_shell' => true],
        );
        if (!is_resource($process)) {
            return false;
        }
        $waited = 0;
        $status = proc_get_status($process);
        while ($status['running'] && $waited < SettingsRegistry::TASK_TERMINATE_CONSOLE_STOP_TIMEOUT_MICROS) {
            usleep(SettingsRegistry::TASK_TERMINATE_STOP_WRITE_POLL_MICROS);
            $waited += SettingsRegistry::TASK_TERMINATE_STOP_WRITE_POLL_MICROS;
            $status = proc_get_status($process);
        }
        if ($status['running']) {
            proc_terminate($process);
            proc_close($process);

            return false;
        }
        proc_close($process);

        // The helper is on the worker's console when it sends, so the Ctrl+Break may end it too.
        return in_array($status['exitcode'] & 0xFFFFFFFF, [0, self::STOPPED_EXIT_CODE], true);
    }
}
