<?php

declare(strict_types=1);

namespace App\MediaProcessing\Pipeline\Processors;

use App\Core\Files\PhpErrorMessage;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Process\CommandRunner;
use App\Core\Process\ExternalTool;
use App\Core\Process\ToolPathResolver;
use App\Core\Process\WindowsLongPath;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\TempPathProvider;
use App\MediaProcessing\Pipeline\Models\IntegrityCheckOptions;
use App\MediaProcessing\Pipeline\Models\IntegrityCheckReport;
use App\MediaProcessing\Pipeline\Models\PacketTimeline;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;

/**
 * Decides whether a video file is damaged by reading its timeline and then decoding it.
 *
 * The timeline step reads the container's duration and every packet timestamp. A skip, a
 * backward jump or a video or audio track that ends early fails the file before the long
 * decode starts. Track ends are measured here and not from the decode, because ffmpeg's
 * progress time is one number that stops at whichever mapped track ends first, a still
 * cover frame included. The decode stops at the first ffmpeg error no ignored pattern
 * covers. Both steps write to scratch files under
 * {@see TempPathProvider}, because {@see CommandRunner} keeps and logs everything a command
 * prints, and a movie's packet list runs to millions of lines.
 */
class VideoIntegrityChecker
{
    /** Seconds between the decode's progress blocks, which only the last one is read from. */
    private const int PROGRESS_PERIOD_SECONDS = 5;

    public function __construct(
        private readonly LoggerInterface $logger,
        private readonly ResultHandler $resultHandler,
        private readonly CommandRunner $execCommand,
        private readonly ToolPathResolver $toolPaths,
        private readonly TempPathProvider $tempPaths,
    ) {}

    /**
     * A failure is a check that could not finish, such as a timeout, or a decoder or a probe
     * that would not start. A damaged file is a success whose report lists the error.
     *
     * @return Result<IntegrityCheckReport>
     */
    public function check(TaskRunFile $taskRunFile, IntegrityCheckOptions $options): Result
    {
        $this->logger->verbose('Checking video integrity...');
        $path = $taskRunFile->getRealPath();

        $durationSeconds = null;
        if ($options->needsTimeline()) {
            $timelineResult = $this->readTimeline($path, $options)->log($this->resultHandler, __METHOD__);
            // Clearing a command's output also clears how it ended, so both are read first.
            $timedOut = $this->execCommand->timedOut();
            $ran = $this->execCommand->programRan();
            $this->execCommand->clearOutput();
            if ($timedOut) {
                return Result::runtimeFailure('Video integrity check stopped at the active time limit.')->withCause($timelineResult);
            }
            // ffprobe refusing the file leaves the decode to say why. A timeline that was never
            // read leaves nothing to call the file clean by.
            if ($timelineResult->isFailure() && !($timelineResult->isCommandFailure() && $ran)) {
                return Result::commandFailure('The timestamps could not be read.')->withCause($timelineResult);
            }
            if ($timelineResult->isSuccess()) {
                $timeline = $timelineResult->getValue();
                $problem = $timeline->discontinuity ?? $timeline->shortTrack;
                if ($problem !== null) {
                    $this->logger->error('Non-ignored error: ' . $problem);
                    return Result::successWithObject(IntegrityCheckReport::damaged($problem, $timeline->durationSeconds));
                }
                $durationSeconds = $timeline->durationSeconds;
            }
        }

        return $this->decode($path, $options, $durationSeconds);
    }

    /**
     * Runs ffprobe into a scratch file and reads it back line by line. A command failure is a
     * probe that refused the file or never ran.
     *
     * @return Result<PacketTimeline>
     */
    private function readTimeline(string $path, IntegrityCheckOptions $options): Result
    {
        $scratch = $this->scratchPath('timeline', 'csv');
        if ($scratch->isFailure()) {
            return Result::fileSystemFailure($scratch->getMessage(), LogLevel::Verbose);
        }
        $csvPath = $scratch->getValue();

        try {
            $entries = 'format=duration:stream=index,codec_type:packet=stream_index,pts_time,duration_time';
            $command = $this->toolPaths->commandLine(ExternalTool::Ffprobe)
                ->with('-v', 'error', '-show_entries', $entries, '-of', 'csv=p=1', '-o', $csvPath, $path);
            $probeResult = $this->execCommand->run($command);
            if ($probeResult->isFailure()) {
                return Result::commandFailure('The timeline probe could not read the file: ' . $probeResult->getMessage(), LogLevel::Verbose)->withCause($probeResult);
            }

            $handle = @fopen(WindowsLongPath::forPhp($csvPath), 'rb');
            if ($handle === false) {
                return Result::fileSystemFailure('The timeline probe wrote nothing to ' . LogText::path($csvPath), LogLevel::Verbose);
            }
            $failure = null;
            try {
                $timeline = PacketTimeline::fromCsvLines(self::lines($handle, $failure), $options->timestampGapSeconds, $options->durationToleranceSeconds);
            } finally {
                fclose($handle);
            }
            if ($failure !== null) {
                return Result::fileSystemFailure("The timeline could not be read\n" . LogText::path($csvPath) . ': ' . $failure, LogLevel::Verbose);
            }

            return Result::successWithObject($timeline, 'Timeline read.', LogLevel::Debug);
        } finally {
            if (file_exists(WindowsLongPath::forPhp($csvPath))) {
                @unlink(WindowsLongPath::forPhp($csvPath));
            }
        }
    }

    /**
     * Decodes into the null muxer and stops on the first stderr line no ignored pattern covers.
     *
     * @return Result<IntegrityCheckReport>
     */
    private function decode(string $path, IntegrityCheckOptions $options, ?float $durationSeconds): Result
    {
        $scratch = $this->scratchPath('progress', 'txt');
        if ($scratch->isFailure()) {
            return Result::runtimeFailure($scratch->getMessage());
        }
        $progressPath = $scratch->getValue();

        try {
            $command = $this->toolPaths->commandLine(ExternalTool::Ffmpeg)
                ->with('-v', 'error', '-nostats')
                ->withWhen($options->checkAudioChecksums, '-err_detect', 'crccheck')
                ->with(...$options->hardwareDecoding->ffmpegArgs())
                ->with('-fflags', '+genpts')
                ->with('-i', $path)
                ->with(...$options->trackScope->ffmpegArgs())
                ->with('-f', 'null', '-')
                ->with('-progress', $progressPath, '-stats_period', (string) self::PROGRESS_PERIOD_SECONDS);

            $errors = [];
            $ignoredCount = 0;
            $ignoredSamples = [];
            $buffer = '';
            $onLine = function (string $line) use ($options, &$errors, &$ignoredCount, &$ignoredSamples): void {
                $line = self::withoutAddress(trim($line));
                if ($line === '' || $errors !== []) {
                    return;
                }
                foreach ($options->ignoredErrorPatterns as $pattern) {
                    if (stripos($line, $pattern) !== false) {
                        $this->logger->verbose('Ignored harmless error: ' . $line);
                        $ignoredCount++;
                        if (count($ignoredSamples) < IntegrityCheckReport::IGNORED_SAMPLE_LIMIT) {
                            $ignoredSamples[] = $line;
                        }
                        return;
                    }
                }
                $errors[] = $line;
                $this->logger->error('Non-ignored error: ' . $line);
            };
            $result = $this->execCommand->runWatched(
                $command,
                null,
                function (string $stdout, string $stderr) use (&$buffer, $onLine): void {
                    $buffer .= $stderr;
                    while (($newline = strpos($buffer, "\n")) !== false) {
                        $onLine(substr($buffer, 0, $newline));
                        $buffer = substr($buffer, $newline + 1);
                    }
                },
                static function () use (&$errors): bool {
                    return $errors !== [];
                },
            )->log($this->resultHandler, __METHOD__);
            if ($this->execCommand->timedOut()) {
                return Result::runtimeFailure('Video integrity check stopped at the active time limit.')->withCause($result);
            }
            $onLine($buffer);
            if ($errors === [] && $result->isFailure()) {
                return $result;
            }

            $decodedSeconds = self::lastOutTime($progressPath);

            return Result::successWithObject(
                new IntegrityCheckReport($errors, $ignoredCount, $ignoredSamples, $decodedSeconds, $durationSeconds),
                $errors === [] ? 'Video integrity check passed with no errors.' : 'Video integrity check found an error: ' . $errors[0],
            );
        } finally {
            if (file_exists(WindowsLongPath::forPhp($progressPath))) {
                @unlink(WindowsLongPath::forPhp($progressPath));
            }
        }
    }

    /**
     * A fresh scratch path in the app's process temp directory.
     *
     * Suppressed and caught for the reason CommandRunner gives: mkdir() announcing a fault
     * as a PHP diagnostic kills a CLI worker outright.
     *
     * @return Result<string>
     */
    private function scratchPath(string $purpose, string $extension): Result
    {
        try {
            $directory = @$this->tempPaths->getProcessTempDir();
        } catch (\Throwable $error) {
            return Result::fileSystemFailure('Video integrity check has nowhere to write its ' . $purpose . ' file: ' . $error->getMessage());
        }

        return Result::successWithString($directory . '/integrity-' . $purpose . '-' . bin2hex(random_bytes(8)) . '.' . $extension);
    }

    /**
     * An ffmpeg line without the context address in its tag, so `[hevc @ 0x55da47] Error`
     * reads `[hevc] Error` and two runs of one fault print the same text.
     */
    private static function withoutAddress(string $line): string
    {
        return preg_replace('/ @ (?:0x)?[0-9a-f]+\]/i', ']', $line) ?? $line;
    }

    /**
     * The seconds the decode reached, from the last `out_time_us` line of its progress file.
     */
    private static function lastOutTime(string $progressPath): ?float
    {
        $contents = @file_get_contents(WindowsLongPath::forPhp($progressPath));
        if ($contents === false || preg_match_all('/^out_time_us=(\d+)$/m', $contents, $matches) < 1) {
            return null;
        }

        return ((int) end($matches[1])) / 1_000_000;
    }

    /**
     * The file's lines. A read that fails ends them as the end of the file does, so `$failure`
     * takes its reason.
     *
     * @param resource $handle
     * @return \Generator<int, string>
     */
    private static function lines($handle, ?string &$failure): \Generator
    {
        while (true) {
            error_clear_last();
            $line = @fgets($handle);
            if ($line === false) {
                $failure = error_get_last() === null ? null : PhpErrorMessage::last('the system gave no reason');

                return;
            }
            yield $line;
        }
    }
}
