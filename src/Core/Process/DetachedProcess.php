<?php

declare(strict_types=1);

namespace App\Core\Process;

use App\Config\Cli\RunEnvironment;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\ProcessUtils;

/**
 * The one way this app starts a fire-and-forget background process, on Windows and on POSIX.
 *
 * A spawn through `exec('cmd.exe /C "start "" /B ... >> log 2>&1"')` does not return when
 * cmd.exe exits. `exec()` waits for EOF on the pipe it opened for cmd.exe's stdout, and the
 * `start /B` grandchild inherits that pipe handle, so `exec()` returns when the grandchild
 * exits. Measured on PHP 8.5.7 on Windows with a child sleeping 15 s:
 *
 * | spawn                                            | parent returns | child runs |
 * |--------------------------------------------------|----------------|------------|
 * | `exec` with `cmd /C start "" /B ... >> log 2>&1`  | 15.12 s        | yes        |
 * | the same, plus `< NUL`                            | 15.11 s        | yes        |
 * | `proc_open` bypass_shell, file fds, no proc_close | 0.00 s         | yes        |
 * | the same, with `proc_close()`                     | 15.07 s        | yes        |
 *
 * For the task worker that holds the request which enqueued a job for the whole job. For a
 * daemon loop that never exits it holds forever: `WebKernel::ensureBackgroundServices()`
 * runs before the router, so against a fresh database, where a stale lease means a launch,
 * the web server blocks on its first boot and answers no request, with the port listening
 * and connections accepted. It stays hidden because a scheduler is normally already alive
 * and a fresh lease means no launch.
 *
 * Four properties of the spawn carry that result:
 *
 *  - `bypass_shell` calls CreateProcess directly, so there is no cmd.exe, no `start`, no
 *    quoting pyramid and no intermediate process whose handles anyone can inherit;
 *  - file descriptors for all three streams mean the parent opens no pipe, so there is
 *    nothing it can block reading. That is the fix, and `< NUL` alone is not, per row 2.
 *    stdout and stderr share one handle, because opening the same file twice loses one of
 *    them, as the comment at the descriptor table describes;
 *  - no `proc_close()`, because it waits for the child, per row 4, which is the thing being
 *    avoided. Letting the handle fall out of scope does not wait, and rows 3 and 4 differ
 *    only by that call. The child outlives the parent process and runs to completion after
 *    it exits;
 *  - the environment is merged rather than replaced, because `proc_open` with an explicit
 *    `$env` array replaces the child's whole environment and would drop `PATH`. Merging over
 *    `getenv()` also carries a `putenv()` value set at runtime, which is how `TABULARR_DATA_DIR`
 *    reaches a child, as tests/Visual/prepare-fixture.php relies on. The variables a run hands to
 *    its own processes, {@see RunEnvironment}, are the exception and arrive blank, because the child
 *    outlives the run.
 *
 * On POSIX, {@see spawnPosix()} runs the shell command
 * {@see ProcessUtils::detachedShellCommand()} composed, which backgrounds the child and
 * echoes its pid. The variables it forwards reach the shell through its environment, never
 * its command line, because any local account reads a command line.
 *
 * There are two Windows paths because `bypass_shell` avoids an intermediate process and
 * cannot avoid handle inheritance. `proc_open` always passes `bInheritHandles = TRUE`,
 * because that flag delivers the file handles above, and every other inheritable handle
 * rides along. Under `php -S` that includes the listening socket, which a detached child
 * then holds open long after the server is killed, so a same-port restart is impossible.
 *
 * The spawn is therefore chosen by whether this process owns a listening socket a child
 * could capture, which {@see needsNonInheritingSpawn()} answers. Only the built-in dev
 * server does. Production is FrankenPHP, whose sockets Go creates non-inheritable, and the
 * CLI has no listener, so both keep the direct path. The dev server pays about 235 ms per
 * spawn for a hop that inherits nothing, and so does the update installer, which outlives the
 * service it was started from.
 *
 * {@see \Tests\Unit\Core\Process\DetachedProcessTest} pins the timing, because a regression
 * here produces no error: the process starts and takes the caller down with it.
 * {@see \Tests\Integration\Core\Process\ListenSocketInheritanceTest} pins the inheritance,
 * which is observable only after the parent is killed.
 */
final class DetachedProcess
{
    private function __construct() {}

    /**
     * Whether a spawn from this SAPI takes the longer path to avoid handing the child a
     * listening socket.
     *
     * It takes the SAPI rather than reading `PHP_SAPI`, so both answers can be pinned.
     * PHPUnit runs under `cli`, so the branch that matters, `cli-server`, is one the
     * development host cannot reach on its own, and a test that let the host decide would
     * cover neither.
     *
     * `cli-server` is the only SAPI that owns a listening socket and creates it inheritable.
     * FrankenPHP serves production and its sockets come from Go, which sets
     * `WSA_FLAG_NO_HANDLE_INHERIT`, and plain `cli` listens for nothing.
     */
    public static function needsNonInheritingSpawn(string $sapi): bool
    {
        return $sapi === 'cli-server';
    }

    /**
     * Starts `$command` detached, with its output appended to `$logFile`.
     *
     * It is Windows-only, and a caller keeps its own POSIX branch. It returns as soon as the
     * child exists, and the child's own success or failure belongs to its log.
     *
     * @param string $command A fully quoted command line, not passed through a shell.
     * @param array<string, string> $env Extra variables layered over the parent's environment.
     * @return Result<null>
     */
    public static function spawnWindows(string $command, string $logFile, array $env = []): Result
    {
        $spawned = self::spawnWindowsReturningPid($command, $logFile, $env);

        return $spawned->isFailure()
            ? Result::commandFailure($spawned->getMessage())
            : Result::success($spawned->getMessage(), LogLevel::Debug);
    }

    /**
     * {@see spawnWindows()}, handing back the child's real PID.
     *
     * `bypass_shell` is what makes that possible. Without it Windows spawns cmd.exe and
     * `proc_get_status()` reports its pid, which dies at once and leaves the real process
     * unaddressable. A caller that later checks liveness or kills the child, such as the HLS
     * transcode supervisor, uses this rather than {@see spawnWindows()}.
     *
     * @param string $command A fully quoted command line, not passed through a shell, so it
     *                        is a plain executable invocation with no pipes, redirections or
     *                        `&&`.
     * @param array<string, string> $env Extra variables layered over the parent's environment.
     * @param bool $inheritHandles False gives the child none of this process's handles, through
     *                             {@see NonInheritingSpawn}, for a child that outlives the
     *                             service. One that inherits the service's output pipe keeps
     *                             its supervisor alive, and its log and its program file open.
     * @return Result<int>
     */
    public static function spawnWindowsReturningPid(string $command, string $logFile, array $env = [], bool $inheritHandles = true): Result
    {
        $env += RunEnvironment::blank();
        if (!$inheritHandles || self::needsNonInheritingSpawn(PHP_SAPI)) {
            return NonInheritingSpawn::spawn($command, $logFile, $env);
        }

        $environment = ProcessEnvironment::forChild($env);
        if ($environment->isFailure()) {
            return Result::commandFailure($environment->getMessage())->withCategory(LogCategory::forClass(self::class));
        }

        // One handle, shared by both output streams, rather than two
        // `['file', $logFile, 'a']` entries, which drops stdout.
        //
        // Windows cannot open the same file twice this way. `proc_open` opens each 'file'
        // descriptor with its own CreateFile, the second loses to the first on sharing, and
        // the descriptor it could not open is left inherited rather than reported. The log
        // then fills with the child's stderr while its stdout goes to whatever the parent's
        // console was, which in a service is nowhere. Measured on PHP 8.5.7: with both
        // entries the log holds stderr alone, with either entry alone that stream arrives,
        // and with one handle for both they arrive in order. A detached worker's log is its
        // only record, and the missing half is every progress line it wrote.
        $log = @fopen($logFile, 'ab');
        if (!is_resource($log)) {
            return Result::commandFailure('Could not open the detached log file: ' . LogText::path($logFile))->withCategory(LogCategory::forClass(self::class));
        }

        // Append mode is a property of PHP's stream rather than of the OS handle the child
        // inherits, and PHP does not move the underlying file pointer until its own first
        // write, which never comes because the child writes everything on this handle.
        // Without the seek the child starts at offset 0 and overwrites the previous run's
        // log from the beginning, which measured as "from the previous run" coming back as
        // "ious run". Seeking makes the position real before the handle is duplicated. `NUL`
        // is not seekable and does not need to be.
        @fseek($log, 0, SEEK_END);

        $descriptors = [
            0 => ['file', 'NUL', 'r'],
            1 => $log,
            2 => $log,
        ];

        $pipes = [];
        error_clear_last();
        $process = @proc_open(
            $command,
            $descriptors,
            $pipes,
            null,
            $environment->getValue(),
            ['bypass_shell' => true],
        );

        if (!is_resource($process)) {
            fclose($log);
            // PHP reports why Windows refused, such as "CreateProcess failed: The requested
            // operation requires elevation.", only as the warning suppressed above.
            $reason = preg_replace('/^proc_open\(\): /', '', error_get_last()['message'] ?? '') ?? '';

            return Result::commandFailure(
                'Could not spawn detached process: ' . CommandRedactor::redact($command) . ($reason !== '' ? ' (' . $reason . ')' : ''),
            )->withCategory(LogCategory::forClass(self::class));
        }

        // The status is read before the handle is released, because the pid is gone
        // afterwards.
        $pid = proc_get_status($process)['pid'];

        // The child holds its own duplicate, so releasing this one costs it nothing and
        // buys back what an open log handle takes away: on Windows a rotation's rename fails
        // while anyone has the file open, and this process is long-lived.
        fclose($log);

        // Not proc_close($process), which waits for the child to exit and is the defect this
        // class prevents. The handle is released when it goes out of scope, which does not
        // wait, as the class docblock's measurements show.
        return Result::successWithInt(
            $pid,
            'Spawned detached process (pid=' . $pid . ', log=' . LogText::path($logFile) . ').',
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Runs a POSIX spawn {@see ProcessUtils::detachedShellCommand()} composed, with `$env`
     * layered over this process's environment, and returns the pid the shell echoes.
     *
     * The variables reach the shell through its environment and never its command line. Any
     * local account reads a command line from `/proc/<pid>/cmdline` or `ps`, while an
     * environment is readable only by its own account and root, and a launcher forwards the
     * Mercure publisher key and the lease token. The descriptors are `/dev/null` and a pipe
     * for the echoed pid, and stderr is this process's, as it was under `shell_exec()`. The
     * pipe closes when the shell exits, because the child's output goes to its log.
     *
     * @param string $shellCommand A command for `/bin/sh -c` that backgrounds the child and echoes its pid.
     * @param array<string, string> $env Extra variables layered over the parent's environment.
     * @return Result<int> The pid, which is 0 when the shell echoed none.
     */
    public static function spawnPosix(string $shellCommand, #[\SensitiveParameter] array $env = []): Result
    {
        $environment = ProcessEnvironment::forChild($env + RunEnvironment::blank());
        if ($environment->isFailure()) {
            return Result::commandFailure($environment->getMessage())->withCategory(LogCategory::forClass(self::class));
        }

        $pipes = [];
        error_clear_last();
        $process = @proc_open(['/bin/sh', '-c', $shellCommand], [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w']], $pipes, null, $environment->getValue());
        if (!is_resource($process)) {
            $reason = preg_replace('/^proc_open\(\): /', '', error_get_last()['message'] ?? '') ?? '';

            return Result::commandFailure(
                'Could not spawn detached process: ' . CommandRedactor::redact($shellCommand) . ($reason !== '' ? ' (' . $reason . ')' : ''),
            )->withCategory(LogCategory::forClass(self::class));
        }

        $echoed = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        proc_close($process);
        $pid = (int) trim(is_string($echoed) ? $echoed : '');

        return Result::successWithInt($pid, 'Spawned detached process (pid=' . $pid . ').', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }
}
