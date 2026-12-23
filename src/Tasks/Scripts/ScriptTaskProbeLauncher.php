<?php

declare(strict_types=1);

namespace App\Tasks\Scripts;

use App\Config\AppDataRoot;
use App\Core\Logging\ConsoleOutput;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Platform\HostPlatform;
use App\Core\Process\DetachedProcess;
use App\Core\Process\PhpCliCommand;
use App\Core\Process\ProcessSwitch;
use App\Core\Process\ProgramReplacement;
use App\Core\Utils\ProcessUtils;

/**
 * Starts `bin/script-task-probe.php`, over the files without an answer or over every file, as a
 * detached process, so no request and no runner pass waits on a check.
 *
 * Settings → Script Tasks calls it when it opens on a file with no answer and from Check
 * Again, and {@see ScriptTaskWatchDuty} calls it when the folder changes. A start while a
 * check runs leaves its request for that check, because {@see ScriptTaskProbeRun} takes a lock
 * and checks again before it lets go. While {@see ScriptTaskMasterSwitch} is off it starts
 * nothing. It is non-final so a test stubs {@see start()}.
 */
class ScriptTaskProbeLauncher
{
    public const string SCRIPT_NAME = 'script-task-probe';

    /** The probe run's raw stdout, under the runtime directory, capped by the log housekeeping. */
    public const string LOG_FILE = AppDataRoot::SCRIPT_TASK_PROBE_LOG;

    /** The arguments of a check of every file without an answer. A word is no option, so the option check of a CLI boot passes it. */
    public const array UNANSWERED_FILES = ['unanswered'];

    /** The arguments of a check of every file, answered or not. */
    public const array EVERY_FILE = ['every-file'];

    public function __construct(
        private readonly LoggerInterface $logger,
        private readonly ScriptTaskMasterSwitch $masterSwitch,
    ) {}

    /**
     * The arguments after the script's path, for every file or for the files without an
     * answer. `cli_boot()` refuses an option it does not know, so a test holds each here to the
     * registered ones.
     *
     * @return list<string>
     */
    public static function arguments(bool $again): array
    {
        return $again ? self::EVERY_FILE : self::UNANSWERED_FILES;
    }

    /** Whether a check holds the lock now, so a start becomes a request that check answers. */
    public function isRunning(): bool
    {
        return ScriptTaskProbeRun::isRunning(AppDataRoot::runtimeDir());
    }

    /**
     * Starts a check of every file without an answer, or of every file when $again is set.
     *
     * @return Result<null>
     */
    public function start(bool $again = false): Result
    {
        $replacing = (new ProgramReplacement())->refusal();
        if ($replacing !== null) {
            return $replacing->withCategory(LogCategory::forClass(self::class));
        }
        if (ProcessSwitch::Jobs->isOff()) {
            return Result::invalidArgumentFailure(ProcessSwitch::Jobs->refusal(), LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        if (!$this->masterSwitch->isOn()) {
            return Result::noOp(ScriptTaskMasterSwitch::OFF_REQUEST, LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        // Resolved from this checkout by the dirname of this file, never from the working
        // directory, so a detached child never runs another tree's code.
        $scriptPath = dirname(__DIR__, 3) . '/bin/' . self::SCRIPT_NAME . '.php';
        if (!is_file($scriptPath)) {
            return Result::fileNotFoundFailure('The script task check is missing: ' . LogText::path($scriptPath))
                ->withCategory(LogCategory::forClass(self::class));
        }
        $command = PhpCliCommand::shellPrefix() . ' ' . escapeshellarg($scriptPath) . ' ' . implode(' ', self::arguments($again));

        $runtimeDir = AppDataRoot::runtimeDir();
        if (!is_dir($runtimeDir) && !@mkdir($runtimeDir, 0o775, true) && !is_dir($runtimeDir)) {
            return Result::fileSystemFailure('Cannot create the runtime folder: ' . LogText::path($runtimeDir))
                ->withCategory(LogCategory::forClass(self::class));
        }
        $logFile = $runtimeDir . DIRECTORY_SEPARATOR . self::LOG_FILE;

        if (HostPlatform::current()->isWindows()) {
            $spawn = DetachedProcess::spawnWindows($command, $logFile, $this->passthroughEnv());
            if ($spawn->isFailure()) {
                return $spawn;
            }

            return Result::success('Started a check of the script tasks.', LogLevel::Debug)
                ->withCategory(LogCategory::forClass(self::class));
        }

        // Descriptor cleanup on the way out, as every other POSIX spawn in the app does,
        // because this child outlives the request that started it. See
        // ProcessUtils::shellWithFdCleanup().
        $spawn = DetachedProcess::spawnPosix(ProcessUtils::detachedShellCommand($command, $logFile), $this->passthroughEnv());
        if ($spawn->isFailure()) {
            return $spawn;
        }
        $this->logger->debug('Script task check started (pid=' . $spawn->getValue() . ').', LogCategory::forClass(self::class));

        return Result::success('Started a check of the script tasks.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The environment a detached child needs to resolve the same world as its parent.
     *
     * `DetachedLauncherEnvContractTest` holds every launcher to the same list. The MERCURE_*
     * reads are literal so NoMercureEnvAccessRule can see them, and this class is allowlisted
     * there as a subprocess hand-off point.
     *
     * @return array<string, string>
     */
    private function passthroughEnv(): array
    {
        $candidates = [
            'TABULARR_DB_PATH'          => getenv('TABULARR_DB_PATH'),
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
        // The child's stdout is the log file, so its console stream stays off.
        $env[ConsoleOutput::ENV_VAR] = '1';

        return $env;
    }
}
