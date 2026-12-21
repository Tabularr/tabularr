<?php

declare(strict_types=1);

namespace App\Core\Background;

use App\Config\AppDataRoot;
use App\Core\Logging\ConsoleOutput;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Platform\HostPlatform;
use App\Core\Process\CommandLine;
use App\Core\Process\DetachedProcess;
use App\Core\Process\PhpCliCommand;
use App\Core\Process\ServerProcess;
use App\Core\Utils\ProcessUtils;

/**
 * Spawns `bin/background-runner.php` as a detached subprocess, on Windows and POSIX alike.
 *
 * It forwards the database path and the Mercure environment, so the runner and the task
 * workers it later launches resolve the same hub, JWT and database. Both platforms spawn
 * through {@see DetachedProcess}, and this class chooses the log and the environment of each.
 *
 * Spawning is idempotent by lease. When two callers launch at once, one process wins the
 * {@see \App\Core\Process\ProcessLeaseRepository} claim and the other exits, so a race never
 * leaves two live runners.
 */
class BackgroundLauncher
{
    /**
     * The script this launcher runs.
     *
     * One thing depends on this basename. {@see \App\Core\Diagnostics\ProcessRole::fromScript()}
     * matches it to label the process in the memory panel, so a rename here that is not made
     * there turns every runner row into the unlabeled fallback.
     *
     * Two things read like they depend on it and do not:
     *
     *  - the POSIX spawn's `TASK_SCRIPT_NAME` is the stem `background-runner`, written out
     *    below with no extension, and it names the log rather than the script;
     *  - the Windows sweeps, `Stop-DetachedChildren` in `deploy/run-app.ps1` and
     *    `deploy/windows/stop-install-processes.ps1`, match the `<app root>\bin\` prefix
     *    inside the command line rather than a script name. The image name is
     *    `frankenphp.exe` for the server and for the children it hosts through `php-cli`,
     *    so only the path distinguishes this app's processes from anyone else's.
     */
    public const string SCRIPT_NAME = 'background-runner.php';

    /** The runtime subdirectory holding this process's log. */
    public const string RUNTIME_DIR = AppDataRoot::BACKGROUND_LOGS_FOLDER;

    /**
     * The environment variable carrying the lease token the supervisor already claimed, so
     * the spawned runner adopts that claim instead of racing for a fresh one. See
     * {@see \App\Core\Background\BackgroundSupervisor::launchUnderClaim()}.
     */
    public const string LEASE_TOKEN_ENV = 'BACKGROUND_LEASE_TOKEN';

    public function __construct(
        private readonly LoggerInterface $logger,
    ) {}

    /** The runner's own log, which holds what PHP wrote before Tabularr's log was open. */
    public static function logFile(): string
    {
        return AppDataRoot::runtimeDir() . DIRECTORY_SEPARATOR . self::RUNTIME_DIR . DIRECTORY_SEPARATOR . AppDataRoot::BACKGROUND_RUNNER_LOG;
    }

    /**
     * The arguments after the runner script's path, none today. `cli_boot()` refuses an option
     * it does not know, so a test holds any option here to the registered ones.
     *
     * @return list<string>
     */
    public static function arguments(): array
    {
        return [];
    }

    /**
     * @param string|null $leaseToken Lease token the caller holds, handed to the child so
     *        it can claim the lease under the token that is already fresh in the row.
     * @param ServerProcess|null $server The web server the runner belongs to, handed to the
     *        child so it ends when that server has ended. Null starts a runner of no server.
     * @param bool $replacesALiveRunner Whether a runner that may still hold the log runs, as
     *        after a takeover. See {@see windowsLogFile()}.
     * @return Result<int> The runner's pid, or 0 when the host named none. Under `php -S` on
     *         Windows it is the pid of the `cmd.exe` that runs it, which ends when the runner does.
     */
    public function launch(#[\SensitiveParameter] ?string $leaseToken = null, ?ServerProcess $server = null, bool $replacesALiveRunner = false): Result
    {
        $scriptPath = dirname(__DIR__, 3) . '/bin/' . self::SCRIPT_NAME;
        if (!is_file($scriptPath)) {
            return Result::fileNotFoundFailure('Background runner script not found: ' . LogText::path($scriptPath))->withCategory(LogCategory::forClass(self::class));
        }

        // PHP_BINARY is the host binary under FrankenPHP, and `-f` is not a form its
        // php-cli subcommand accepts. See PhpCliCommand.
        $phpPrefix = PhpCliCommand::prefix();
        $phpBinary = $phpPrefix[0];
        $command = CommandLine::fromPrefix($phpPrefix)->with($scriptPath, ...self::arguments())->render();

        $env = $this->spawnEnv($leaseToken, $server);
        if (HostPlatform::current()->isWindows()) {
            return $this->launchWindows($command, $env, $replacesALiveRunner);
        }

        return $this->launchPosix($command, $scriptPath, $phpBinary, $env);
    }

    /**
     * @param array<string, string> $env
     * @return Result<int>
     */
    private function launchWindows(string $command, #[\SensitiveParameter] array $env, bool $replacesALiveRunner): Result
    {
        $runtimeDir = AppDataRoot::runtimeDir() . DIRECTORY_SEPARATOR . self::RUNTIME_DIR;
        if (!is_dir($runtimeDir) && !@mkdir($runtimeDir, 0775, true) && !is_dir($runtimeDir)) {
            return Result::fileSystemFailure('Failed to create runtime folder: ' . LogText::path($runtimeDir))->withCategory(LogCategory::forClass(self::class));
        }

        $logFile = self::windowsLogFile(
            self::logFile(),
            $replacesALiveRunner,
            static function (string $path): bool {
                $handle = @fopen($path, 'ab');
                if (!is_resource($handle)) {
                    return false;
                }
                fclose($handle);

                return true;
            },
        );

        $this->logger->debug('Spawning background runner (windows detached, log=' . LogText::path($logFile) . ').', LogCategory::forClass(self::class));

        // DetachedProcess rather than exec() over 'cmd /C start "" /B ...', which does not
        // detach. That form returns only when the grandchild exits, and this process never
        // does, so the web server's first boot against a fresh database never completes.
        $spawn = DetachedProcess::spawnWindowsReturningPid($command, $logFile, $env);
        if ($spawn->isFailure()) {
            return $spawn;
        }

        return Result::successWithInt($spawn->getValue(), 'Background runner started.', LogLevel::Info)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Where a Windows runner's output goes: its log, or `NUL` when another runner may hold it.
     *
     * Windows refuses a second writer whenever `cmd.exe` holds the log, and `cmd.exe` refuses
     * to open a log any process holds. Measured on Windows 11 on 2026-11-12: two PHP writers
     * share a log, and every pairing with `cmd.exe` is refused. `php -S` spawns through
     * `cmd.exe`, as {@see \App\Core\Process\NonInheritingSpawn} says, whose child writes a file
     * of its own that the `cmd.exe` appends to the log only when the child ends, so a launch
     * beside a live runner starts. A takeover still writes to `NUL`, because the replaced
     * runner may hold the log by another path, and so does a launch that cannot open the log.
     * The runner's lines still reach `app.log` through the logger, and its next launch writes
     * the log again.
     *
     * @param \Closure(string): bool $canAppend
     */
    public static function windowsLogFile(string $logFile, bool $replacesALiveRunner, \Closure $canAppend): string
    {
        return $replacesALiveRunner || !$canAppend($logFile) ? 'NUL' : $logFile;
    }

    /**
     * @param array<string, string> $env
     * @return Result<int>
     */
    private function launchPosix(string $command, string $scriptPath, string $phpBinary, #[\SensitiveParameter] array $env): Result
    {
        $runtimeDir = AppDataRoot::runtimeDir() . '/' . self::RUNTIME_DIR;
        if (!is_dir($runtimeDir) && !@mkdir($runtimeDir, 0775, true) && !is_dir($runtimeDir)) {
            return Result::fileSystemFailure('Failed to create runtime folder: ' . LogText::path($runtimeDir))->withCategory(LogCategory::forClass(self::class));
        }
        $logFile = self::logFile();

        // Descriptor cleanup, `exec`, redirection, and pid capture live in
        // ProcessUtils::detachedShellCommand(). A copy of the cleanup loop run under /bin/sh,
        // which is dash on Debian, exits the shell before the runner starts.
        $fullCommand = ProcessUtils::detachedShellCommand($command, $logFile);

        $this->logger->debug('Spawning background runner: script=' . LogText::path($scriptPath) . ' php=' . $phpBinary . ' log=' . LogText::path($logFile), LogCategory::forClass(self::class));
        $spawn = DetachedProcess::spawnPosix($fullCommand, ['TASK_SCRIPT_NAME' => 'background-runner'] + $env);
        if ($spawn->isFailure()) {
            return $spawn;
        }
        $this->logger->debug('Background runner spawned: pid=' . $spawn->getValue(), LogCategory::forClass(self::class));

        return Result::successWithInt($spawn->getValue(), 'Background runner started.', LogLevel::Info)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * {@see passthroughEnv()} plus the lease token and the server, when the caller has them
     * to hand over.
     *
     * @return array<string, string>
     */
    private function spawnEnv(#[\SensitiveParameter] ?string $leaseToken, ?ServerProcess $server): array
    {
        $env = $this->passthroughEnv();
        if ($leaseToken !== null && $leaseToken !== '') {
            $env[self::LEASE_TOKEN_ENV] = $leaseToken;
        }
        if ($server !== null) {
            $env = [...$env, ...$server->environment()];
        }

        return $env;
    }

    /**
     * The environment variables forwarded to the detached runner, so it and the task
     * workers it launches resolve the same database and Mercure hub. Only a non-empty value
     * is forwarded.
     *
     * The MERCURE_* reads are literal rather than looped over a variable, so
     * NoMercureEnvAccessRule can see them. This class is allowlisted on that rule as a
     * subprocess hand-off point, like TaskWorkerLauncher.
     *
     * @return array<string, string>
     */
    private function passthroughEnv(): array
    {
        $candidates = [
            'TABULARR_DB_PATH'     => getenv('TABULARR_DB_PATH'),
            // The data root. A detached child with an empty environment would resolve a
            // different root than its parent.
            AppDataRoot::ENV_VAR        => getenv(AppDataRoot::ENV_VAR),
            'MERCURE_HUB_URL'           => getenv('MERCURE_HUB_URL'),
            'MERCURE_JWT'               => getenv('MERCURE_JWT'),
            'MERCURE_PUBLISHER_JWT_KEY' => getenv('MERCURE_PUBLISHER_JWT_KEY'),
        ];

        $env = [];
        foreach ($candidates as $name => $raw) {
            $value = trim((string) $raw);
            if ($value !== '') {
                $env[$name] = $value;
            }
        }

        // Not a passthrough. Silencing is a property of how this child is started rather
        // than of how the parent was started, and a worker spawned from an interactive
        // `bin/run.php` is still silent because its stdout is a log file either way.
        $env[ConsoleOutput::ENV_VAR] = '1';

        return $env;
    }
}
