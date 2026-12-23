<?php

declare(strict_types=1);

namespace App\Tasks\User\Check;

use App\Config\Config;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Models\WorkStop;
use App\Core\Utils\Cast;
use App\Core\Utils\DateFormatter;
use App\Core\Utils\ResultHandler;
use App\Library\Checksums\ChecksumReading;
use App\Library\Checksums\ChecksumReadLimits;
use App\Library\Checksums\FileChecksumReader;
use App\Library\Checksums\FileChecksumRepository;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\Tasks\Batch\Processors\AbstractBatchProcessor;
use App\Tasks\Batch\Results\SkipReason;
use App\Tasks\Execution\TaskRunOptions;

/**
 * What Record File Checksums and Check Files Against Checksums share: the files they take, the
 * speed limit on their reads, and the read itself, which ends when the run is stopped or a time
 * limit passes.
 *
 * Both read every byte of each file, so a run takes about as long as copying the files once. On
 * a lab guest a file came off a local disk at 70 to 530 MB/s and off a network share at 28 to
 * 61 MB/s, while XXH128 used about 0.6 s of processor time for 4.8 GB, so the disk sets the pace.
 * Each run reads one file at a time, the read holds about 4 MB of memory, and Read Speed Limit
 * keeps it from taking the whole disk from a player on a machine that streams from the same one.
 */
abstract class AbstractChecksumTask extends AbstractBatchProcessor
{
    /** The files both tasks take: every kind of media file, and subtitles beside them. */
    public const array DEFAULT_EXTENSIONS = ['@video', '@audio', '@disc', '@subtitle'];

    public const string OPTION_SPEED_LIMIT = 'read_speed_limit';

    /** No limit, because the disk's own speed is the fastest a run can be. */
    public const int DEFAULT_SPEED_LIMIT = 0;

    /**
     * A read gets four hours a file, because a 100 GB file read at 7 MB/s, a share over a slow
     * network or a low Read Speed Limit, takes that long, and a read that stops partway records
     * nothing.
     */
    public const int DEFAULT_FILE_TIME_LIMIT_SECONDS = 14_400;

    /** The field of Read Speed Limit both tasks declare. */
    public const array SPEED_LIMIT_FIELD = [
        'key'         => self::OPTION_SPEED_LIMIT,
        'type'        => 'number',
        'label'       => 'Read Speed Limit',
        'description' => 'Each file is read no faster than this, so a player that streams from the same disk keeps its share of it. 0 reads as fast as the disk allows.',
        'min'         => 0,
        'unit'        => 'MB/s',
        'zero_label'  => \App\Tasks\Execution\Models\MasterOptions::UNLIMITED_LABEL,
    ];

    #[SkipReason(when: 'The file is in no library, or no library scan has read it yet, so Tabularr has no record of the file to keep its checksum with.', blocked: true)]
    protected const string NOT_IN_LIBRARY = 'No library scan has read the file yet';

    #[SkipReason(when: 'The file\'s size or modified time changed while it was read, because another program was writing it, so the checksum describes no one version of it.', blocked: true)]
    protected const string CHANGED_WHILE_READ = 'The file changed while it was read';

    public function __construct(
        Config $config,
        LoggerInterface $logger,
        ResultHandler $resultHandler,
        protected readonly FileChecksumReader $reader,
        protected readonly FileChecksumRepository $checksums,
        protected readonly TaskRunOptions $taskRunOptions,
        protected readonly DateFormatter $dates,
    ) {
        parent::__construct($config, $logger, $resultHandler);
    }

    /**
     * Reads the file's checksum. The run's row names the file from the moment the read starts, so a
     * Cancel that ends the worker in its first seconds leaves the file as the one in work.
     *
     * @return Result<ChecksumReading>
     */
    protected function readChecksum(TaskRunFile $taskRunFile): Result
    {
        $this->batchInWork()?->getProgressListener()->onFileReadStarted();

        return $this->reader->read($taskRunFile->getRealPath(), $this->readLimits($taskRunFile));
    }

    /**
     * How the read of this file may go: the run's speed limit in bytes a second, a stop when
     * the run is stopped or a time limit passes, and the bytes read so far on the run's row.
     */
    private function readLimits(TaskRunFile $taskRunFile): ChecksumReadLimits
    {
        $megabytes = max(0, Cast::toInt($this->taskRunOptions->get(self::OPTION_SPEED_LIMIT, self::DEFAULT_SPEED_LIMIT), self::DEFAULT_SPEED_LIMIT));
        $deadline = $this->currentDeadline();
        $progress = $this->transferOptions('checksum-read', $taskRunFile->getRealPath())->progressCallback();

        return new ChecksumReadLimits(
            bytesPerSecond: $megabytes * 1_000_000,
            stop: static fn(): ?WorkStop => $deadline?->stopNow(),
            progress: static function (int $done, int $total) use ($progress): void {
                if ($progress !== null) {
                    $progress($done, $total);
                }
            },
        );
    }

    /** A moment the database holds, as a report shows it. */
    protected function when(?string $stored): string
    {
        return $this->dates->absolute($stored);
    }
}
