<?php

declare(strict_types=1);

namespace App\MediaInfo\Worker;

use App\Config\SettingsRegistry;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Models\WorkStops;
use App\Core\Process\CommandRunner;
use App\Core\Process\ExternalTool;
use App\Core\Process\ToolAvailability;
use App\Core\Process\ToolPathResolver;

/**
 * Runs one `ffprobe` through {@see CommandRunner} under a deadline and hands back its JSON.
 *
 * ffprobe takes one input per run, and libav registers every demuxer before it reads a byte,
 * about 39 ms per file on Linux against mediainfo's 6 ms. That is why it is the fallback for
 * the files mediainfo read nothing from, and not the first prober.
 *
 * ffprobe exits 1 on a file it cannot demux, where mediainfo exits 0 on a `.txt` and returns
 * an empty General track. Under `-v quiet` a refused file still prints JSON with no `format`
 * and no `streams`, which the caller recognizes through
 * {@see \App\MediaInfo\Models\MediaInfoRecord::describesNoContent()}.
 */
final class FfprobeCommandRunner
{
    /**
     * `-v quiet -print_format json` prints JSON and nothing on stderr. `-show_format` and
     * `-show_streams` give the row data, `-show_chapters` the menu count, and
     * `-show_entries stream_side_data_list` adds HDR mastering metadata and rotation to the
     * other selections. `-show_program_version` records the prober in the same read.
     *
     * @var list<string>
     */
    public const array PROBE_ARGUMENTS = [
        '-v', 'quiet',
        '-print_format', 'json',
        '-show_format',
        '-show_streams',
        '-show_chapters',
        '-show_program_version',
        '-show_entries', 'stream_side_data_list',
    ];

    /** Whether this process has warned that ffprobe is missing, which it does once. */
    private bool $reportedUnavailable = false;

    public function __construct(
        private readonly LoggerInterface $logger,
        private readonly CommandRunner $commandRunner,
        private readonly ToolPathResolver $toolPaths,
        private readonly ToolAvailability $toolAvailability,
    ) {}

    /**
     * Runs ffprobe on one file and ends it at the deadline.
     *
     * @return Result<string> Raw ffprobe JSON on success.
     */
    public function run(
        string $filePath,
        int $timeoutSeconds = SettingsRegistry::MEDIAINFO_COMMAND_TIMEOUT_BASE_SECONDS,
    ): Result {
        // A missing ffprobe is one fact about the machine, so it warns once per process and
        // each file's refusal is a debug line. The file's own unreadable verdict is its warning.
        if (!$this->toolAvailability->isAvailable(ExternalTool::Ffprobe)) {
            $unavailable = $this->toolAvailability->unavailableMessage(ExternalTool::Ffprobe);
            if (!$this->reportedUnavailable) {
                $this->reportedUnavailable = true;
                $this->logger->warning(
                    $unavailable . ' A file MediaInfo cannot read gets no second opinion until it is installed.',
                    LogCategory::forClass(self::class),
                );
            }

            return Result::commandFailure($unavailable, LogLevel::Debug);
        }

        $command = $this->toolPaths->commandLine(ExternalTool::Ffprobe)
            ->withAll(self::PROBE_ARGUMENTS)
            ->with($filePath);
        $run = $this->commandRunner->runWithTimeout(
            $command,
            $timeoutSeconds,
            maxOutputBytes: SettingsRegistry::MEDIAINFO_OUTPUT_MAX_BYTES,
        );
        // A task's time limit that ended the probe is no fault of the file or of ffprobe.
        if (WorkStops::in($run) !== null) {
            return Result::commandFailure('ffprobe did not finish reading: ' . LogText::path($filePath))->withCause($run);
        }

        if ($this->commandRunner->timedOut()) {
            $message = 'ffprobe timed out after ' . $timeoutSeconds . ' s for: ' . $filePath;
            $this->logger->warning($message, LogCategory::forClass(self::class));

            return Result::commandFailure($message);
        }

        // A warning rather than the debug line below, because the file did not give this answer.
        if (!$this->commandRunner->programRan()) {
            $message = sprintf(
                'ffprobe did not finish on its own, exit=%d, for: %s %s',
                $this->commandRunner->returnCode(),
                $filePath,
                $run->getMessage(),
            );
            $this->logger->warning($message, LogCategory::forClass(self::class));

            return Result::commandFailure($message);
        }

        if ($run->isFailure()) {
            $message = 'ffprobe could not read: ' . $filePath . ' exit=' . $this->commandRunner->returnCode();
            // Debug, because this is the expected answer for the `.txt`, `.lnk` and `.rar` rows
            // in media_files, and the caller turns it into a durable not-media marker.
            $this->logger->debug($message, LogCategory::forClass(self::class));

            return Result::commandFailure($message, LogLevel::Debug);
        }

        $stdout = trim($this->commandRunner->stdout());
        if ($stdout === '') {
            $message = 'ffprobe produced empty output for: ' . $filePath;
            $this->logger->warning($message, LogCategory::forClass(self::class));

            return Result::commandFailure($message);
        }

        return Result::successWithString($stdout, 'ffprobe command succeeded.', LogLevel::Debug);
    }
}
