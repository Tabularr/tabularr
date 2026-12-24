<?php

declare(strict_types=1);

namespace App\MediaInfo\Services;

use App\Config\SettingsRegistry;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Platform\HostPlatform;
use App\Core\Process\AbandonedChildren;
use App\Core\Process\CommandLine;
use App\Core\Process\CommandRunner;
use App\Core\Process\ExternalTool;
use App\Core\Process\MediaToolMemory;
use App\Core\Process\ToolAvailability;
use App\Core\Process\ToolPathResolver;
use App\Core\Utils\Json;
use App\Core\Utils\MonotonicClock;
use App\Core\Utils\NameMark;
use App\Core\Utils\TempPathProvider;
use App\MediaInfo\MediaInfoParseSpeed;
use App\MediaInfo\Models\MediaInfoRecord;
use App\MediaInfo\VideoBitrate;
use App\MediaInfo\Worker\MediaInfoRead;

/**
 * Reads with ffprobe the name of the program that wrote a Matroska file's statistics tags, its
 * streams' `_STATISTICS_WRITING_APP`, which {@see VideoBitrate} needs and MediaInfo 26.10 and earlier
 * do not give, for each file {@see VideoBitrate::needsStatisticsWriter()} names.
 *
 * A MediaInfo read Tabularr stores asks for it, a library scan's, a detailed read's, and a task's
 * read of a file it just wrote. A scan that reads several files at once collects its files and
 * reads their writers with {@see readMany()}, as many at once as its MediaInfo reads, and the
 * background runner's StatisticsWriterBackfillDuty reads the files a library held before the same
 * way. On lab guest 1447 one read took 61 ms over NFS, as a cold MediaInfo read did, and 3% of the
 * lab's 3,092 Matroska files needed it.
 *
 * Only a read ffprobe finished with a list of the file's streams is an answer: a writer, or '' when
 * no stream names one, which is stored so the file is not read again until its MediaInfo is. A
 * missing ffprobe, a read that ran out of time, was ended, or failed, and an answer with no list of
 * streams are not answers, because the file may be on a share that went away or locked for a
 * moment, so the file keeps the rule for tags whose writer is not known and is read again later.
 */
class StatisticsWriterReader
{
    /** ffprobe's arguments: JSON, and only each stream's index, kind, and tags. */
    public const array ARGUMENTS = ['-v', 'quiet', '-print_format', 'json', '-show_entries', 'stream=index,codec_type:stream_tags'];

    /** The tag Matroska's statistics tags name their writer in. */
    public const string WRITING_APP_TAG = '_STATISTICS_WRITING_APP';

    /** The longest {@see readMany()} waits for an answer before it looks at the deadlines again. */
    private const float LONGEST_WAIT_SECONDS = 0.25;

    /** The pause between two looks on Windows, where a process's output is a file and is not waited on. */
    private const int WINDOWS_POLL_MICROSECONDS = 2000;

    /** Whether this process has said that ffprobe is missing, which it says once. */
    private bool $reportedUnavailable = false;

    /** Numbers each Windows output file of {@see readMany()} within this process. */
    private int $outputFiles = 0;

    private readonly HostPlatform $platform;

    /**
     * `$standIn` takes ffprobe's place in {@see readMany()} where a test runs a program of its own,
     * and `$platform` carries a default, so PHP-DI leaves both alone.
     */
    public function __construct(
        private readonly LoggerInterface $logger,
        private readonly CommandRunner $commandRunner,
        private readonly ToolPathResolver $toolPaths,
        private readonly ToolAvailability $toolAvailability,
        private readonly MonotonicClock $clock,
        private readonly TempPathProvider $tempPaths,
        private readonly ?CommandLine $standIn = null,
        ?HostPlatform $platform = null,
    ) {
        $this->platform = $platform ?? HostPlatform::current();
    }

    /**
     * `$record` with the name of the program that wrote its file's statistics tags, when it needs
     * it and ffprobe gives an answer, and as it is otherwise, which it is too once the reads of
     * `$run` are over.
     */
    public function complete(MediaInfoRecord $record, string $filePath, ?StatisticsWriterRun $run = null): MediaInfoRecord
    {
        if ($run?->isOver() === true || !VideoBitrate::needsStatisticsWriter($record)) {
            return $record;
        }
        $read = $this->read($filePath, run: $run);

        return $read->isSuccess() ? $record->withStatisticsWriter($read->getValue()) : $record;
    }

    /**
     * The program that wrote the file's statistics tags: that of its first video stream that names
     * one, else of the first stream that does, or '' when no stream names one.
     *
     * @return Result<string> A failure when ffprobe is missing, ran out of time, failed, or gave no list of streams.
     */
    public function read(string $filePath, int $timeoutSeconds = SettingsRegistry::MEDIAINFO_COMMAND_TIMEOUT_BASE_SECONDS, ?StatisticsWriterRun $run = null): Result
    {
        $unavailable = $this->unavailable();
        if ($unavailable !== null) {
            return $unavailable;
        }
        $command = $this->toolPaths->commandLine(ExternalTool::Ffprobe)->withAll(self::ARGUMENTS)->with($filePath);
        $ran = $this->commandRunner->runWithTimeout($command, $timeoutSeconds, maxOutputBytes: SettingsRegistry::MEDIAINFO_OUTPUT_MAX_BYTES);
        if ($this->commandRunner->timedOut()) {
            $run?->endAfter($filePath, $timeoutSeconds, $this->logger);

            return $this->timedOut($filePath, $timeoutSeconds)->withCause($ran);
        }
        $answer = $this->answer($filePath, $this->commandRunner->programRan() && !$this->commandRunner->crashed(), $this->commandRunner->returnCode(), $this->commandRunner->stdout());

        return $answer->isFailure() && $ran->isFailure() ? $answer->withCause($ran) : $answer;
    }

    /**
     * The answers of {@see read()} for many files, read by up to `$concurrency` ffprobe processes
     * at once, each under `$timeoutSeconds`, by the keys of `$paths`. Once one read has passed its limit,
     * a `$run` is over: the reads still running are ended, the files left are not read, and each of
     * them is no answer.
     *
     * @param array<int, string> $paths
     * @return array<int, Result<string>>
     */
    public function readMany(array $paths, int $concurrency, int $timeoutSeconds = SettingsRegistry::MEDIAINFO_COMMAND_TIMEOUT_BASE_SECONDS, ?StatisticsWriterRun $run = null): array
    {
        if ($paths === []) {
            return [];
        }
        $unavailable = $this->unavailable();
        if ($unavailable !== null) {
            return array_map(static fn(): Result => $unavailable, $paths);
        }
        $answers = [];
        $queue = $paths;
        /** @var array<int, MediaInfoRead> $running */
        $running = [];
        $killGrace = (float) SettingsRegistry::POSIX_TIMEOUT_KILL_GRACE_SECONDS;
        try {
            while (($queue !== [] || $running !== []) && $run?->isOver() !== true) {
                while (count($running) < max(1, $concurrency) && $queue !== []) {
                    $key = array_key_first($queue);
                    $path = $queue[$key];
                    unset($queue[$key]);
                    $started = $this->start($path);
                    if ($started->isFailure()) {
                        $answers[$key] = $started;
                        continue;
                    }
                    $running[$key] = $started->getValue();
                }
                $this->wait($running);
                $now = $this->clock->now();
                foreach ($running as $key => $read) {
                    $read->readAvailable();
                    $path = $read->item['filePath'];
                    if ($read->hasEnded()) {
                        $answers[$key] = $read->termSentAt() !== null
                            ? $this->timedOut($path, $timeoutSeconds)
                            : $this->answer($path, $read->signal() === null && !$read->crashed() && !$read->isPastLimit(), $read->exitCode() ?? -1, $read->output());
                        unset($running[$key]);
                        continue;
                    }
                    $termSentAt = $read->termSentAt();
                    if ($termSentAt === null && $now - $read->startedAt >= $timeoutSeconds) {
                        $run?->endAfter($path, $timeoutSeconds, $this->logger);
                        $read->terminate($now);
                        if ($this->platform->isWindows()) {
                            $read->abandon();
                            $answers[$key] = $this->timedOut($path, $timeoutSeconds);
                            unset($running[$key]);
                        }
                        continue;
                    }
                    if ($termSentAt !== null && $now - $termSentAt >= $killGrace) {
                        $read->abandon();
                        $answers[$key] = $this->timedOut($path, $timeoutSeconds);
                        unset($running[$key]);
                    }
                }
                AbandonedChildren::reap();
            }
        } finally {
            // An early end leaves reads running, and none of them may outlive the call.
            foreach ($running as $read) {
                $read->abandon();
            }
        }

        $ordered = [];
        foreach (array_keys($paths) as $key) {
            $ordered[$key] = $answers[$key] ?? $this->left($paths[$key]);
        }

        return $ordered;
    }

    /**
     * The writer ffprobe's JSON names: that of the first video stream that names one, else of the
     * first stream that does, '' when no stream names one, or null when the JSON holds no list of
     * streams, which is no answer.
     */
    public static function writerIn(string $json): ?string
    {
        $decoded = Json::decodeValue($json, $error, true);
        if (!is_array($decoded) || !is_array($decoded['streams'] ?? null)) {
            return null;
        }
        $first = '';
        foreach ($decoded['streams'] as $stream) {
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
     * The answer of a read that ended: the writer, or a failure when the program did not run to
     * its own end, failed, or wrote no list of streams.
     *
     * @return Result<string>
     */
    private function answer(string $filePath, bool $ranToItsEnd, int $exitCode, string $stdout): Result
    {
        $category = LogCategory::forClass(self::class);
        if (!$ranToItsEnd || $exitCode !== 0) {
            return Result::commandFailure(sprintf('ffprobe did not read the statistics tags of %s, exit=%d.', LogText::path($filePath), $exitCode), LogLevel::Verbose)->withCategory($category);
        }
        $writer = self::writerIn($stdout);
        if ($writer === null) {
            return Result::commandFailure('ffprobe gave no list of the streams of ' . LogText::path($filePath) . '.', LogLevel::Verbose)->withCategory($category);
        }
        $this->logger->debug(sprintf('The statistics tags of %s were written by %s.', LogText::path($filePath), $writer === '' ? 'no program they name' : $writer), $category);

        return Result::successWithString($writer, '', LogLevel::Debug);
    }

    /** @return Result<string> The answer for a file whose read a run that is over left out or ended. */
    private function left(string $filePath): Result
    {
        return Result::commandFailure('The statistics tags of ' . LogText::path($filePath) . ' are read later, because ffprobe timed out in this run.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /** @return Result<string> */
    private function timedOut(string $filePath, int $timeoutSeconds): Result
    {
        return Result::commandFailure('ffprobe timed out after ' . $timeoutSeconds . ' s reading the statistics tags of ' . LogText::path($filePath), LogLevel::Verbose)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The failure every read answers while ffprobe is missing, which the log hears once a process,
     * or null when ffprobe is there.
     *
     * @return Result<string>|null
     */
    private function unavailable(): ?Result
    {
        if ($this->standIn !== null || $this->toolAvailability->isAvailable(ExternalTool::Ffprobe)) {
            return null;
        }
        $category = LogCategory::forClass(self::class);
        $unavailable = $this->toolAvailability->unavailableMessage(ExternalTool::Ffprobe);
        if (!$this->reportedUnavailable) {
            $this->reportedUnavailable = true;
            $this->logger->warning($unavailable . NameMark::fromStars(' Until it is installed, Tabularr cannot tell which program wrote the statistics tags of an MKV file, so the *Bitrate* column and *Find Low Bitrate for Resolution* read such a file by its overall bitrate.'), $category);
        }

        return Result::commandFailure($unavailable, LogLevel::Debug)->withCategory($category);
    }

    /**
     * Starts one ffprobe read, supervised as the read pool supervises a MediaInfo read, its output
     * on Windows going to a file in this process's temp directory.
     *
     * @return Result<MediaInfoRead>
     */
    private function start(string $filePath): Result
    {
        $command = ($this->standIn ?? $this->toolPaths->commandLine(ExternalTool::Ffprobe))->withAll(self::ARGUMENTS)->with($filePath);
        $outputPath = $this->platform->isWindows()
            ? rtrim($this->tempPaths->getProcessTempDir(), '/\\') . '/statistics-writer-' . (++$this->outputFiles) . '.json'
            : null;
        $started = MediaInfoRead::start(
            ['mediaFileId' => 0, 'filePath' => $filePath, 'sourceSize' => 0, 'sourceMtime' => 0],
            $command,
            MediaInfoParseSpeed::Fast,
            $this->platform,
            $outputPath,
            $this->clock->now(),
            MediaToolMemory::limitBytes(),
        );

        return $started->isSuccess() ? $started : Result::commandFailure('ffprobe could not be started: ' . $started->getMessage(), LogLevel::Verbose)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Waits until a read has news, at most {@see LONGEST_WAIT_SECONDS}: on POSIX a
     * `stream_select()` on the output pipes, and on Windows a short pause.
     *
     * @param array<int, MediaInfoRead> $running
     */
    private function wait(array $running): void
    {
        if ($running === []) {
            return;
        }
        if ($this->platform->isWindows()) {
            usleep(self::WINDOWS_POLL_MICROSECONDS);

            return;
        }
        $pipes = [];
        foreach ($running as $read) {
            $pipe = $read->pipe();
            if ($pipe === null) {
                // Its output ended and the process is exiting, so it is looked at again soon.
                usleep(1000);

                return;
            }
            $pipes[] = $pipe;
        }
        $write = null;
        $except = null;
        // A signal interrupts the wait and answers false, which the next pass treats as no news.
        @stream_select($pipes, $write, $except, 0, (int) (self::LONGEST_WAIT_SECONDS * 1e6));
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
