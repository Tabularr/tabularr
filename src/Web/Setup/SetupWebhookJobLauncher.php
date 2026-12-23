<?php

declare(strict_types=1);

namespace App\Web\Setup;

use App\Config\AppDataRoot;
use App\Core\Logging\ConsoleOutput;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Platform\HostPlatform;
use App\Core\Process\CommandLine;
use App\Core\Process\DetachedProcess;
use App\Core\Process\PhpCliCommand;
use App\Core\Process\ProcessSwitch;
use App\Core\Process\ProgramReplacement;
use App\Core\Utils\ProcessUtils;

/**
 * Starts `bin/setup-webhook-job.php` for one app's step of a run of {@see SetupWebhookJobs}, as a
 * detached process, so the request that saved Setup's Automation step or clicked Update Webhooks
 * answers at once, and an app that answers slowly or never holds only its own job.
 *
 * The command line names the kind, the run, and the step's place in the run, and never a
 * connection, an address, or a token, because the job reads its step from the record. It is
 * non-final so a test runs the step in its own process instead.
 */
class SetupWebhookJobLauncher
{
    public const string SCRIPT_NAME = 'setup-webhook-job';

    /** The jobs' raw stdout, under the runtime directory, capped by the log housekeeping. */
    public const string LOG_FILE = AppDataRoot::SETUP_WEBHOOK_JOB_LOG;

    /**
     * The arguments after the script's path. `cli_boot()` refuses an option it does not know, so a
     * test holds each here to the registered ones, and none of these is an option.
     *
     * @return list<string>
     */
    public static function arguments(SetupWebhookJobKind $kind, string $runId, int $step): array
    {
        return [$kind->value, $runId, (string) $step];
    }

    /**
     * Starts the job of step `$step` of run `$runId`.
     *
     * @return Result<null>
     */
    public function start(SetupWebhookJobKind $kind, string $runId, int $step): Result
    {
        $replacing = (new ProgramReplacement())->refusal();
        if ($replacing !== null) {
            return $replacing->withCategory(LogCategory::forClass(self::class));
        }
        if (ProcessSwitch::Jobs->isOff()) {
            return Result::invalidArgumentFailure(ProcessSwitch::Jobs->refusal(), LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
        }
        // Resolved from this checkout by the dirname of this file, never from the working
        // directory, so a detached child never runs another tree's code.
        $scriptPath = dirname(__DIR__, 3) . '/bin/' . self::SCRIPT_NAME . '.php';
        if (!is_file($scriptPath)) {
            return Result::fileNotFoundFailure('The job that writes a webhook is missing: ' . LogText::path($scriptPath))->withCategory(LogCategory::forClass(self::class));
        }
        $command = CommandLine::fromPrefix(PhpCliCommand::prefix())->with($scriptPath, ...self::arguments($kind, $runId, $step))->render();

        $runtimeDir = AppDataRoot::runtimeDir();
        if (!is_dir($runtimeDir) && !@mkdir($runtimeDir, 0o775, true) && !is_dir($runtimeDir)) {
            return Result::fileSystemFailure('Cannot create the runtime folder: ' . LogText::path($runtimeDir))->withCategory(LogCategory::forClass(self::class));
        }
        $logFile = $runtimeDir . DIRECTORY_SEPARATOR . self::LOG_FILE;

        if (HostPlatform::current()->isWindows()) {
            $spawn = DetachedProcess::spawnWindows($command, $logFile, $this->passthroughEnv());

            return $spawn->isFailure() ? $spawn : Result::success('Started a webhook job.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        // The child outlives the request, so it inherits none of the request's descriptors.
        // ProcessUtils::shellWithFdCleanup() closes them.
        $spawn = DetachedProcess::spawnPosix(ProcessUtils::detachedShellCommand($command, $logFile), $this->passthroughEnv());

        return $spawn->isFailure() ? $spawn : Result::success('Started a webhook job.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The environment a detached child needs to resolve the same data root, database, and hub as
     * its parent.
     *
     * `DetachedLauncherEnvContractTest` holds every launcher to the same list. The MERCURE_* reads
     * are literal so NoMercureEnvAccessRule can see them, and this class is allowlisted there as a
     * subprocess hand-off point.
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
