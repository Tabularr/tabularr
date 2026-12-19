<?php

declare(strict_types=1);

namespace App\Tasks\Batch;

use App\Core\Utils\NameMark;
use App\Config\Cli\RunOptions;
use App\Config\Config;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Utils\ResultHandler;
use App\Library\FileUse\FileUseCause;
use App\MediaInfo\Database\MediaInfoRepository;
use App\MediaInfo\DetailedMediaInfoMode;
use App\MediaInfo\DetailedMediaInfoNeed;
use App\MediaInfo\FastReadFacts;
use App\MediaInfo\Services\MediaInfoService;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\Tasks\Batch\Contracts\ProcessorInterface;
use App\Tasks\Batch\Contracts\UsesDetailedMediaInfoInterface;
use App\Tasks\Batch\Results\FileReport;
use App\Tasks\Batch\Results\ProcessOutcome;

/**
 * The check a task makes at the moment it is about to act on a file: whether the file's stored
 * MediaInfo comes from a fast read that can hide a value of a field this run uses.
 *
 * Columns, the Media Table's filters, statistics, and pages show what is stored. A run's File
 * Filters ask here too, with the fields they test, when they would leave a file out, so a file
 * whose fast read alone fails a filter waits rather than reads as excluded. Here a file waits only
 * when its row is a fast read, the processor or the filters name a field for it, and
 * {@see FastReadFacts} says the detailed read can change that field for one of the file's
 * tracks, so an AAC track never waits for a filename's audio format and a DTS track does.
 *
 * What happens to a file that waits follows who started the run. A run a trigger, an API call,
 * or Tabularr itself started reads the file's Detailed MediaInfo here, one file at a time, and
 * stores it, also while the background read is off, because nobody is there to run it again. A
 * run a person or a schedule started, and every dry run, leaves the file out with a sentence
 * that says why and what to do, and a schedule takes the file on its next run. Read Detailed
 * MediaInfo and Run Again, which the Tasks page offers on such a run, runs the task again on the
 * files left out and reads each one here, dry run or not, because a person asked for the read. The file is
 * settled before it joins a batch, so nothing is put into a batch that already runs.
 */
class DetailedMediaInfoCheck
{
    public const string STILL_BEING_READ = 'This task cannot act on this file yet, because its ' . NameMark::OPEN . 'Detailed MediaInfo' . NameMark::CLOSE . ' is still being read. Try again later.';
    public const string SCHEDULE_TAKES_IT_NEXT = 'This task cannot act on this file yet, because its ' . NameMark::OPEN . 'Detailed MediaInfo' . NameMark::CLOSE . ' is still being read. The schedule takes the file on its next run.';
    public const string NEEDS_DETAILED = 'This task needs the ' . NameMark::OPEN . 'Detailed MediaInfo' . NameMark::CLOSE . ' of this file. Run the task ' . NameMark::OPEN . 'Read Detailed MediaInfo' . NameMark::CLOSE . ' on the file, or set ' . NameMark::OPEN . 'Detailed MediaInfo' . NameMark::CLOSE . ' to ' . NameMark::OPEN . 'Automatic' . NameMark::CLOSE . ' on the ' . NameMark::OPEN . 'Scanning' . NameMark::CLOSE . ' page in ' . NameMark::OPEN . 'Settings' . NameMark::CLOSE . '.';
    public const string LAST_READ_FAILED = 'This task needs the ' . NameMark::OPEN . 'Detailed MediaInfo' . NameMark::CLOSE . ' of this file, and the last read of it failed. Run the task ' . NameMark::OPEN . 'Read Detailed MediaInfo' . NameMark::CLOSE . ' on the file.';
    public const string READ_FAILED_NOW = 'This task needs the ' . NameMark::OPEN . 'Detailed MediaInfo' . NameMark::CLOSE . ' of this file, and reading it failed';
    public const string NOT_ANSWERED = 'Tabularr could not tell whether this file still waits for its ' . NameMark::OPEN . 'Detailed MediaInfo' . NameMark::CLOSE;

    /**
     * Why Edit Tracks leaves a file out whose plan the launch made from a fast read that its
     * Detailed MediaInfo has since replaced, because that plan can name the wrong track. It is not
     * one of {@see WAIT_SENTENCES}, because the file waits for a new plan rather than for a read.
     */
    public const string PLANNED_FROM_FAST_READ = 'Tabularr did not edit this file, because it planned the edit before the Detailed MediaInfo of the file was read, and a fast read can get a track\'s codec, channels, bit rate, or HDR format wrong. Run Edit Tracks on the file again.';

    /** The sentences of a file this check left out, which Read Detailed MediaInfo and Run Again looks for, with {@see READ_FAILED_NOW} as a start. */
    public const array WAIT_SENTENCES = [self::STILL_BEING_READ, self::SCHEDULE_TAKES_IT_NEXT, self::NEEDS_DETAILED, self::LAST_READ_FAILED];

    public function __construct(
        private readonly Config $config,
        private readonly RunOptions $runOptions,
        private readonly MediaInfoRepository $mediainfoRepository,
        private readonly MediaInfoService $mediainfoService,
        private readonly ResultHandler $resultHandler,
        private readonly LoggerInterface $logger,
    ) {}

    /** The outcome that leaves `$taskRunFile` out of this run, or null when the task may act on it. */
    public function outcomeFor(ProcessorInterface $processor, TaskRunFile $taskRunFile): ?ProcessOutcome
    {
        if (!$processor instanceof UsesDetailedMediaInfoInterface) {
            return null;
        }

        return $this->outcomeForNeed($processor->detailedMediaInfoNeed($taskRunFile), $taskRunFile);
    }

    /**
     * The outcome that leaves `$taskRunFile` out of this run until its Detailed MediaInfo is read,
     * or null when the stored row can hide no value of the fields `$need` names, or was read in
     * detail here. The run's File Filters ask it with the fields they test, so a file a filter
     * would leave out only by what a fast read stored waits rather than reads as excluded.
     */
    public function outcomeForNeed(DetailedMediaInfoNeed $need, TaskRunFile $taskRunFile): ?ProcessOutcome
    {
        $mediaFileId = $taskRunFile->getMediaFileId() ?? 0;
        if ($mediaFileId <= 0 || $need->isEmpty()) {
            return null;
        }
        $path = $taskRunFile->getRealPath();
        // A file with no stored row, or one that changed since it was read, is read by the task
        // itself as it acts, at the level a scan reads at. It is read here first, so the row
        // judged below is the row the task acts by. A file that cannot be read now is left to
        // the task, which says why in its own words.
        $this->mediainfoService->bringStoredUpToDate($mediaFileId, $path)->withLogLevel(LogLevel::Debug)->log($this->resultHandler, __METHOD__);
        $formats = $this->mediainfoRepository->fastReadTracks($mediaFileId)->log($this->resultHandler, __METHOD__);
        if ($formats->isFailure()) {
            return ProcessOutcome::failed()->withReport(FileReport::summary(self::NOT_ANSWERED . ': ' . $formats->getMessage()));
        }
        $fast = $formats->getValue();
        if (!is_array($fast) || !FastReadFacts::canHideAny($need, $fast['audio'], $fast['video'])) {
            return null;
        }

        if (!self::readsTheFileItself($this->runOptions)) {
            $sentence = $this->sentenceFor($fast['unreadable']);
            $this->logger->info($sentence . ' File: ' . LogText::path($path), LogCategory::forClass(self::class));

            return ProcessOutcome::deferred(FileUseCause::DetailedMediaInfo, reason: $sentence)->withReport(FileReport::summary($sentence));
        }

        $read = $this->mediainfoService->readDetailed($mediaFileId, $path)->log($this->resultHandler, __METHOD__);
        if ($read->isSuccess() && $read->getValue() === true) {
            return null;
        }
        if ($read->isSuccess()) {
            // The read was not stored, because the row was written again while it ran, as when
            // another read stored it in detail, or a scan or a task read a new file fast. The row
            // the task acts by is judged again, and one that can still hide a value waits.
            $again = $this->mediainfoRepository->fastReadTracks($mediaFileId)->log($this->resultHandler, __METHOD__);
            $still = $again->isSuccess() ? $again->getValue() : null;
            if ($again->isSuccess() && (!is_array($still) || !FastReadFacts::canHideAny($need, $still['audio'], $still['video']))) {
                return null;
            }
            $this->logger->info(self::STILL_BEING_READ . ' File: ' . LogText::path($path), LogCategory::forClass(self::class));

            return ProcessOutcome::deferred(FileUseCause::DetailedMediaInfo, reason: self::STILL_BEING_READ)->withReport(FileReport::summary(self::STILL_BEING_READ));
        }
        $sentence = self::READ_FAILED_NOW . ': ' . $read->getMessage();

        return ProcessOutcome::deferred(FileUseCause::DetailedMediaInfo, reason: $sentence)->withReport(FileReport::summary($sentence));
    }

    /**
     * Whether a run reads a waiting file's Detailed MediaInfo itself rather than leave the file
     * out: a run a trigger, an API call, or Tabularr itself started, which nobody runs again, and
     * Read Detailed MediaInfo and Run Again, a person's run that asks for the read, also as a dry
     * run, which writes no file.
     */
    public static function readsTheFileItself(RunOptions $runOptions): bool
    {
        return $runOptions->readsDetailedMediaInfoFirst()
            || (!$runOptions->isStartedByPersonOrSchedule() && !$runOptions->isDryRun());
    }

    private function sentenceFor(bool $lastReadFailed): string
    {
        if ($lastReadFailed) {
            return self::LAST_READ_FAILED;
        }
        if (!DetailedMediaInfoMode::fromStored($this->config->settingString(DetailedMediaInfoMode::SETTING))->readsInBackground()) {
            return self::NEEDS_DETAILED;
        }

        return $this->runOptions->isStartedBySchedule() ? self::SCHEDULE_TAKES_IT_NEXT : self::STILL_BEING_READ;
    }
}
