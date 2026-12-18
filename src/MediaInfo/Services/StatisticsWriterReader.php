<?php

declare(strict_types=1);

namespace App\MediaInfo\Services;

use App\Config\SettingsRegistry;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Process\CommandRunner;
use App\Core\Process\ExternalTool;
use App\Core\Process\ToolAvailability;
use App\Core\Process\ToolPathResolver;
use App\Core\Utils\Json;
use App\MediaInfo\Models\MediaInfoRecord;
use App\MediaInfo\VideoBitrate;

/**
 * Reads with ffprobe the name of the program that wrote a Matroska file's statistics tags, its
 * streams' `_STATISTICS_WRITING_APP`, which {@see VideoBitrate} needs and MediaInfo 26.10 and earlier
 * do not give, for each file {@see VideoBitrate::needsStatisticsWriter()} names.
 *
 * Every MediaInfo read Tabularr stores runs it, a library scan's, a detailed read's, and a task's
 * read of a file it just wrote, so the files of a scan get the name in the scan, and the background
 * runner's StatisticsWriterBackfillDuty reads it for the files a library held before. On lab guest 1447
 * the read took 61 ms a file over NFS, as a cold MediaInfo read did, and 3% of the lab's 3,092
 * Matroska files needed it.
 *
 * A file ffprobe cannot read, or whose streams name no writer, gets '', which is an answer, so the
 * file is not read again until its MediaInfo is. A missing ffprobe, a read that ran out of time, and
 * one that did not finish give no answer, and the file keeps the rule for tags whose writer is not
 * known.
 */
class StatisticsWriterReader
{
    /** ffprobe's arguments: JSON, and only each stream's index, kind, and tags. */
    public const array ARGUMENTS = ['-v', 'quiet', '-print_format', 'json', '-show_entries', 'stream=index,codec_type:stream_tags'];

    /** The tag Matroska's statistics tags name their writer in. */
    public const string WRITING_APP_TAG = '_STATISTICS_WRITING_APP';

    /** Whether this process has said that ffprobe is missing, which it says once. */
    private bool $reportedUnavailable = false;

    public function __construct(
        private readonly LoggerInterface $logger,
        private readonly CommandRunner $commandRunner,
        private readonly ToolPathResolver $toolPaths,
        private readonly ToolAvailability $toolAvailability,
    ) {}

    /**
     * `$record` with the name of the program that wrote its file's statistics tags, when it needs
     * it and ffprobe gives an answer, and as it is otherwise.
     */
    public function complete(MediaInfoRecord $record, string $filePath): MediaInfoRecord
    {
        if (!VideoBitrate::needsStatisticsWriter($record)) {
            return $record;
        }
        $read = $this->read($filePath);

        return $read->isSuccess() ? $record->withStatisticsWriter($read->getValue()) : $record;
    }

    /**
     * The program that wrote the file's statistics tags: that of its first video stream that names
     * one, else of the first stream that does, or '' when ffprobe cannot read the file or no stream
     * names one.
     *
     * @return Result<string> A failure when ffprobe is missing, ran out of time, or did not finish.
     */
    public function read(string $filePath, int $timeoutSeconds = SettingsRegistry::MEDIAINFO_COMMAND_TIMEOUT_BASE_SECONDS): Result
    {
        $category = LogCategory::forClass(self::class);
        if (!$this->toolAvailability->isAvailable(ExternalTool::Ffprobe)) {
            $unavailable = $this->toolAvailability->unavailableMessage(ExternalTool::Ffprobe);
            if (!$this->reportedUnavailable) {
                $this->reportedUnavailable = true;
                $this->logger->warning($unavailable . ' The bitrate of a Matroska file whose statistics tags another program wrote counts its audio as video until it is installed.', $category);
            }

            return Result::commandFailure($unavailable, LogLevel::Debug)->withCategory($category);
        }
        $command = $this->toolPaths->commandLine(ExternalTool::Ffprobe)->withAll(self::ARGUMENTS)->with($filePath);
        $run = $this->commandRunner->runWithTimeout($command, $timeoutSeconds, maxOutputBytes: SettingsRegistry::MEDIAINFO_OUTPUT_MAX_BYTES);
        if ($this->commandRunner->timedOut()) {
            return Result::commandFailure('ffprobe timed out after ' . $timeoutSeconds . ' s reading the statistics tags of ' . LogText::path($filePath), LogLevel::Verbose)->withCategory($category);
        }
        if (!$this->commandRunner->programRan()) {
            return Result::commandFailure(sprintf('ffprobe did not finish reading the statistics tags of %s, exit=%d %s', LogText::path($filePath), $this->commandRunner->returnCode(), $run->getMessage()), LogLevel::Verbose)->withCategory($category);
        }
        $writer = $run->isFailure() ? '' : self::writerIn($this->commandRunner->stdout());
        $this->logger->debug(sprintf('The statistics tags of %s were written by %s.', LogText::path($filePath), $writer === '' ? 'no program they name' : $writer), $category);

        return Result::successWithString($writer, '', LogLevel::Debug);
    }

    /** The writer ffprobe's JSON names: that of the first video stream that names one, else of the first stream that does, or ''. */
    public static function writerIn(string $json): string
    {
        $decoded = Json::decodeValue($json, $error, true);
        $streams = is_array($decoded) && is_array($decoded['streams'] ?? null) ? $decoded['streams'] : [];
        $first = '';
        foreach ($streams as $stream) {
            if (!is_array($stream) || !is_array($stream['tags'] ?? null)) {
                continue;
            }
            $writer = self::writingApp($stream['tags']);
            if ($writer !== '' && ($stream['codec_type'] ?? null) === 'video') {
                return $writer;
            }
            $first = $first === '' ? $writer : $first;
        }

        return $first;
    }

    /**
     * The writer a stream's tags name. ffprobe adds the tag's language to its key when it is not
     * "und", as `_STATISTICS_WRITING_APP-eng`.
     *
     * @param array<mixed> $tags
     */
    private static function writingApp(array $tags): string
    {
        foreach ($tags as $key => $value) {
            $key = strtoupper((string) $key);
            if (($key === self::WRITING_APP_TAG || str_starts_with($key, self::WRITING_APP_TAG . '-')) && is_string($value) && trim($value) !== '') {
                return trim($value);
            }
        }

        return '';
    }
}
