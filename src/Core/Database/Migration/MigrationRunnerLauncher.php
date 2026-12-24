<?php

declare(strict_types=1);

namespace App\Core\Database\Migration;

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
use App\Core\Process\ProcessIdentity;
use App\Core\Process\ServerProcess;
use App\Core\Utils\ProcessUtils;

/**
 * Starts `bin/migrate.php` as a detached process, so the web tier serves a progress page rather
 * than blocking on the migration.
 *
 * A migration that runs inside boot runs, in FrankenPHP worker mode, before
 * `frankenphp_handle_request()`, so the process is not accepting connections yet and a browser
 * gets a hang or a refused connection with no way to learn why. A long migration is also exposed
 * there to the worker-startup grace kill that `Bootstrap` documents as the reason the music
 * catch-up sweeps moved out of boot. Under `php -S` the first request hangs instead. Either way
 * the one thing the user cannot get is an explanation.
 *
 * It is idempotent by lock rather than by bookkeeping. Every gated request may call this, and
 * only one runner can exist, because `bin/migrate.php` takes {@see MigrationLock} on startup and
 * exits when it loses. The {@see MigrationLock::isHeldByAnother()} check here is an optimization
 * over that rather than the guarantee, because it keeps a page polling every two seconds from
 * spawning a process per poll while still re-spawning when the runner died without finishing.
 * {@see MigrationRunnerStartClaim} covers the moment between a spawn and the runner taking the
 * lock, when the worker boots and the first requests of one start would each spawn a runner.
 *
 * It is non-final so {@see \Tests\Unit\Core\Database\Migration\MigrationCoordinatorTest} can stub
 * {@see ensureRunning()}, the one method whose real behavior is spawning a process, which no unit
 * test should do.
 */
class MigrationRunnerLauncher
{
    public function __construct(
        private readonly LoggerInterface $logger,
        private readonly MigrationLock   $lock,
        private readonly MigrationRunnerStartClaim $startClaim,
    ) {}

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

    /** @return Result<null> */
    public function ensureRunning(): Result
    {
        if ($this->lock->isHeldByAnother()) {
            return Result::success('A migration runner is already active.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        $now = time();
        $sinceStart = $this->startClaim->claim($now);
        if ($sinceStart !== null) {
            return Result::success(sprintf(
                'A migration runner was started %d s ago and has not taken the migration lock yet.',
                $sinceStart,
            ), LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        $scriptPath = dirname(__DIR__, 4) . '/bin/migrate.php';
        if (!is_file($scriptPath)) {
            return Result::fileNotFoundFailure('Runner script not found: ' . LogText::path($scriptPath))->withCategory(LogCategory::forClass(self::class));
        }

        // Resolved from this checkout, by the dirname of this file, never from a configured
        // path or the current working directory. A detached child started from the wrong tree
        // runs stale code, which has happened here with the scheduler, and a migration is the
        // worst place to repeat it.
        //
        // It uses PhpCliCommand rather than PHP_BINARY, because under FrankenPHP the latter is
        // the host binary rather than an interpreter.
        $command = implode(' ', [PhpCliCommand::shellPrefix(), ...array_map(escapeshellarg(...), [$scriptPath, ...self::arguments()])]);

        $runtimeDir = AppDataRoot::runtimeDir();
        if (!is_dir($runtimeDir) && !@mkdir($runtimeDir, 0o775, true) && !is_dir($runtimeDir)) {
            return Result::fileSystemFailure('Cannot create runtime directory: ' . LogText::path($runtimeDir))->withCategory(LogCategory::forClass(self::class));
        }
        $logFile = $runtimeDir . DIRECTORY_SEPARATOR . AppDataRoot::MIGRATE_LOG;

        $this->logger->info('Starting the database migration runner.', LogCategory::forClass(self::class));

        if (HostPlatform::current()->isWindows()) {
            return $this->started($now, DetachedProcess::spawnWindowsReturningPid($command, $logFile, $this->passthroughEnv()));
        }

        // Descriptor cleanup on the way out, as every other POSIX spawn in the app does,
        // because this child outlives the request that started it and holds anything it inherits
        // for its whole run. See ProcessUtils::shellWithFdCleanup().
        return $this->started($now, DetachedProcess::spawnPosix(ProcessUtils::detachedShellCommand($command, $logFile), $this->passthroughEnv()));
    }

    /**
     * Names the started runner in the claim made at `$claimedAt`, so a start that follows a kill of it
     * goes on at once.
     *
     * @param Result<int> $spawn The runner's pid, 0 when it is not known.
     * @return Result<null>
     */
    private function started(int $claimedAt, Result $spawn): Result
    {
        if ($spawn->isFailure()) {
            return Result::commandFailure($spawn->getMessage())->withCategory(LogCategory::forClass(self::class));
        }
        $this->startClaim->startedAs($claimedAt, ProcessIdentity::of($spawn->getValue()));

        return Result::success('Migration runner started (pid=' . $spawn->getValue() . ').', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The full environment a detached child needs to resolve the same world as its parent.
     *
     * The first two decide which database it migrates, and getting them wrong does not fail
     * loudly. It migrates a different and probably empty library while the app waits for one
     * that never changes.
     *
     * The MERCURE_* set is here because `bin/migrate.php` boots the whole container, and
     * anything the container resolves has to resolve the same way it does in the parent. A
     * detached child starts with an empty environment, so a variable not listed here is one the
     * child defaults with no symptom. `DetachedLauncherEnvContractTest` holds every launcher to
     * the same list for that reason, because a per-launcher judgment about which variables matter
     * is how one of them ends up wrong.
     *
     * They are read literally rather than in a loop over a variable so NoMercureEnvAccessRule can
     * see them. This class is allowlisted there as a subprocess hand-off point, as
     * BackgroundLauncher and TaskWorkerLauncher are.
     *
     * @return array<string, string>
     */
    private function passthroughEnv(): array
    {
        $candidates = [
            'TABULARR_DB_PATH'     => getenv('TABULARR_DB_PATH'),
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

        // It is not a passthrough, because silencing is a property of how this child is started
        // rather than of how its parent was started. A worker spawned from an interactive
        // `bin/run.php` is still silent, because its stdout is a log file either way.
        $env[ConsoleOutput::ENV_VAR] = '1';

        // The runner starts the background runner once it has migrated, and that runner
        // belongs to this server.
        return [...$env, ...(ServerProcess::current()?->environment() ?? [])];
    }
}
