<?php

declare(strict_types=1);

namespace App\Tasks\Execution;

use App\Config\AppDataRoot;
use App\Core\Logging\ConsoleOutput;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Platform\HostPlatform;
use App\Core\Process\CommandLine;
use App\Core\Process\CommandRedactor;
use App\Core\Process\DetachedProcess;
use App\Core\Process\NonInheritingSpawn;
use App\Core\Process\PhpCliCommand;
use App\Core\Utils\MonotonicClock;
use App\Core\Utils\ProcessUtils;

class TaskWorkerLauncher
{
    /**
     * The worker's script name without its extension, which names its process log and tags
     * its lines in `app.log` and on the Events page. Both platforms pass it as
     * `TASK_SCRIPT_NAME`, so neither depends on how `frankenphp php-cli` reports argv.
     */
    public const string SCRIPT_NAME = 'task-worker';

    public function __construct(
        private readonly MonotonicClock $monotonicClock,
        private readonly LoggerInterface $logger,
    ) {}

    /**
     * The arguments after the worker script's path. `cli_boot()` refuses an option it does not
     * know, so a test holds every option here to the registered ones.
     *
     * @return list<string>
     */
    public static function arguments(int $jobId): array
    {
        return [(string) $jobId];
    }

    /** @return Result<int> */
    public function launch(int $jobId): Result
    {
        $workerScript = dirname(__DIR__, 3) . '/bin/' . self::SCRIPT_NAME . '.php';
        if (!is_file($workerScript)) {
            return Result::fileNotFoundFailure('Worker script not found: ' . $workerScript)->withCategory(LogCategory::forClass(self::class));
        }

        // Not PHP_BINARY: under FrankenPHP that is the host binary, whose argument parser is
        // Caddy's. On Windows this exact command line produced
        // `Error: unknown command "26011" for "frankenphp"` in the child's bootstrap log
        // while the launcher reported a successful spawn and the job sat at `starting`.
        // PhpCliCommand answers what runs a PHP script here, for every host.
        //
        // Positional rather than `-f`: `frankenphp php-cli` rejects `-f` with "Failed to
        // open stream", and `php <script> <args>` is the form both accept.
        $phpPrefix = PhpCliCommand::prefix();
        $phpBinary = $phpPrefix[0];
        $command = CommandLine::fromPrefix($phpPrefix)
            ->with($workerScript, ...self::arguments($jobId))
            ->render();

        if (HostPlatform::current()->isWindows()) {
            $runtimeDir = WorkerBootstrapLog::windowsDirectory();
            if (!is_dir($runtimeDir) && !@mkdir($runtimeDir, 0775, true) && !is_dir($runtimeDir)) {
                return Result::fileSystemFailure('Failed to create worker runtime folder: ' . LogText::path($runtimeDir))->withCategory(LogCategory::forClass(self::class));
            }

            $logFile = WorkerBootstrapLog::path($jobId);

            // Launch the worker as a detached background process.
            //
            // An exec() over a `cmd /C start "" /B … >> log` command does not return when
            // cmd.exe exits: exec() waits for EOF on the pipe it opened for cmd.exe's
            // stdout, and the detached grandchild inherits that handle. The caller is then
            // held until the worker finishes, so every request that enqueues a job blocks
            // for the whole duration of that job. See DetachedProcess for the measurements
            // and for why file descriptors rather than `< NUL` are the fix.
            $spawn = self::spawnOnWindows($command, $logFile, self::spawnEnv());
            if ($spawn->isFailure()) {
                return $spawn;
            }

            return Result::successWithInt(0, 'Worker launched (windows detached, log=' . LogText::path($logFile) . ').', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        $bootstrapLog = WorkerBootstrapLog::path($jobId);

        // The same descriptor cleanup the background runner gets. A worker is short-lived,
        // so a leaked descriptor here is bounded rather than permanent. An hours-long
        // conversion enqueued from a POST still holds that request's session lock for its
        // whole run, because an unsafe method keeps the lock and the child inherits it. See
        // ProcessUtils::shellWithFdCleanup(). The worker starts in a session of its own, so a
        // stop of the run whose worker launched it never reaches it, which
        // ProcessUtils::ownSessionPrefix() describes.
        $fullCommand = ProcessUtils::detachedShellCommand($command, $bootstrapLog, ownSession: true);

        $this->logger->debug('Spawning worker: job=' . $jobId . ' script=' . $workerScript . ' php=' . $phpBinary . ' log=' . $bootstrapLog, LogCategory::forClass(self::class));
        // The forwarded variables travel in the shell's environment, so the command holds
        // none, and it is still redacted because this line lands in app.log on every spawn.
        $this->logger->debug('Full command: ' . CommandRedactor::redact($fullCommand), LogCategory::forClass(self::class));

        $shellStart = $this->monotonicClock->now();
        $spawn = DetachedProcess::spawnPosix($fullCommand, self::spawnEnv());
        if ($spawn->isFailure()) {
            return $spawn;
        }
        $pid = $spawn->getValue();
        $shellMs = ($this->monotonicClock->now() - $shellStart) * 1000;
        $this->logger->debug('Worker spawned: job=' . $jobId . ' pid=' . $pid . ' shell_exec_ms=' . round($shellMs) . 'ms', LogCategory::forClass(self::class));

        return Result::successWithInt($pid, 'Worker launched.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Starts a worker's command on Windows, detached, with its output appended to `$logFile`, in a
     * process tree of its own.
     *
     * Stop ends the whole process tree of a run's worker, which Windows knows by parent process
     * id, and a task can start another task while it runs. A worker started with `proc_open()`
     * stays a child of the worker that started it, so a stop of the first run also ended the
     * second one's worker, and that run failed with "The task could not start". The start
     * therefore goes through {@see NonInheritingSpawn}, whose PowerShell starts a `cmd.exe` that
     * starts the worker and waits for it, and then exits itself, so the worker's parent is that
     * `cmd.exe` and nothing in the starter's tree. It is the Windows counterpart of the session of its own that
     * {@see ProcessUtils::ownSessionPrefix()} gives a worker on Linux and on a Mac. It costs
     * about 235 ms more for each task start, which was accepted on 2026-11-28. Until
     * PowerShell exits, the new worker is still in the starter's tree, as a worker on Linux is
     * in its starter's session until `setsid` runs.
     *
     * The child also inherits none of the starter's handles, so a worker started from a web
     * request holds no socket or session file of that request.
     *
     * @param array<string, string> $env
     * @return Result<null>
     */
    public static function spawnOnWindows(string $command, string $logFile, array $env): Result
    {
        $spawn = DetachedProcess::spawnWindowsReturningPid($command, $logFile, $env, inheritHandles: false);

        return $spawn->isFailure()
            ? Result::commandFailure($spawn->getMessage())->withCategory(LogCategory::forClass(self::class))
            : Result::success($spawn->getMessage(), LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The environment a detached worker cannot resolve on its own, shared by both platform
     * branches so neither can forget a variable. Only a non-empty value is forwarded.
     *
     * A run's own variables, {@see TaskWorkerService::RUN_ENVIRONMENT}, are set blank. A task
     * can launch another while it runs, and a worker that inherited the running job's
     * `TASK_JOB_ID` would boot as that job's child, its lines in that job's live log and saved
     * log, and the files of a job that has ended made again.
     *
     * The MERCURE_* reads are literal so NoMercureEnvAccessRule can see them.
     *
     * @return array<string, string>
     */
    private static function spawnEnv(): array
    {
        $env = [
            'TASK_SCRIPT_NAME' => self::SCRIPT_NAME,
            // A detached worker's stdout is its bootstrap log rather than a terminal, so the
            // console stream stays off. See ConsoleOutput and WorkerBootstrapLog.
            ConsoleOutput::ENV_VAR => '1',
        ];
        foreach (TaskWorkerService::RUN_ENVIRONMENT as $name) {
            $env[$name] = '';
        }

        $candidates = [
            'TABULARR_DB_PATH' => getenv('TABULARR_DB_PATH'),
            // The data root. Without it a detached worker resolves a different root.
            AppDataRoot::ENV_VAR    => getenv(AppDataRoot::ENV_VAR),
            'MERCURE_HUB_URL'       => getenv('MERCURE_HUB_URL'),
        ];
        foreach ($candidates as $name => $raw) {
            $value = trim((string) $raw);
            if ($value !== '') {
                $env[$name] = $value;
            }
        }

        $mercureJwt = trim((string) getenv('MERCURE_JWT'));
        if ($mercureJwt !== '') {
            $env['MERCURE_JWT'] = $mercureJwt;
            return $env;
        }

        $mercurePublisherKey = trim((string) getenv('MERCURE_PUBLISHER_JWT_KEY'));
        if ($mercurePublisherKey !== '') {
            $env['MERCURE_PUBLISHER_JWT_KEY'] = $mercurePublisherKey;
        }

        return $env;
    }
}
