<?php

declare(strict_types=1);

namespace App\Backup\Recovery;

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
use App\Core\Process\ProgramReplacement;
use App\Core\Process\ServerProcess;
use App\Core\Utils\ProcessUtils;

/**
 * Starts `bin/restore-in-background.php` as a detached process for a restore a gate page
 * confirmed, so the page shows the restore's progress at once, and closing it does not stop the
 * restore.
 *
 * The page claims the restore in {@see BackgroundRestore} before it calls this, so two presses
 * of Restore Backup start one process. It is non-final so a test of a gate can stub
 * {@see start()}, the one method whose real behavior is spawning a process.
 */
class BackgroundRestoreLauncher
{
    /** The process's output, in the runtime directory, for a restore that fails before it can log. */
    public const string LOG_FILE_NAME = AppDataRoot::BACKGROUND_RESTORE_LOG;

    public function __construct(private readonly LoggerInterface $logger) {}

    /**
     * The arguments after the script's path, which the script reads and removes before it boots.
     *
     * @return list<string>
     */
    public static function arguments(BackgroundRestoreKind $kind, string $backup): array
    {
        return ['--kind=' . $kind->value, '--backup=' . $backup];
    }

    /** @return Result<null> */
    public function start(BackgroundRestoreKind $kind, string $backup): Result
    {
        $replacing = (new ProgramReplacement())->refusal();
        if ($replacing !== null) {
            return $replacing->withCategory(LogCategory::forClass(self::class));
        }
        $scriptPath = dirname(__DIR__, 3) . '/bin/restore-in-background.php';
        if (!is_file($scriptPath)) {
            return Result::fileNotFoundFailure('The restore script was not found: ' . LogText::path($scriptPath))->withCategory(LogCategory::forClass(self::class));
        }
        // Resolved from this checkout by the folder of this file, and run through PhpCliCommand,
        // because under FrankenPHP PHP_BINARY is the server rather than an interpreter.
        $command = implode(' ', [PhpCliCommand::shellPrefix(), ...array_map(escapeshellarg(...), [$scriptPath, ...self::arguments($kind, $backup)])]);
        $runtimeDir = AppDataRoot::runtimeDir();
        if (!is_dir($runtimeDir) && !@mkdir($runtimeDir, 0o775, true) && !is_dir($runtimeDir)) {
            return Result::fileSystemFailure('Cannot create the runtime folder: ' . LogText::path($runtimeDir))->withCategory(LogCategory::forClass(self::class));
        }
        $logFile = $runtimeDir . DIRECTORY_SEPARATOR . self::LOG_FILE_NAME;
        $this->logger->info('Starting the restore of ' . LogText::name($backup) . ' in the background.', LogCategory::forClass(self::class));
        if (HostPlatform::current()->isWindows()) {
            return DetachedProcess::spawnWindows($command, $logFile, $this->passthroughEnv());
        }
        // Descriptor cleanup on the way out, because the child outlives the request that started it.
        $spawn = DetachedProcess::spawnPosix(ProcessUtils::detachedShellCommand($command, $logFile), $this->passthroughEnv());
        if ($spawn->isFailure()) {
            return $spawn;
        }

        return Result::success('Restore process started (pid=' . $spawn->getValue() . ').', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The environment the detached child needs to resolve the same data root and hub as this
     * process, which `DetachedLauncherEnvContractTest` holds every launcher to.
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
        $env[ConsoleOutput::ENV_VAR] = '1';

        return [...$env, ...(ServerProcess::current()?->environment() ?? [])];
    }
}
