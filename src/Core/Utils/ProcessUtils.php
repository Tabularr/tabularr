<?php

declare(strict_types=1);

namespace App\Core\Utils;

use App\Config\SettingsRegistry;
use App\Core\Diagnostics\CommandOutputReader;
use App\Core\Platform\HostPlatform;
use App\Core\Process\CommandLine;
use App\Core\Process\CommandRunner;
use App\Core\Process\DetachedProcess;
use App\Core\Process\ExecCommandExecutor;
use App\Core\Process\WindowsProcessTree;

/**
 * Stateless helpers for spawning and inspecting OS processes.
 *
 * The PID-liveness check lives here in one EPERM-aware form. Under FrankenPHP the
 * web-server user and the CLI task-worker user can differ, so a process this one cannot
 * signal is reported as alive rather than reaped as dead. On Windows it asks kernel32
 * through FFI before it falls back to `tasklist`, which costs about 700 ms a call.
 *
 * shellWithFdCleanup() is here because nothing about closing inherited file descriptors is
 * specific to one caller: every long-running child spawned from the web process needs it.
 * detachedShellCommand() carries the spawn shape all three POSIX launchers used to build
 * by hand. One loop, and one decision about which shell can run it.
 */
final class ProcessUtils
{
    /** `PROCESS_QUERY_LIMITED_INFORMATION`, the least access `GetExitCodeProcess` accepts. */
    private const int PROCESS_QUERY_LIMITED_INFORMATION = 0x1000;

    /** The exit code `GetExitCodeProcess` reports for a process that has not exited. */
    private const int STILL_ACTIVE = 259;

    /** The error `OpenProcess` sets when no process has the pid. Access denied is 5. */
    private const int ERROR_INVALID_PARAMETER = 87;

    /**
     * The macOS command that prints a process's start, in UTC and the C locale, so every
     * process that reads the same pid prints the same text.
     */
    private const string MACOS_START_COMMAND = 'LC_ALL=C TZ=UTC0 /bin/ps -o lstart= -p ';

    /** The kernel32 binding for {@see isAliveWithoutSpawning()}, false when FFI cannot load it. */
    private static \FFI|false|null $kernel32 = null;

    /**
     * This process's pid and its start mark from {@see startMarkBySpawning()}, read once.
     *
     * @var array{int, string}|null
     */
    private static ?array $ownStartMark = null;

    /**
     * Whether a process with the given PID is currently alive.
     *
     * It answers through {@see isAliveWithoutSpawning()} when that can, and otherwise asks
     * {@see isAliveByListing()}, which starts `tasklist` on Windows and `ps -p` elsewhere.
     */
    public static function isAlive(int $pid): bool
    {
        return self::isAliveWithoutSpawning($pid) ?? self::isAliveByListing($pid);
    }

    /**
     * Whether a process with the given PID is alive, as `tasklist` on Windows or `ps -p`
     * elsewhere lists it, for a host whose probes that start no program cannot tell, as
     * `php -S` without FFI on Windows.
     *
     * The program is stopped after {@see SettingsRegistry::PROCESS_ALIVE_READ_LIMIT_SECONDS},
     * because a page waits on it, and on a busy Windows machine a program's start can take
     * longer than PHP lets a page run. A question that gets no answer, in time or at all, reads
     * as a process that is alive, because every caller that acts on a process being gone
     * deletes or takes over something, such as a temporary file, a lease, or a session, while
     * alive only makes it wait for a later check. A caller that signals a process also confirms
     * its start mark first, which a process that is gone never gives.
     *
     * @param ?HostPlatform $platform The running host when null.
     * @param ?float $limitSeconds A shorter limit than the usual one, for a check that shares its time among its questions.
     */
    public static function isAliveByListing(int $pid, CommandOutputReader $reader = new CommandOutputReader(), ?HostPlatform $platform = null, ?float $limitSeconds = null): bool
    {
        if ($pid < 1) {
            return false;
        }
        $windows = ($platform ?? HostPlatform::current())->isWindows();
        $command = $windows
            ? CommandLine::create('tasklist')->with('/FI', 'PID eq ' . $pid, '/FO', 'CSV', '/NH')
            : CommandLine::create('ps')->with('-p', (string) $pid, '-o', 'pid=');
        // `ps -p` exits 1 with no output for a pid that no process has, which is an answer.
        $listed = $reader->read($command, $windows ? [] : [1], $limitSeconds ?? SettingsRegistry::PROCESS_ALIVE_READ_LIMIT_SECONDS);
        if ($listed->isFailure()) {
            return true;
        }
        $output = $listed->getValue();
        if ($windows) {
            // `tasklist` says in a sentence that no process has the pid, so a listing that
            // printed nothing has not answered, and that reads as alive too.
            return trim($output) === '' || stripos($output, '"' . $pid . '"') !== false;
        }

        return trim($output) !== '';
    }

    /**
     * Whether the process with pid `$pid` is stopped, as by SIGSTOP or a debugger, so it runs no
     * code until something lets it go on. Only Linux tells it without starting a program, from
     * the state in `/proc/<pid>/stat`, so every other host answers false.
     */
    public static function isStopped(int $pid): bool
    {
        if ($pid < 1 || HostPlatform::current() !== HostPlatform::Linux) {
            return false;
        }
        return self::stoppedFrom(@file_get_contents('/proc/' . $pid . '/stat'));
    }

    /**
     * Whether a `/proc/<pid>/stat` line names a stopped process, which is state `T`, or `t` when
     * a debugger stopped it. The state is read after the name's last `)`, so a name holding `) `
     * cannot shift it, and an unreadable line is no stopped process.
     */
    public static function stoppedFrom(string|false $stat): bool
    {
        $end = is_string($stat) ? strrpos($stat, ')') : false;

        return $end !== false && is_string($stat) && in_array(substr($stat, $end + 2, 1), ['T', 't'], true);
    }

    /**
     * When the process with pid `$pid` started, as text that only that process gives, or null
     * when this host cannot read it without starting a subprocess.
     *
     * A process that takes a pid after another ended gives another answer, so a pid recorded
     * with this answer is not mistaken for a later process. Linux reads the start in clock
     * ticks from `/proc` with the boot's id, and Windows the creation time from kernel32.
     */
    public static function startMarkOf(int $pid): ?string
    {
        if ($pid < 1) {
            return null;
        }
        $platform = HostPlatform::current();
        if ($platform->isWindows()) {
            $started = WindowsProcessTree::startedAtOf($pid);

            return $started === null ? null : 'windows:' . $started;
        }
        if ($platform !== HostPlatform::Linux) {
            return null;
        }
        return self::startMarkFrom(@file_get_contents('/proc/' . $pid . '/stat'), @file_get_contents('/proc/sys/kernel/random/boot_id'));
    }

    /**
     * {@see startMarkOf()}, or the start a subprocess prints where that reads none: `ps` on
     * macOS, and PowerShell on Windows without kernel32.
     *
     * macOS has no `/proc`, and FrankenPHP's own release for it has no FFI. `ps -o lstart` prints the start
     * the kernel recorded, to the second, which a later process on the same pid repeats only
     * if it starts in the same second. PowerShell prints the creation time kernel32 gives, so
     * both readers agree on Windows. This process's own mark is read once, because its start
     * never changes.
     *
     * @param ?float $limitSeconds A shorter limit than the usual one for PowerShell, for a check that shares its time among its questions.
     */
    public static function startMarkBySpawning(int $pid, ?float $limitSeconds = null): ?string
    {
        $mark = self::startMarkOf($pid);
        $platform = HostPlatform::current();
        // Windows asks PowerShell only when this PHP has no kernel32, because kernel32's null is final.
        if ($mark !== null || $pid < 1 || ($platform !== HostPlatform::MacOs && !$platform->isWindows())
            || ($platform->isWindows() && WindowsProcessTree::readsStarts())) {
            return $mark;
        }
        $self = getmypid();
        if (self::$ownStartMark !== null && self::$ownStartMark[0] === $pid && $pid === $self) {
            return self::$ownStartMark[1];
        }
        if ($platform->isWindows()) {
            $mark = self::startMarkByPowerShell($pid, limitSeconds: $limitSeconds);
        } else {
            $output = shell_exec(self::MACOS_START_COMMAND . $pid . ' 2>/dev/null');
            $mark = self::startMarkFromLstart(is_string($output) ? $output : null);
        }
        if ($mark !== null && $pid === $self) {
            self::$ownStartMark = [$pid, $mark];
        }

        return $mark;
    }

    /**
     * The start mark of the process with pid `$pid` that PowerShell prints, for a process whose
     * PHP cannot reach kernel32, as `php -S` under `ffi.enable=preload`, or null when it prints
     * none in time. PowerShell starts in 0.3 to 0.8 seconds on an idle machine, and on a loaded
     * Windows guest its start took so long that a page waiting for it passed PHP's 30 seconds,
     * so it is stopped after {@see SettingsRegistry::PROCESS_START_READ_LIMIT_SECONDS}, and a
     * caller reads the null as a start it cannot tell.
     */
    public static function startMarkByPowerShell(int $pid, CommandOutputReader $reader = new CommandOutputReader(), ?float $limitSeconds = null): ?string
    {
        $output = $reader->read(
            CommandLine::create('powershell.exe')->with('-NoProfile', '-NonInteractive', '-Command', '(Get-Process -Id ' . $pid . ' -ErrorAction Stop).StartTime.ToFileTimeUtc()'),
            [],
            $limitSeconds ?? SettingsRegistry::PROCESS_START_READ_LIMIT_SECONDS,
        );

        return self::startMarkFromFileTime($output->isSuccess() ? $output->getValue() : null);
    }

    /**
     * The start mark {@see startMarkBySpawning()} reads from the creation time PowerShell printed
     * as a FILETIME, which is the number kernel32 gives {@see startMarkOf()}, or null when it
     * printed none.
     */
    public static function startMarkFromFileTime(?string $output): ?string
    {
        $text = $output === null ? '' : trim($output);

        return $text !== '' && ctype_digit($text) ? 'windows:' . ltrim($text, '0') : null;
    }

    /**
     * The start mark {@see startMarkBySpawning()} reads from what `ps -o lstart=` printed in
     * the C locale, or null when it printed no start.
     */
    public static function startMarkFromLstart(?string $output): ?string
    {
        $pattern = '/^(?:Mon|Tue|Wed|Thu|Fri|Sat|Sun) ([A-Z][a-z]{2}) +(\d{1,2}) (\d{2}:\d{2}:\d{2}) (\d{4})$/';
        if ($output === null || preg_match($pattern, trim($output), $parts) !== 1) {
            return null;
        }

        return sprintf('darwin:%s-%s-%02d %s', $parts[4], $parts[1], (int) $parts[2], $parts[3]);
    }

    /**
     * The start mark {@see startMarkOf()} reads from a Linux process's `stat` line and the
     * boot's id, or null when the line names no start.
     *
     * A host that hides the boot's id, as systemd's `ProcSubset=pid` does, gives the start
     * alone. A later boot repeats that mark only for the same pid started in the same tick.
     */
    public static function startMarkFrom(string|false $stat, string|false $bootId): ?string
    {
        $end = is_string($stat) ? strrpos($stat, ')') : false;
        if (!is_string($stat) || $end === false) {
            return null;
        }
        // Field 22, the start, is the 20th after the name, which ends at the last ')'.
        $fields = explode(' ', trim(substr($stat, $end + 2)));
        if (!isset($fields[19]) || !ctype_digit($fields[19])) {
            return null;
        }
        $boot = is_string($bootId) ? trim($bootId) : '';

        return ($boot !== '' ? $boot : 'boot') . ':' . $fields[19];
    }

    /**
     * Whether a process with the given PID is alive, or null when this host cannot answer
     * without starting a subprocess.
     *
     * It uses `posix_kill($pid, 0)` where available and treats EPERM, which means the
     * process exists and this one may not signal it, as alive. On Windows it opens the
     * process through kernel32 and reads its exit code. A pid that no process has is dead,
     * and any other refusal is null. A call costs about 2 µs on Windows, against 700 ms for
     * `tasklist`, so a per-request path may ask it.
     */
    public static function isAliveWithoutSpawning(int $pid): ?bool
    {
        if ($pid < 1) {
            return false;
        }

        // The caller's own process is alive. Answering it here also stays reliable in a
        // restricted Windows environment where every probe below may be denied.
        if ($pid === getmypid()) {
            return true;
        }

        if (function_exists('posix_kill')) {
            // A zombie has exited and cannot do work while its parent waits to reap it.
            if (HostPlatform::current() === HostPlatform::Linux) {
                $stat = @file_get_contents('/proc/' . $pid . '/stat');
                if (is_string($stat)) {
                    $end = strrpos($stat, ')');
                    if ($end !== false && substr($stat, $end + 2, 1) === 'Z') {
                        return false;
                    }
                }
            }
            if (@posix_kill($pid, 0)) {
                return true;
            }
            // EPERM, errno 1, means the process exists and this one may not signal it,
            // which is what happens when the web-server user differs from the CLI user.
            return function_exists('posix_get_last_error') && posix_get_last_error() === 1;
        }

        return HostPlatform::current()->isWindows() ? self::windowsProcessIsAlive($pid) : null;
    }

    /**
     * The kernel32 answer for one pid, or null when FFI is unavailable or the process could
     * not be opened for a reason other than not existing.
     *
     * Every FFI call is `@`-suppressed as well as caught, because the CLI bootstrap's error
     * handler exits on a warning before a catch can run.
     * `FilesystemTypeReader::ffiDriveType()` has the account.
     */
    private static function windowsProcessIsAlive(int $pid): ?bool
    {
        $kernel32 = self::kernel32();
        if ($kernel32 === null) {
            return null;
        }

        try {
            // @phpstan-ignore method.notFound (bound dynamically by the cdef in kernel32())
            $handle = @$kernel32->OpenProcess(self::PROCESS_QUERY_LIMITED_INFORMATION, 0, $pid);
            if (!$handle instanceof \FFI\CData || @\FFI::isNull($handle)) {
                // @phpstan-ignore method.notFound (bound dynamically by the cdef in kernel32())
                $error = @$kernel32->GetLastError();

                return $error === self::ERROR_INVALID_PARAMETER ? false : null;
            }

            $exitCode = @$kernel32->new('unsigned long');
            // @phpstan-ignore method.notFound (bound dynamically by the cdef in kernel32())
            $read = @$kernel32->GetExitCodeProcess($handle, \FFI::addr($exitCode));
            // @phpstan-ignore method.notFound (bound dynamically by the cdef in kernel32())
            @$kernel32->CloseHandle($handle);
            if ($read === 0) {
                return null;
            }

            // @phpstan-ignore property.notFound (a scalar FFI\CData exposes its value as cdata)
            return $exitCode->cdata === self::STILL_ACTIVE;
            // @phpstan-ignore catch.swallowedException
        } catch (\Throwable) {
            // Null sends the caller to its subprocess fallback, which is the answer a host
            // without this binding gets anyway.
            return null;
        }
    }

    /**
     * The kernel32 binding, created once per process, or null when FFI cannot load it.
     *
     * Some PHP builds lack the FFI extension, and `ffi.enable=preload` refuses it under the
     * built-in dev server. The answer is a property of the process, so it is kept.
     */
    private static function kernel32(): ?\FFI
    {
        if (self::$kernel32 !== null) {
            return self::$kernel32 === false ? null : self::$kernel32;
        }

        self::$kernel32 = false;
        if (!extension_loaded('ffi') || !class_exists(\FFI::class)) {
            return null;
        }

        try {
            self::$kernel32 = @\FFI::cdef(
                'typedef void *HANDLE;
                 HANDLE OpenProcess(unsigned long dwDesiredAccess, int bInheritHandle, unsigned long dwProcessId);
                 int GetExitCodeProcess(HANDLE hProcess, unsigned long *lpExitCode);
                 int CloseHandle(HANDLE hObject);
                 unsigned long GetLastError(void);',
                'kernel32.dll',
            );
            // @phpstan-ignore catch.swallowedException
        } catch (\Throwable) {
            // A process whose FFI cannot reach kernel32 keeps false and uses tasklist.
            return null;
        }

        return self::$kernel32;
    }

    /** Cached path of bash for shellWithFdCleanup(); '' when unavailable. */
    private static ?string $bashPath = null;

    /** {@see setsidPath()}'s answer, once probed. */
    private static ?string $setsidPath = null;

    /**
     * The Mac's stand-in for `setsid`: a new session, then the command in place of perl, so the
     * pid stays the child's own. It has no single quote, so one pair of shell quotes holds it.
     */
    private const string MAC_SETSID = 'setsid; exec { $ARGV[0] } @ARGV; exit 127';

    /**
     * The descriptor-closing loop, for a shell that can address multi-digit descriptors.
     *
     * It walks `/proc/self/fd` rather than a fixed numeric range, so it closes descriptors
     * above any range that could have been picked and skips the ones that were never open.
     * `[ -e "$f" ]` drops the descriptor the glob itself used, which is gone by the time
     * the loop body runs. A variable cannot appear in a redirection's descriptor position,
     * which is why there is an `eval`.
     */
    private const string PROLOGUE_BASH
        = 'for f in /proc/self/fd/[0-9]*; do [ -e "$f" ] || continue; n=${f##*/}; '
        . '[ "$n" -le 2 ] || eval "exec $n>&-" 2>/dev/null; done; ';

    /**
     * The same loop reduced to what a POSIX `sh` can survive: descriptors 3 to 9 only.
     *
     * `[3-9]` is a single-character glob, so a multi-digit descriptor is never named.
     * {@see shellWithFdCleanup()} says why naming one is fatal rather than ineffective.
     * Closing a descriptor in that range that is not open is safe in dash, measured, and
     * the `-e` test skips those anyway.
     */
    private const string PROLOGUE_POSIX
        = 'for f in /proc/self/fd/[3-9]; do [ -e "$f" ] && eval "exec ${f##*/}>&-" 2>/dev/null; done; ';

    /**
     * Returns a full shell invocation that runs $script with the file descriptors it
     * inherited from this process closed first.
     *
     * A spawned child inherits every descriptor this process holds that is not
     * `O_CLOEXEC`, and holds them for its whole runtime. Under FrankenPHP those are the
     * files PHP opened without `e`: the app's logs, the worker's script, and a film or
     * subtitle a request opened. Measured on Debian 13 on 2026-11-12: a share watch started
     * from a request held `app.log`, `index.log` and the worker's `index.php`. A child that
     * runs for minutes, as a share watch, an ffmpeg transcode or the background runner does,
     * keeps a film's drive from unmounting and a deleted log's space in use as long.
     *
     * PHP 8.5.12 opens its session file close-on-exec, and FrankenPHP's sockets are Go's,
     * which are all close-on-exec, so neither reaches a child. Under `php -S` the listening
     * socket is PHP's own, and a child that kept it would keep the port from a restarted
     * server.
     *
     * The loop has to run under bash, because dash cannot address a multi-digit descriptor
     * at all. `exec 17>&-` lexes as the command `17` with a `>&-` redirection, and "17: not
     * found" from a special builtin makes a non-interactive shell exit, before the `exec`
     * that starts the real command. Measured on Debian 13, where `/bin/sh` is dash, on
     * 2026-08-24: with descriptor 17 open in the parent, the whole spawn produced no child
     * and no output, because the `2>/dev/null` on the close swallows the one line that
     * would have named the cause, while `echo $!` still printed a plausible pid, so the
     * launcher logged a successful spawn of a process that does not exist.
     *
     * With only single-digit descriptors open the same construct works, which is what makes
     * it expensive: it passes every test on a quiet box and on any host whose `/bin/sh` is
     * bash, and starts failing under the load that pushes an inherited descriptor past 9.
     *
     * The loop therefore runs under bash whenever bash exists, which is every platform this
     * app supports: Debian and the Docker image have it as a required package, and on
     * Fedora and Rocky `/bin/sh` is bash. The `sh` fallback is for a host that has neither,
     * and it closes 3 to 9 only. Partial cleanup that a POSIX shell survives beats total
     * cleanup that kills the spawn.
     */
    public static function shellWithFdCleanup(string $script): string
    {
        return self::shellWithFdCleanupUnder($script, self::bashPath());
    }

    /**
     * The rule, over a supplied bash path.
     *
     * It is separate from {@see shellWithFdCleanup()} because the branch production always
     * takes is one a Windows development box can never take, and it is the branch the
     * outage was in. {@see bashPath()} answers `''` unconditionally on Windows and does not
     * probe, so every test run there composes the `sh` fallback while every deployment has
     * bash and composes the other one. The probe also memoizes into a `private static`, so
     * a test could not vary it even by arranging a PATH: the first answer of the process is
     * the only answer.
     *
     * That is the shape CODING_STANDARDS § "Never let the development machine decide what
     * a test covers" describes, over the pair of prologues whose difference took the live
     * server down. {@see shellWithFdCleanup()} has what dash does with the wrong one. With
     * the path as an argument both compositions are pinned here.
     *
     * {@see PathReachability::describe()}, {@see DriveLetterResolver::describe()} and
     * {@see CommandRunner::localeEnvironment()} have the same shape for the same reason.
     *
     * @param string $bashPath Where bash is, or `''` when this host has none.
     * @param ?HostPlatform $platform The running host when null. macOS has no `/proc`, so its
     *        loop walks `/dev/fd`, which lists the same descriptors there, measured on macOS 27.
     */
    public static function shellWithFdCleanupUnder(string $script, string $bashPath, ?HostPlatform $platform = null): string
    {
        // POSIX quoting explicitly, never escapeshellarg(). This composes a script for a
        // POSIX shell, and escapeshellarg() quotes for the host: double quotes on Windows,
        // inside which a POSIX shell goes on expanding `$` and backticks. Nothing here
        // runs on Windows, but the tests that fence it do.
        if ($bashPath === '') {
            return 'sh -c ' . CommandLine::quoteFor(self::descriptorCleanup('', $platform) . $script, false);
        }

        return CommandLine::quoteFor($bashPath, false) . ' -c '
            . CommandLine::quoteFor(self::descriptorCleanup($bashPath, $platform) . $script, false);
    }

    /**
     * The loop that closes every descriptor a shell inherited past 2, ready to start a script:
     * every one under bash, when `$bashPath` names it, and 3 to 9 under a POSIX `sh`.
     * {@see shellWithFdCleanup()} says why the shell decides the loop.
     */
    public static function descriptorCleanup(string $bashPath, ?HostPlatform $platform = null): string
    {
        $descriptors = ($platform ?? HostPlatform::current()) === HostPlatform::MacOs ? '/dev/fd/' : '/proc/self/fd/';

        return str_replace('/proc/self/fd/', $descriptors, $bashPath === '' ? self::PROLOGUE_POSIX : self::PROLOGUE_BASH);
    }

    /**
     * The argv that runs `$argv` with the descriptors it inherited past 2 closed first, for a
     * child `proc_open()` starts. The shell `exec`s `$argv`, so the child's pid is its own.
     *
     * @param non-empty-list<string> $argv
     * @return non-empty-list<string>
     */
    public static function argvWithFdCleanup(array $argv, string $priorityWords = ''): array
    {
        return self::argvWithFdCleanupUnder($argv, self::bashPath(), priorityWords: $priorityWords);
    }

    /**
     * {@see argvWithFdCleanup()} over a supplied bash path, for the reason
     * {@see shellWithFdCleanupUnder()} gives.
     *
     * @param non-empty-list<string> $argv
     * @param string $bashPath Where bash is, or `''` when this host has none.
     * @return non-empty-list<string>
     */
    public static function argvWithFdCleanupUnder(array $argv, string $bashPath, ?HostPlatform $platform = null, string $priorityWords = ''): array
    {
        return [$bashPath === '' ? '/bin/sh' : $bashPath, '-c', $priorityWords . self::descriptorCleanup($bashPath, $platform) . 'exec "$@"', 'sh', ...$argv];
    }

    /**
     * {@see argvWithFdCleanup()} for a media tool, whose file nobody vouches for.
     *
     * On Linux the tool is first in line when memory runs out, so the kernel ends it and not the
     * server, and it takes no more than `$memoryLimitBytes` of address space when one is given.
     * Both are set by the shell for itself before it becomes the tool, and neither stops it.
     *
     * @param non-empty-list<string> $argv
     * @return non-empty-list<string>
     */
    public static function mediaToolArgv(array $argv, ?int $memoryLimitBytes = null, string $priorityWords = ''): array
    {
        return self::mediaToolArgvUnder($argv, $memoryLimitBytes, self::bashPath(), priorityWords: $priorityWords);
    }

    /**
     * {@see mediaToolArgv()} over a supplied bash path, for the reason
     * {@see shellWithFdCleanupUnder()} gives.
     *
     * @param non-empty-list<string> $argv
     * @param string $bashPath Where bash is, or `''` when this host has none.
     * @return non-empty-list<string>
     */
    public static function mediaToolArgvUnder(array $argv, ?int $memoryLimitBytes, string $bashPath, ?HostPlatform $platform = null, string $priorityWords = ''): array
    {
        $limits = self::firstToEnd($platform);
        if ($limits !== '' && $memoryLimitBytes !== null) {
            $limits .= 'ulimit -v ' . intdiv($memoryLimitBytes, 1024) . ' 2>/dev/null; ';
        }
        $limits .= $priorityWords;

        return [
            $bashPath === '' ? '/bin/sh' : $bashPath,
            '-c',
            $limits . self::descriptorCleanup($bashPath, $platform) . 'exec "$@"',
            'sh',
            ...$argv,
        ];
    }

    /** The words by which a shell on Linux makes itself the first the kernel ends when memory runs out, else ''. */
    public static function firstToEnd(?HostPlatform $platform): string
    {
        return ($platform ?? HostPlatform::current()) === HostPlatform::Linux
            ? '{ echo ' . SettingsRegistry::MEDIA_TOOL_OOM_SCORE . ' > /proc/self/oom_score_adj; } 2>/dev/null; '
            : '';
    }

    /**
     * Compose a detached POSIX spawn: `$command` with inherited descriptors closed, output
     * appended to `$logFile`, and its pid echoed. {@see DetachedProcess::spawnPosix()} runs
     * it with the variables a launcher forwards in the shell's environment, so the command
     * line carries no assignment and no secret.
     *
     * This is the single authority for the shape every launcher used to build by hand.
     * Three things about it matter and none is visible at a glance:
     *
     *  - The descriptor cleanup runs first, before the command exists.
     *    {@see shellWithFdCleanup()} has the outage that proves why.
     *  - `exec` replaces the cleanup shell, so the pid `$!` reports is the spawned
     *    process's own rather than a shell about to disappear. That pid is what the lease
     *    row records and what every later liveness check looks for. It is composed here
     *    rather than left to callers, because a caller that forgets it produces a pid that
     *    is wrong in a way nothing detects.
     *  - The redirections apply to the cleanup shell, so 0, 1 and 2 already point at the
     *    log by the time the loop runs, which is why the loop skips those three and closes
     *    only what was inherited.
     */
    public static function detachedShellCommand(string $command, string $logFile, bool $isMediaTool = false, bool $ownSession = false): string
    {
        return self::detachedShellCommandUnder(
            $command,
            $logFile,
            self::bashPath(),
            null,
            $isMediaTool,
            $ownSession ? self::setsidPath() : '',
            $ownSession,
            $isMediaTool ? getenv() : [],
        );
    }

    /**
     * The same composition over a supplied bash path.
     * {@see shellWithFdCleanupUnder()} says why the path is an argument.
     *
     * @param string $bashPath Where bash is, or `''` when this host has none.
     * @param ?HostPlatform $platform The running host when null.
     * @param bool $isMediaTool Whether the command is a media tool, which {@see mediaToolArgv()} marks.
     * @param string $setsidPath Where `setsid` is on Linux, or `''` when this host has none.
     * @param bool $ownSession Whether the child starts in a session of its own, which {@see ownSessionPrefix()} says.
     * @param array<string, string> $environment This process's environment, from which a media tool's
     *        shell exports the UTF-8 locale {@see \App\Core\Process\CommandRunner::localeEnvironment()} fills
     *        in, because the shell starts with this process's environment and a tool under the POSIX
     *        locale reads nothing from a path that holds a character outside ASCII.
     */
    public static function detachedShellCommandUnder(
        string        $command,
        string        $logFile,
        string        $bashPath,
        ?HostPlatform $platform = null,
        bool          $isMediaTool = false,
        string        $setsidPath = '',
        bool          $ownSession = false,
        array         $environment = [],
    ): string {
        $mediaTool = $isMediaTool
            ? self::firstToEnd($platform) . ExecCommandExecutor::localeExports($environment, ($platform ?? HostPlatform::current())->isWindows())
            : '';

        return ($ownSession ? self::ownSessionPrefix($platform, $setsidPath) : '')
            . self::shellWithFdCleanupUnder($mediaTool . 'exec ' . $command, $bashPath, $platform)
            . ' < /dev/null >> ' . CommandLine::quoteFor($logFile, false) . ' 2>&1 & echo $!';
    }

    /**
     * The words, ending in a space, that start a detached child in a POSIX session of its own,
     * or `''` when this host has no way to.
     *
     * A task worker that another worker starts would otherwise sit in the starter's process
     * group and session until its own `posix_setsid()` at boot, which takes about a second. A
     * stop of the starter's run in that second signals the starter's group and ends every
     * member of its session, so it also ended the booting worker of a run nobody stopped, and
     * that run failed with "The task could not start". The prefix runs before the cleanup
     * shell, so the child leaves the starter's session before anything else of it runs.
     *
     * Linux has util-linux `setsid`, which calls setsid() and then execs the command, so the
     * pid `$!` reports stays the child's own. It forks only when the caller leads a process
     * group, and a child that a non-interactive shell puts in the background never does.
     * macOS has no `setsid` program, so a Mac runs the same two steps in the system's
     * `/usr/bin/perl`, as {@see \App\Core\Process\PosixTimeout} does for its watchdog. A
     * Linux host without `setsid` gets no prefix, and the worker's own `posix_setsid()` at boot
     * still gives it a session, only later.
     *
     * @param ?HostPlatform $platform The running host when null.
     * @param string $setsidPath Where `setsid` is on Linux, or `''` when this host has none.
     */
    public static function ownSessionPrefix(?HostPlatform $platform, string $setsidPath): string
    {
        $platform ??= HostPlatform::current();
        if ($platform->isWindows()) {
            return '';
        }
        if ($platform === HostPlatform::MacOs) {
            return "/usr/bin/perl -MPOSIX -e '" . self::MAC_SETSID . "' ";
        }

        return $setsidPath === '' ? '' : CommandLine::quoteFor($setsidPath, false) . ' ';
    }

    /** Path of util-linux `setsid`, '' when there is none or on Windows or macOS. Probed once per process. */
    public static function setsidPath(): string
    {
        if (self::$setsidPath !== null) {
            return self::$setsidPath;
        }
        $platform = HostPlatform::current();
        self::$setsidPath = $platform->isWindows() || $platform === HostPlatform::MacOs
            ? ''
            : trim((string) @shell_exec('command -v setsid 2>/dev/null'));

        return self::$setsidPath;
    }

    /** Path of bash, '' when there is none or on Windows. Probed once per process. */
    public static function bashPath(): string
    {
        if (self::$bashPath !== null) {
            return self::$bashPath;
        }

        // Windows never reaches the POSIX spawn paths, and probing there would hand
        // `command -v` to cmd.exe for nothing.
        self::$bashPath = HostPlatform::current()->isWindows()
            ? ''
            : trim((string) @shell_exec('command -v bash 2>/dev/null'));

        return self::$bashPath;
    }
}
