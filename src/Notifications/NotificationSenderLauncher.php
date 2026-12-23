<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Config\AppDataRoot;
use App\Config\Cli\RunEnvironment;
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
 * Starts `bin/notification-worker.php` as a detached process when no sender runs.
 *
 * A flush calls it after it writes a delivery, and {@see NotificationDispatchDuty} calls it
 * when a retry falls due, so neither ever waits on a receiver. The
 * {@see NotificationSenderLock::isHeldByAnother()} check spares a spawn per flush while a
 * sender runs. A start that races anyway is harmless, because the new sender takes the same
 * lock and exits when it loses.
 *
 * It is non-final so a test stubs {@see startIfIdle()}, whose real behavior is spawning a
 * process, which no unit test should do.
 */
class NotificationSenderLauncher
{
    public const string SCRIPT_NAME = 'notification-worker';

    /** The sender's raw stdout, under the runtime directory, capped by the log housekeeping. */
    public const string LOG_FILE = AppDataRoot::NOTIFICATION_WORKER_LOG;

    public function __construct(
        private readonly NotificationSenderLock $lock,
        private readonly LoggerInterface $logger,
    ) {}

    /**
     * The arguments after the script's path, none today. `cli_boot()` refuses an option it does
     * not know, so a test holds any option here to the registered ones.
     *
     * @return list<string>
     */
    public static function arguments(): array
    {
        return [];
    }

    /**
     * Starts a sender unless one holds the lock, and returns whether it started one.
     *
     * @return Result<bool>
     */
    public function startIfIdle(): Result
    {
        // The deliveries wait in their table, and the background runner of the new version sends them.
        if ((new ProgramReplacement())->isUnderWay()) {
            return Result::successWithBool(false, 'A package replaces the program now, so the notifications wait for the new version.', LogLevel::Debug)
                ->withCategory(LogCategory::forClass(self::class));
        }

        if (ProcessSwitch::Jobs->isOff()) {
            return Result::successWithBool(false, ProcessSwitch::Jobs->refusal(), LogLevel::Debug)
                ->withCategory(LogCategory::forClass(self::class));
        }

        if ($this->lock->isHeldByAnother()) {
            return Result::successWithBool(false, 'A notification sender is already running.', LogLevel::Debug)
                ->withCategory(LogCategory::forClass(self::class));
        }

        // Resolved from this checkout by the dirname of this file, never from the working
        // directory, so a detached child never runs another tree's code.
        $scriptPath = dirname(__DIR__, 2) . '/bin/' . self::SCRIPT_NAME . '.php';
        if (!is_file($scriptPath)) {
            return Result::fileNotFoundFailure('The notification sender script is missing: ' . LogText::path($scriptPath))
                ->withCategory(LogCategory::forClass(self::class));
        }
        $command = implode(' ', [PhpCliCommand::shellPrefix(), ...array_map(escapeshellarg(...), [$scriptPath, ...self::arguments()])]);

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

            return Result::successWithBool(true, 'Notification sender started.', LogLevel::Debug)
                ->withCategory(LogCategory::forClass(self::class));
        }

        // Descriptor cleanup on the way out, as every other POSIX spawn in the app does,
        // because this child outlives the request that started it. See
        // ProcessUtils::shellWithFdCleanup().
        $spawn = DetachedProcess::spawnPosix(ProcessUtils::detachedShellCommand($command, $logFile), $this->passthroughEnv());
        if ($spawn->isFailure()) {
            return $spawn;
        }
        $this->logger->debug('Notification sender started (pid=' . $spawn->getValue() . ').', LogCategory::forClass(self::class));

        return Result::successWithBool(true, 'Notification sender started.', LogLevel::Debug)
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

        // A run can start the sender, which outlives it and is no part of it.
        return $env + RunEnvironment::blank();
    }
}
