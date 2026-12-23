<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Extraction\EmbeddedText;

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
use App\Core\Process\ProgramReplacement;
use App\Core\Utils\ProcessUtils;

/**
 * Queues an extraction and starts a reserved worker when the pool has room.
 * The worker receives its slot number and drains queued request.json entries.
 * It is non-final so cache tests can replace the spawn.
 */
class EmbeddedTextExtractionLauncher
{
    public const string LOG_FILE = AppDataRoot::EMBEDDED_TEXT_LOG;

    public function __construct(
        private readonly LoggerInterface $logger,
        private readonly EmbeddedTextExtractionQueue $queue,
    ) {}

    /** The worker script this launcher starts, resolved from this checkout. */
    public function scriptPath(): string
    {
        return dirname(__DIR__, 5) . '/bin/embedded-text-extract.php';
    }

    /**
     * The arguments after the script's path, the queue slot the worker drains. `cli_boot()`
     * refuses an option it does not know, so a test holds any option here to the registered ones.
     *
     * @return list<string>
     */
    public static function arguments(int $slot): array
    {
        return [(string) $slot];
    }

    /**
     * Queues the video's extraction and starts a worker when the pool has room. A background
     * request, one Read New Subtitles made, waits while a library scan runs, which
     * {@see EmbeddedTextExtractionQueue} explains.
     *
     * @return Result<null>
     */
    public function launch(EmbeddedTextKey $key, bool $background = false): Result
    {
        $replacing = (new ProgramReplacement())->refusal();
        if ($replacing !== null) {
            return $replacing->withCategory(LogCategory::forClass(self::class));
        }
        $scriptPath = $this->scriptPath();
        if (!is_file($scriptPath)) {
            return Result::fileNotFoundFailure('Extraction script not found: ' . LogText::path($scriptPath))->withCategory(LogCategory::forClass(self::class));
        }

        $queued = $this->queue->enqueue($key, $background);
        if ($queued->isFailure()) {
            return $queued;
        }
        $slot = $queued->getValue();
        if ($slot === null) {
            return Result::success('Extraction queued for ' . LogText::name($key->directoryName()), LogLevel::Debug);
        }

        // Resolved from this checkout rather than from PHP_BINARY, which under FrankenPHP is
        // the host binary. PhpCliCommand says why.
        $command = CommandLine::fromPrefix(PhpCliCommand::prefix())
            ->with($scriptPath, ...self::arguments($slot))
            ->render();

        $runtimeDir = AppDataRoot::runtimeDir();
        if (!is_dir($runtimeDir) && !@mkdir($runtimeDir, 0o775, true) && !is_dir($runtimeDir)) {
            $this->queue->cancelStart($key, $slot);
            return Result::fileSystemFailure('Cannot create runtime folder: ' . LogText::path($runtimeDir))->withCategory(LogCategory::forClass(self::class));
        }
        $logFile = $runtimeDir . DIRECTORY_SEPARATOR . self::LOG_FILE;

        $this->logger->debug('Starting embedded text extraction for ' . LogText::name($key->directoryName()), LogCategory::forClass(self::class));

        if (HostPlatform::current()->isWindows()) {
            $spawn = DetachedProcess::spawnWindows($command, $logFile, $this->passthroughEnv());
            if ($spawn->isFailure()) {
                $this->queue->cancelStart($key, $slot);
            }

            return $spawn->isFailure()
                ? $spawn
                : Result::success('Extraction started for ' . LogText::name($key->directoryName()), LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        // The child outlives the request, so it must inherit none of the request's
        // descriptors. ProcessUtils::shellWithFdCleanup() closes them.
        $spawn = DetachedProcess::spawnPosix(ProcessUtils::detachedShellCommand($command, $logFile), $this->passthroughEnv());
        $pid = $spawn->isSuccess() ? $spawn->getValue() : 0;
        if ($pid < 1) {
            $this->queue->cancelStart($key, $slot);
            return Result::commandFailure('The subtitle worker could not start.');
        }

        return Result::success('Extraction started for ' . LogText::name($key->directoryName()) . ' (pid=' . $pid . ').', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The environment a detached child needs to resolve the same data root, database and
     * hub as its parent.
     *
     * `DetachedLauncherEnvContractTest` holds every launcher to this list. The names are
     * literal so `NoMercureEnvAccessRule` can see them, and this class is allowlisted there
     * as a hand-off point.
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

        // The child's stdout is the log file, so console output is silenced there.
        $env[ConsoleOutput::ENV_VAR] = '1';

        return $env;
    }
}
