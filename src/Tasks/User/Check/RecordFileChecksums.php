<?php

declare(strict_types=1);

namespace App\Tasks\User\Check;

use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\ByteFormatter;
use App\Core\Utils\Cast;
use App\Core\Utils\NameMark;
use App\Library\Checksums\FileChecksum;
use App\Library\Checksums\FileChecksumReader;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\Tasks\Batch\Results\FileReport;
use App\Tasks\Batch\Results\FileReportDetail;
use App\Tasks\Batch\Results\ItemResult;
use App\Tasks\Batch\Results\MetadataChangeFact;
use App\Tasks\Batch\Results\ProcessOutcomeBuilder;
use App\Tasks\Batch\Results\SkipReason;
use App\Tasks\Batch\Results\TaskSkip;
use App\Tasks\Contracts\Schedulable;
use App\Tasks\Contracts\Task;
use App\Tasks\Contracts\Triggerable;
use App\Tasks\Execution\Models\TaskResultProfile;

/**
 * Reads every byte of each file and records its checksum with the size and modified time the
 * file had, so Check Files Against Checksums can later tell damage from an ordinary change.
 *
 * A file whose checksum is recorded with the size and modified time it still has is left as it
 * is, because reading it again would record whatever damage it took meanwhile as its right bytes.
 * A file whose size or modified time changed since its checksum was recorded, which is an
 * ordinary change, gets its checksum recorded again.
 */
#[Task(
    resultProfile: TaskResultProfile::Metadata,
    changeVerb   : 'recorded',
    key          : '1ef99d2f',
    label        : 'Record File Checksums',
    writesFiles  : false,
    schedulable  : Schedulable::Yes,
    triggerable  : Triggerable::Yes,
    description  : 'Reads every byte of each file and records its checksum with its size and modified time, so ' . NameMark::OPEN . 'Check Files Against Checksums' . NameMark::CLOSE . ' can later find a file whose bytes changed when nothing should have changed them.',
    icon         : 'fa-fingerprint',
    category     : 'check',
    defaults     : [
        'include_extensions'      => self::DEFAULT_EXTENSIONS,
        'skip_processed'          => false,
        'check_file_use'          => false,
        'file_time_limit_seconds' => self::DEFAULT_FILE_TIME_LIMIT_SECONDS,
        self::OPTION_SPEED_LIMIT  => self::DEFAULT_SPEED_LIMIT,
        self::OPTION_REPLACE      => self::DEFAULT_REPLACE,
    ],
    optionsSchema: [
        self::SPEED_LIMIT_FIELD,
        [
            'key'         => self::OPTION_REPLACE,
            'type'        => 'checkbox',
            'label'       => 'Record Unchanged Files Again',
            'description' => 'A file whose checksum is recorded with the size and modified time it still has is read and recorded again, which takes its bytes as they are now as right, so Check Files Against Checksums stops listing it as Damaged. Turn it on only for files you checked play correctly, such as audio files a tag editor changed while it kept their modified time.',
            'folded'      => true,
        ],
    ],
    mutatesFiles : false,
    notice: [
        'message' => 'Each file is read in full, so a first run over a large library takes about as long as copying it.',
        'type' => 'info',
    ],
    searchTerms: ['bit rot', 'hash', 'corruption'],
)]
final class RecordFileChecksums extends AbstractChecksumTask
{
    public const string OPTION_REPLACE = 'record_unchanged_again';

    /** Off, because a file whose size and modified time stayed the same may hold damage a read would record as right. */
    public const bool DEFAULT_REPLACE = false;

    #[SkipReason(when: 'The file\'s checksum is recorded with the size and modified time the file still has, so a read now would only record any damage it took since as its right bytes.')]
    private const string ALREADY_RECORDED = 'Its checksum was recorded on {date}';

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
        $stamp = FileChecksumReader::stamp($taskRunFile->getRealPath());
        if ($stamp === null) {
            return Result::fileNotFoundFailure("Could not read the file's size and modified time\n" . LogText::path($taskRunFile->getRealPath()));
        }
        $replaces = Cast::toBool($this->taskRunOptions->get(self::OPTION_REPLACE, self::DEFAULT_REPLACE), self::DEFAULT_REPLACE);
        if ($recorded instanceof FileChecksum && $recorded->describes($stamp[0], $stamp[1]) && !$replaces) {
            return ItemResult::unchanged(TaskSkip::of(self::ALREADY_RECORDED, date: $this->when($recorded->recordedAt)));
        }

        $again = $recorded instanceof FileChecksum;
        if ($this->runOptions->isDryRun()) {
            return Result::successWithObject(
                (new ProcessOutcomeBuilder())->markWouldChange()->report(FileReport::summary($again ? 'Would record the checksum again' : 'Would record the checksum'))->build(),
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

        $written = $this->checksums->record($mediaFileId, $reading);
        if ($written->isFailure()) {
            return Result::databaseFailure('Could not record the checksum')->withCause($written);
        }

        $report = FileReport::summary($again ? 'Recorded the checksum again' : 'Recorded the checksum')
            ->withDetail(FileReportDetail::text(sprintf('XXH128 %s, %s', $reading->checksum, (new ByteFormatter())->format($reading->fileSize))));
        if ($recorded instanceof FileChecksum) {
            $report = $report->withDetail(FileReportDetail::text($recorded->describes($reading->fileSize, $reading->fileMtime)
                ? sprintf(NameMark::fromStars('*Record Unchanged Files Again* is on, and it replaced the checksum recorded on %s, XXH128 %s.'), $this->when($recorded->recordedAt), $recorded->checksum)
                : 'The size or modified time changed since the checksum recorded on ' . $this->when($recorded->recordedAt) . '.'));
        }

        return Result::successWithObject(
            (new ProcessOutcomeBuilder())
                ->recordMetadataChange(MetadataChangeFact::checksumRecorded($reading->kind, $reading->checksum))
                ->report($report)
                ->build(),
            'Recorded the checksum.',
            LogLevel::Verbose,
        );
    }
}
