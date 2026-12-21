<?php

declare(strict_types=1);

namespace App\Core\Process;

use App\Config\AppDataRoot;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;

/**
 * A Windows spawn whose child inherits none of this process's handles.
 *
 * PHP's `proc_open()` always calls `CreateProcessW` with `bInheritHandles = TRUE`, because
 * that flag is the only way to hand the child the file handles that become its stdout and
 * stderr. The flag is all-or-nothing, so every other inheritable handle goes with them, and
 * under `php -S` that includes the server's listening socket.
 *
 * The consequence is a dev server that cannot be restarted on its own port. Measured on
 * 2026-08-06: force-kill `php -S` after it has spawned a detached child and the port stays
 * in LISTEN owned by the dead pid, while a relaunched server on the same port prints
 * "started" and accepts nothing, because the socket in the surviving child takes every
 * connection. Killing that child releases the port at once.
 *
 * It is the Windows counterpart of
 * {@see \App\Core\Utils\ProcessUtils::shellWithFdCleanup()}, which closes inherited
 * descriptors on POSIX for the same reason. Windows has no equivalent way to close a
 * descriptor in the child, so the escape is a different spawn.
 *
 * The spawn goes through PowerShell. Measured on a Windows 10 host under PHP 8.5.7 with a
 * child sleeping 600 s, where "socket" is whether the child inherited `php -S`'s listening
 * socket:
 *
 * | spawn                                          | socket | env | stdout to log | real pid | cost   |
 * |------------------------------------------------|--------|-----|---------------|----------|--------|
 * | `proc_open` with bypass_shell, the direct path  | yes    | yes | yes           | yes      | 13 ms  |
 * | WMI `Win32_Process.Create`                      | no     | no  | no            | yes      | slow   |
 * | `Start-Process`, no redirection                 | no     | yes | no            | yes      | 223 ms |
 * | `Start-Process` with `-RedirectStandard*`       | yes    | yes | yes           | yes      | 220 ms |
 * | `Start-Process` to `cmd.exe /c ... >> log 2>&1` | no     | yes | yes           | cmd's    | 235 ms |
 *
 * Three of those rows are dead ends:
 *
 *  - WMI drops the environment. WmiPrvSE creates the child, so it gets a fresh environment
 *    block, and a variable set in the caller arrived as `MISSING`. That is the failure
 *    {@see \Tests\Unit\Core\Process\DetachedLauncherEnvContractTest} prevents, where the
 *    child resolves `<app>/data` instead of the real data root and runs against an empty
 *    database;
 *  - `-RedirectStandardOutput` re-inherits. It flips .NET to `UseShellExecute = false`,
 *    which is CreateProcess with `bInheritHandles = TRUE` again, and PowerShell had already
 *    inherited the socket. Redirection is the mechanism, so it cannot stay on the near side
 *    of the boundary;
 *  - dropping the redirect loses the diagnostics. {@see \App\Core\Logging\ConsoleSink}
 *    echoes every log record under the CLI SAPI, so a detached daemon's whole log reaches
 *    `scheduler.log` and `worker-N.log` through stdout, and those files are more than a
 *    crash net.
 *
 * What works is putting the redirect on the far side. `Start-Process` without redirection
 * uses `ShellExecuteEx`, which passes no handles, and the `cmd.exe` it starts opens the
 * child's output file itself, so nothing crosses the boundary but a command line.
 *
 * That file is the child's own, and `cmd.exe` appends it to the log when the child ends,
 * because a `cmd.exe` refuses every other writer of a file it has open. Several launchers
 * name one log for every child they start, so a `cmd.exe` that held the log for its child's
 * whole run left a second child started meanwhile, such as Setup's webhook job for a second
 * app, never running, while its spawn reported success. The child's output therefore reaches
 * the log when the child ends, and until then it is in the `.part` file beside the log.
 *
 * `-PassThru` reports the process PowerShell started, which in the `cmd.exe` form is cmd's
 * pid rather than the child's. The form is therefore chosen by whether a log file was asked
 * for rather than by the caller. A spawn that wants stdout captured, through
 * {@see DetachedProcess::spawnWindows()}, discards the pid, and the one caller that needs a
 * real pid, {@see \App\Streaming\HlsProcessSupervisor}, passes `NUL` as its log and
 * takes the direct form, so it gets ffmpeg's own pid.
 *
 * It costs about 235 ms per spawn against the direct path's 13 ms, and the `cmd.exe` form
 * adds one cmd.exe that lives as long as the child, because that is what holds the child's
 * output file open and appends it to the log afterwards. Outside the dev server only the
 * update installer, with `NUL`, and a task worker pay it, since
 * {@see DetachedProcess::needsNonInheritingSpawn()} keeps every other SAPI on the direct
 * path. A task worker takes it for a process tree of its own, which the task engine's
 * `TaskWorkerLauncher::spawnOnWindows()` describes. The cmd.exe is load-bearing: killing it
 * closes the child's stdout.
 *
 * The PowerShell program is written to a temporary `.ps1` as UTF-8 with a byte order mark and
 * run with `-File`, so the only thing on PHP's command line is a path this class generated,
 * and a folder name in any script reaches the child as it is. The `cmd.exe` form takes the
 * program, its arguments, the log path, and the path of the child's own output from four
 * variables, `TABULARR_SPAWN_PROGRAM`, `TABULARR_SPAWN_ARGUMENTS`, `TABULARR_SPAWN_LOG`, and
 * `TABULARR_SPAWN_OUTPUT`, which the child inherits and nothing reads.
 * `Start-Process -ArgumentList` does not quote its elements, and a media path such as
 * `A B [1080p].mkv` arrives as the single token `A`, so the child's command line is built
 * once by the caller and passed through as one pre-quoted string.
 */
final class NonInheritingSpawn
{
    /** The prefix PowerShell reports the pid it started under. Anything else on stdout is noise. */
    private const string PID_PREFIX = 'PID:';

    /** The variable that carries the child's program to the `cmd.exe` of the log form. */
    private const string EXECUTABLE_VARIABLE = 'TABULARR_SPAWN_PROGRAM';

    /** The variable that carries the child's arguments, quoted as the caller built them. */
    private const string ARGUMENTS_VARIABLE = 'TABULARR_SPAWN_ARGUMENTS';

    /** The variable that carries the log path to the `cmd.exe` of the log form. */
    private const string LOG_VARIABLE = 'TABULARR_SPAWN_LOG';

    /**
     * The variable that carries the path of the file of the child's own output, which the
     * `cmd.exe` of the log form appends to the log when the child ends.
     */
    private const string OUTPUT_VARIABLE = 'TABULARR_SPAWN_OUTPUT';

    /**
     * How many times the `cmd.exe` of the log form tries to append the child's output to the
     * log, a second apart. Another `cmd.exe` holds the log only while it appends, which takes
     * moments, so a minute of tries outlasts any such wait, and output that still could not
     * be appended stays in its own file beside the log.
     */
    private const int APPEND_TRIES = 60;

    /**
     * The byte order mark that makes Windows PowerShell read the script as UTF-8. Without it
     * PowerShell 5.1 reads a script in the system's own code page, so a path with a letter
     * outside it, such as an accented, Cyrillic, or Japanese one, names another folder.
     */
    private const string UTF8_MARK = "\xEF\xBB\xBF";

    private function __construct() {}

    /**
     * Starts `$command` so the child inherits none of this process's handles.
     *
     * @param string $command A fully quoted command line. The direct form does not pass it
     *                        through a shell, so it is a plain executable invocation.
     * @param string $logFile Where stdout and stderr are appended, or `NUL` to discard them.
     *                        A real path selects the `cmd.exe` form, whose pid is cmd's own.
     * @param array<string, string> $env Extra variables layered over the parent's environment.
     * @return Result<int> The pid PowerShell started, which is the child's for a `NUL` log
     *                     and cmd's otherwise. See the class docblock.
     */
    public static function spawn(string $command, string $logFile, array $env = []): Result
    {
        // The values are single-quote-safe literals, and the names interpolate into the
        // script unquoted as `$env:<name> = ...`, so a hostile name is PowerShell rather
        // than data. Every current caller uses compile-time constants, and this guard is for
        // a caller that forwards names out of config, which is how file metadata reached
        // /bin/sh once before.
        foreach (array_keys($env) as $name) {
            if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $name) !== 1) {
                return Result::invalidArgumentFailure(
                    'Refusing to forward an environment variable whose name '
                    . 'would be interpreted as PowerShell: ' . LogText::name($name),
                    LogLevel::Error,
                )->withCategory(LogCategory::forClass(self::class));
            }
        }

        $script = self::buildScript($command, $logFile, $env);

        $scriptPath = self::writeScript($script);
        if ($scriptPath === null) {
            return Result::commandFailure(
                'Could not write the spawn script under '
                . AppDataRoot::runtimeDir() . ' or ' . sys_get_temp_dir(),
            )->withCategory(LogCategory::forClass(self::class));
        }

        [$output, $exitCode] = self::runPowerShell($scriptPath);
        @unlink($scriptPath);

        return self::readPid($output, $exitCode, $command);
    }

    /**
     * Runs the spawn script and answers the lines PowerShell wrote and its exit code.
     *
     * PowerShell starts without a shell, because `exec()` runs its command through `cmd.exe`,
     * which expands a `%NAME%` in the script's path, and the script lies under the data root,
     * whose name a person chooses. PowerShell's errors join its output, so a spawn that failed
     * says why.
     *
     * @return array{0: list<string>, 1: int}
     */
    private static function runPowerShell(string $scriptPath): array
    {
        $pipes = [];
        $process = @proc_open(
            ['powershell.exe', '-NoProfile', '-NonInteractive', '-ExecutionPolicy', 'Bypass', '-File', $scriptPath],
            [0 => ['file', 'NUL', 'r'], 1 => ['pipe', 'w'], 2 => ['redirect', 1]],
            $pipes,
            null,
            null,
            ['bypass_shell' => true],
        );
        if (!is_resource($process)) {
            return [['PowerShell could not be started.'], 1];
        }
        $written = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        $exitCode = proc_close($process);
        $lines = preg_split('/\R/', trim($written === false ? '' : $written), -1, PREG_SPLIT_NO_EMPTY);

        return [$lines === false ? [] : $lines, $exitCode];
    }

    /**
     * The PowerShell program.
     *
     * It is public so its text can be asserted without starting a process. The branch
     * selection and the environment forwarding are the two things that break without an
     * error, and neither is observable from a spawn's Result.
     *
     * @param array<string, string> $env
     */
    public static function buildScript(string $command, string $logFile, array $env = []): string
    {
        $script = "\$ErrorActionPreference = 'Stop'\n";

        // Set on PowerShell itself, because ShellExecuteEx passes a NULL environment block
        // and the child inherits PowerShell's. It is the only hand-off route that survives
        // the boundary, and the WMI row in the class docblock says what happens without
        // it.
        foreach ($env as $name => $value) {
            $script .= '$env:' . $name . ' = ' . self::quote($value) . "\n";
        }

        // A real log file means cmd.exe captures the output on the far side of the boundary,
        // and NUL means there is nothing to capture, so the child starts directly and keeps
        // its pid. cmd.exe reads its command line once more, where it expands `%NAME%` and
        // drops a `^`, so the program, its arguments, the log path, and the path of the
        // child's own output travel in four variables, which cmd.exe expands with `!NAME!`
        // only after it has read the line. What such a variable holds is used as it is,
        // whatever characters a folder name has.
        if ($logFile !== 'NUL') {
            [$program, $programArguments] = self::splitCommandLine($command);
            $script .= '$env:' . self::EXECUTABLE_VARIABLE . ' = ' . self::quote($program) . "\n"
                . '$env:' . self::ARGUMENTS_VARIABLE . ' = ' . self::quote($programArguments) . "\n"
                . '$env:' . self::LOG_VARIABLE . ' = ' . self::quote($logFile) . "\n"
                . '$env:' . self::OUTPUT_VARIABLE . ' = ' . self::quote(self::outputFileFor($logFile)) . "\n";
        }
        [$filePath, $arguments] = $logFile === 'NUL'
            ? self::splitCommandLine($command)
            : ['cmd.exe', self::cmdArguments()];

        // Omitted rather than passed empty for an argument-less command. -ArgumentList
        // carries [ValidateNotNullOrEmpty], so `-ArgumentList ''` throws, measured on
        // PowerShell 5.1, and a spawn that works on the direct path would fail only under
        // the hop.
        $argumentList = $arguments === '' ? '' : ' -ArgumentList ' . self::quote($arguments);

        $script .= "try {\n"
            . '    $p = Start-Process -FilePath ' . self::quote($filePath)
            . $argumentList
            . " -WindowStyle Hidden -PassThru\n"
            . '    Write-Output (' . self::quote(self::PID_PREFIX) . " + \$p.Id)\n"
            . "} catch {\n"
            . "    Write-Output ('ERR:' + \$_.Exception.Message)\n"
            . "    exit 1\n"
            . "}\n";

        return $script;
    }

    /**
     * The command line of the `cmd.exe` of the log form.
     *
     * The child writes to a file of its own, and `cmd.exe` appends that file to the log and
     * deletes it once the child ends. A `cmd.exe` that opens a file refuses every other
     * writer for as long as it holds it, so while a `cmd.exe` held the log for its child's
     * whole run, a second child that shares the log, such as the webhook job of a second
     * app that Setup starts at the same moment, never started. Holding the log only
     * while it appends, the `cmd.exe` of each child gets the log in turn, and one that finds
     * it held tries again a second later, {@see APPEND_TRIES} times. `type` copies the bytes
     * as they are, and `exit` ends `cmd.exe` once the append has worked.
     */
    private static function cmdArguments(): string
    {
        $program = '!' . self::EXECUTABLE_VARIABLE . '!';
        $arguments = '!' . self::ARGUMENTS_VARIABLE . '!';
        $log = '!' . self::LOG_VARIABLE . '!';
        $output = '!' . self::OUTPUT_VARIABLE . '!';

        return '/v:on /c ""' . $program . '" ' . $arguments . ' > "' . $output . '" 2>&1'
            . ' & for /l %i in (1,1,' . self::APPEND_TRIES . ') do @('
            . 'type "' . $output . '" >> "' . $log . '" 2>nul && (del "' . $output . '" & exit)'
            . ' & ping -n 2 127.0.0.1 >nul)"';
    }

    /**
     * The file of one child's own output, beside its log, under a name no other spawn
     * shares, so two children that share a log never write the same file.
     *
     * Its path has backslashes only, because `type` and `del` read a forward slash as the
     * start of a switch, while a redirect, the only use of the log path, takes either.
     */
    public static function outputFileFor(string $logFile): string
    {
        return str_replace('/', '\\', $logFile) . AppDataRoot::name(AppDataRoot::SPAWN_OUTPUT_SUFFIX, bin2hex(random_bytes(8)));
    }

    /**
     * Writes the generated `.ps1` for the moment it needs to exist, and returns null when
     * nowhere worked.
     *
     * It tries the data root before the machine-wide temp directory, because the script
     * carries the forwarded environment inline and that includes `MERCURE_JWT` and
     * `MERCURE_PUBLISHER_JWT_KEY`. Under the data root those values sit beside the config
     * and databases that already hold them, and in `C:\Windows\Temp` every account on the
     * box could read them. The file is deleted as soon as PowerShell exits, and a short
     * exposure is still an exposure.
     *
     * The temp directory stays as the fallback, for a runtime directory that cannot be
     * created or written, because a spawn that works beats a spawn that refuses on a
     * directory permission.
     */
    private static function writeScript(string $script): ?string
    {
        $runtimeDir = AppDataRoot::runtimeDir();
        if (!is_dir($runtimeDir)) {
            @mkdir($runtimeDir, 0775, true);
        }

        foreach (array_unique([$runtimeDir, sys_get_temp_dir()]) as $directory) {
            $scriptPath = $directory . DIRECTORY_SEPARATOR
                . AppDataRoot::name(AppDataRoot::DETACHED_SPAWN_SCRIPT, bin2hex(random_bytes(8)));
            if (@file_put_contents($scriptPath, self::UTF8_MARK . $script) !== false) {
                return $scriptPath;
            }
        }

        return null;
    }

    /**
     * Splits a pre-quoted command line into the executable and the rest.
     *
     * `Start-Process` takes those separately and will not re-split a combined string. Only
     * the leading token is parsed: a Windows path cannot contain `"`, so a quoted executable
     * ends at the next quote and an unquoted one at the first space. Everything after it is
     * handed on untouched, quoted as the caller built it.
     *
     * @return array{0: string, 1: string}
     */
    public static function splitCommandLine(string $command): array
    {
        $command = ltrim($command);

        if (str_starts_with($command, '"')) {
            $end = strpos($command, '"', 1);
            if ($end !== false) {
                return [substr($command, 1, $end - 1), ltrim(substr($command, $end + 1))];
            }
        }

        $space = strpos($command, ' ');
        if ($space === false) {
            return [$command, ''];
        }

        return [substr($command, 0, $space), ltrim(substr($command, $space + 1))];
    }

    /**
     * A PowerShell single-quoted literal, which {@see PowerShellLiteral} writes.
     *
     * Single quotes suppress every expansion PowerShell would otherwise apply, including
     * `$`, a backtick and `@(`, which matters because these command lines carry media
     * file names.
     */
    private static function quote(string $value): string
    {
        return PowerShellLiteral::quote($value);
    }

    /**
     * @param list<string> $output
     * @return Result<int>
     */
    private static function readPid(array $output, int $exitCode, string $command): Result
    {
        foreach ($output as $line) {
            $line = trim($line);
            if (str_starts_with($line, self::PID_PREFIX)) {
                $pid = (int) substr($line, strlen(self::PID_PREFIX));
                if ($pid > 0) {
                    return Result::successWithInt(
                        $pid,
                        'Spawned detached process without handle inheritance (pid=' . $pid . ').',
                        LogLevel::Debug,
                    )->withCategory(LogCategory::forClass(self::class));
                }
            }
        }

        return Result::commandFailure(
            'Could not spawn detached process (exit=' . $exitCode . '): ' . CommandRedactor::redact($command)
            . ($output === [] ? '' : '. ' . implode(' ', array_map(trim(...), $output))),
        )->withCategory(LogCategory::forClass(self::class));
    }
}
