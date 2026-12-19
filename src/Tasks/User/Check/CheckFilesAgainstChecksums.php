<?php

declare(strict_types=1);

namespace App\Tasks\User\Check;

use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\ByteFormatter;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\DbClock;
use App\Library\Checksums\FileChecksum;
use App\Library\Checksums\FileChecksumReader;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\Tasks\Batch\Results\FileReport;
use App\Tasks\Batch\Results\FileReportDetail;
use App\Tasks\Batch\Results\ItemResult;
use App\Tasks\Batch\Results\ProcessOutcome;
use App\Tasks\Batch\Results\ProcessOutcomeBuilder;
use App\Tasks\Batch\Results\SkipReason;
use App\Tasks\Batch\Results\TaskSkip;
use App\Tasks\Contracts\Schedulable;
use App\Tasks\Contracts\Task;
use App\Tasks\Contracts\Triggerable;
use App\Tasks\Execution\Models\TaskResultProfile;

/**
 * Reads each file again and compares its checksum with the one Record File Checksums recorded.
 *
 * A file with the size and modified time it had then and other bytes is Damaged: something
 * changed it without a program's write, such as a failing disk, a bad cable, or memory that
 * corrupts what it copies. A file whose size or modified time changed is Changed, an ordinary
 * change by a program such as a media manager's upgrade, and is not read, because the size and
 * modified time already tell it apart. Its row offers Record File Checksums, which records it
 * again for the files a person picks. A file whose bytes match is Intact.
 */
#[Task(
    resultProfile: TaskResultProfile::Finder,
    resultWords  : ['match' => 'Damaged', 'related' => 'Changed', 'not_match' => 'Intact'],
    key          : '874df7b5',
    label        : 'Check Files Against Checksums',
    writesFiles  : false,
    schedulable  : Schedulable::Yes,
    triggerable  : Triggerable::Yes,
    description  : 'Lists files whose bytes no longer match their recorded checksum while their size and modified time stayed the same, which is damage no program reported. Each file is read again, and files changed in the ordinary way are listed apart.',
    icon         : 'fa-file-shield',
    category     : 'check',
    defaults     : [
        'include_extensions'      => self::DEFAULT_EXTENSIONS,
        'skip_processed'          => false,
        'check_file_use'          => false,
        'file_time_limit_seconds' => self::DEFAULT_FILE_TIME_LIMIT_SECONDS,
        self::OPTION_CHECK_AGAIN  => self::DEFAULT_CHECK_AGAIN_DAYS,
        self::OPTION_SPEED_LIMIT  => self::DEFAULT_SPEED_LIMIT,
    ],
    optionsSchema: [
        [
            'key'         => self::OPTION_CHECK_AGAIN,
            'type'        => 'number',
            'label'       => 'Check Again After',
            'description' => 'A file a check found intact within this many days is left for a later run, so runs with a time limit work through a large library over several nights. 0 checks every file at every run.',
            'min'         => 0,
            'unit'        => 'days',
            'zero_label'  => 'Every Run',
        ],
        self::SPEED_LIMIT_FIELD,
    ],
    mutatesFiles : false,
    resultColumns: [
        ['key' => self::RECORDED_SIZE, 'label' => 'Recorded Size', 'type' => 'bytes', 'scope' => 'file'],
        ['key' => self::RECORDED_ON, 'label' => 'Checksum Recorded', 'type' => 'text', 'scope' => 'file'],
    ],
    resultLayout: [
        ['column' => 'file.file_size'],
        ['result' => self::RECORDED_SIZE],
        ['column' => 'file.file_mtime'],
        ['result' => self::RECORDED_ON],
    ],
    resultTasks  : [RecordFileChecksums::class],
    notice: [
        'message' => 'Each file is read in full, so a run over a large library takes about as long as copying it.',
        'type' => 'info',
    ],
)]
final class CheckFilesAgainstChecksums extends AbstractChecksumTask
{
    public const string OPTION_CHECK_AGAIN = 'check_again_after_days';

    /** Every file at every run, which is what the task's name says. */
    public const int DEFAULT_CHECK_AGAIN_DAYS = 0;

    private const string RECORDED_SIZE = 'recorded_size';
    private const string RECORDED_ON = 'recorded_on';

    #[SkipReason(when: '*Record File Checksums* has not read the file, or any earlier version of it under another name, yet.')]
    private const string NO_CHECKSUM = 'No checksum is recorded for the file';

    #[SkipReason(when: 'A check found the file intact more recently than *Check Again After* allows.')]
    private const string CHECKED_RECENTLY = 'A check found it intact on {date}';

    #[\Override]
    public function processItem(TaskRunFile $taskRunFile): Result
    {
        $mediaFileId = $taskRunFile->getMediaFileId();
        if ($mediaFileId === null || $mediaFileId < 1) {
            return ItemResult::skipped(TaskSkip::of(self::NOT_IN_LIBRARY));
        }

        $found = $this->checksums->forFile($mediaFileId);
        if ($found->isFailure()) {
            return Result::databaseFailure('Could not read the recorded checksum')->withCause($found);
        }
        $recorded = $found->getValue();
        if (!$recorded instanceof FileChecksum) {
            return ItemResult::skipped(TaskSkip::of(self::NO_CHECKSUM));
        }
        if ($this->checkedRecently($recorded)) {
            return ItemResult::skipped(TaskSkip::of(self::CHECKED_RECENTLY, date: $this->when($recorded->checkedAt)));
        }

        $stamp = FileChecksumReader::stamp($taskRunFile->getRealPath());
        if ($stamp === null) {
            return Result::fileNotFoundFailure("Could not read the file's size and modified time\n" . LogText::path($taskRunFile->getRealPath()));
        }
        if (!$recorded->describes($stamp[0], $stamp[1])) {
            return $this->changed($taskRunFile, $recorded, $stamp[0], $stamp[1]);
        }

        if ($this->runOptions->isDryRun()) {
            return Result::successWithObject(
                (new ProcessOutcomeBuilder())->markWouldChange()->report(FileReport::summary('Would check the file against its checksum'))->build(),
            );
        }

        $read = $this->reader->read($taskRunFile->getRealPath(), $this->readLimits($taskRunFile));
        if ($read->isFailure()) {
            return Result::fileSystemFailure('Could not read the file\'s checksum')->withCause($read);
        }
        $reading = $read->getValue();
        if ($reading->changedWhileRead) {
            return ItemResult::skipped(TaskSkip::of(self::CHANGED_WHILE_READ));
        }
        if (!$recorded->describes($reading->fileSize, $reading->fileMtime)) {
            return $this->changed($taskRunFile, $recorded, $reading->fileSize, $reading->fileMtime);
        }

        if ($reading->kind === $recorded->kind && hash_equals($recorded->checksum, $reading->checksum)) {
            $this->checksums->markChecked($recorded->mediaFileId)->log($this->resultHandler, __METHOD__);

            return Result::successWithObject(
                ProcessOutcome::evaluated()->withReport(FileReport::summary('The bytes match the checksum recorded on ' . $this->when($recorded->recordedAt))),
                'The file is intact.',
                LogLevel::Verbose,
            );
        }

        $this->recordValues($taskRunFile, $recorded);
        $report = FileReport::summary('The bytes changed while the size and modified time stayed the same')
            ->withDetail(FileReportDetail::text(sprintf(
                'The checksum recorded on %s was XXH128 %s, and the file now reads XXH128 %s.',
                $this->when($recorded->recordedAt),
                $recorded->checksum,
                $reading->checksum,
            )));
        $this->logger->warning('The file\'s bytes no longer match its recorded checksum, while its size and modified time stayed the same.');

        return Result::successWithObject(ProcessOutcome::matched()->withReport($report), 'The file is damaged.', LogLevel::Warning);
    }

    /** Whether a check found the file intact within the run's Check Again After. */
    private function checkedRecently(FileChecksum $recorded): bool
    {
        $days = max(0, Cast::toInt($this->taskRunOptions->get(self::OPTION_CHECK_AGAIN, self::DEFAULT_CHECK_AGAIN_DAYS), self::DEFAULT_CHECK_AGAIN_DAYS));
        if ($days < 1 || $recorded->checkedAt === null) {
            return false;
        }
        $since = (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->modify(sprintf('-%d days', $days))->format(DbClock::FORMAT);

        return DbClock::normalize($recorded->checkedAt) > $since;
    }

    /**
     * A file whose size or modified time is not what it had when its checksum was recorded,
     * which a program's write gives it, so it is listed apart from damage and not read.
     *
     * @return Result<ProcessOutcome>
     */
    private function changed(TaskRunFile $taskRunFile, FileChecksum $recorded, int $size, int $mtime): Result
    {
        $this->recordValues($taskRunFile, $recorded);
        $report = FileReport::summary('Changed since its checksum was recorded on ' . $this->when($recorded->recordedAt));
        if ($size !== $recorded->fileSize) {
            [$was, $now] = self::sizes($recorded->fileSize, $size);
            $report = $report->withDetail(FileReportDetail::text(sprintf('The size was %s and is now %s.', $was, $now)));
        }
        if ($mtime !== $recorded->fileMtime) {
            $report = $report->withDetail(FileReportDetail::text(sprintf(
                'The modified time was %s and is now %s.',
                $this->when(DbClock::fromTimestamp($recorded->fileMtime)),
                $this->when(DbClock::fromTimestamp($mtime)),
            )));
        }

        return Result::successWithObject(ProcessOutcome::evaluated()->withReport($report), 'The file changed in the ordinary way.', LogLevel::Verbose);
    }

    /**
     * Two sizes as a person reads them, in bytes when the rounded sizes would read the same, as
     * a few bytes a tag editor added to a 5.83 MB file do.
     *
     * @return array{0: string, 1: string}
     */
    private static function sizes(int $was, int $now): array
    {
        $bytes = new ByteFormatter();
        if ($bytes->format($was) !== $bytes->format($now)) {
            return [$bytes->format($was), $bytes->format($now)];
        }

        return [CountFormatter::withNoun($was, 'byte', 'bytes'), CountFormatter::withNoun($now, 'byte', 'bytes')];
    }

    /** The recorded size and date on the file's row of the run's results, which also marks a changed file apart from an intact one. */
    private function recordValues(TaskRunFile $taskRunFile, FileChecksum $recorded): void
    {
        if ($this->getResultRecorder() === null) {
            return;
        }
        $this->recordFileResult($taskRunFile, null, [
            self::RECORDED_SIZE => $recorded->fileSize,
            self::RECORDED_ON   => $this->when($recorded->recordedAt),
        ]);
    }
}
