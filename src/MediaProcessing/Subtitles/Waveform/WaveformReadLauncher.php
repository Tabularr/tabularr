<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Waveform;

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
use App\Core\Process\ProgramReplacement;
use App\Core\Utils\ProcessUtils;

/**
 * Starts `bin/waveform-read.php` for one audio track of a video, as a detached process, so the
 * request of the page that waits for the waveform answers at once, and the web server answers every
 * other request while FFmpeg reads a film for a minute or more. A web server runs as few workers as
 * the machine has processors, so a read inside a request held one of them for the whole read, and
 * two reads at once held every page of the app until they ended.
 *
 * The command line names the media file and the track, and never the video's path, because the
 * job reads it from {@see WaveformReadRequests}. It is non-final so a test runs the read in its
 * own process instead.
 */
class WaveformReadLauncher
{
    public const string SCRIPT_NAME = 'waveform-read';

    /** The reads' raw stdout, under the runtime directory, capped by the log housekeeping. */
    public const string LOG_FILE = AppDataRoot::WAVEFORM_READ_LOG;

    /**
     * The arguments after the script's path. `cli_boot()` refuses an option it does not know, so a
     * test holds each here to the registered ones, and none of these is an option.
     *
     * @return list<string>
     */
    public static function arguments(int $mediaFileId, int $audioStream): array
    {
        return [(string) $mediaFileId, (string) $audioStream];
    }

    /**
     * Starts the read of this audio track of the media file for the pages that wait for it.
     *
     * @return Result<null>
     */
    public function launch(int $mediaFileId, int $audioStream): Result
    {
        $replacing = (new ProgramReplacement())->refusal();
        if ($replacing !== null) {
            return $replacing->withCategory(LogCategory::forClass(self::class));
        }
        // Resolved from this checkout by the dirname of this file, never from the working
        // directory, so a detached child never runs another tree's code.
        $scriptPath = dirname(__DIR__, 4) . '/bin/' . self::SCRIPT_NAME . '.php';
        if (!is_file($scriptPath)) {
            return Result::fileNotFoundFailure('The script that reads a waveform is missing: ' . LogText::path($scriptPath))->withCategory(LogCategory::forClass(self::class));
        }
        $command = CommandLine::fromPrefix(PhpCliCommand::prefix())->with($scriptPath, ...self::arguments($mediaFileId, $audioStream))->render();

        $runtimeDir = AppDataRoot::runtimeDir();
        if (!is_dir($runtimeDir) && !@mkdir($runtimeDir, 0o775, true) && !is_dir($runtimeDir)) {
            return Result::fileSystemFailure('Cannot create the runtime folder: ' . LogText::path($runtimeDir))->withCategory(LogCategory::forClass(self::class));
        }
        $logFile = $runtimeDir . DIRECTORY_SEPARATOR . self::LOG_FILE;
        $started = 'Started the waveform read of audio track ' . $audioStream . ' of media file ' . $mediaFileId . '.';

        if (HostPlatform::current()->isWindows()) {
            $spawn = DetachedProcess::spawnWindows($command, $logFile, $this->passthroughEnv());

            return $spawn->isFailure() ? $spawn : Result::success($started, LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        // The child outlives the request, so it inherits none of the request's descriptors.
        // ProcessUtils::shellWithFdCleanup() closes them.
        $spawn = DetachedProcess::spawnPosix(ProcessUtils::detachedShellCommand($command, $logFile), $this->passthroughEnv());

        return $spawn->isFailure() ? $spawn : Result::success($started, LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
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
