<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\User\Check;

use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\MonotonicClock;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Library\Checksums\ChecksumReading;
use App\Library\Checksums\FileChecksumReader;
use App\Tasks\Batch\Contracts\BatchProgressListener;
use App\Tasks\Batch\Models\BatchContext;
use App\Tasks\Batch\Results\ItemResolution;
use App\Tasks\Batch\Results\MetadataChangeKind;
use App\Tasks\Contracts\Task;
use App\Tasks\User\Check\CheckFilesAgainstChecksums;
use App\Tasks\User\Check\RecordFileChecksums;
use Tests\Support\Checksums\ChecksumTaskDatabaseTest;
use Tests\Support\Tasks\ProvidesStoppableDeadline;

/**
 * Record File Checksums reads a file and records its checksum with its size and modified time,
 * leaves a file whose checksum still describes it, so damage it took since is never recorded as
 * its right bytes, and records a file again only when its size or modified time changed or the
 * person turned Record Unchanged Files Again on.
 */
final class RecordFileChecksumsTest extends ChecksumTaskDatabaseTest
{
    use ProvidesStoppableDeadline;

    public function testAFileIsReadAndItsChecksumRecordedWithItsSizeAndTime(): void
    {
        $path = $this->videoFile(10, 'S01E01.mkv', str_repeat('frame', 1000), 1_700_000_100);

        $outcome = self::outcome($this->task(RecordFileChecksums::class)->processItem($this->runFile($path, 10)));

        self::assertSame(ItemResolution::Evaluated, $outcome->resolution);
        self::assertTrue($outcome->changed);
        self::assertCount(1, $outcome->metadataChanges);
        self::assertSame(MetadataChangeKind::ChecksumRecorded, $outcome->metadataChanges[0]->kind);
        self::assertSame('xxh128 ' . hash_file('xxh128', $path), $outcome->metadataChanges[0]->detail);
        self::assertSame('Recorded the checksum', $outcome->report?->summary);
        $checksum = $this->checksumOf(10);
        self::assertSame([hash_file('xxh128', $path), 5000, 1_700_000_100], [$checksum?->checksum, $checksum?->fileSize, $checksum?->fileMtime]);
    }

    public function testAFileWhoseChecksumStillDescribesItIsNotReadAgain(): void
    {
        $path = $this->videoFile(10, 'S01E01.mkv', str_repeat('frame', 1000));
        self::outcome($this->task(RecordFileChecksums::class)->processItem($this->runFile($path, 10)));
        $first = hash_file('xxh128', $path);
        $this->damage($path);

        $outcome = self::outcome($this->task(RecordFileChecksums::class)->processItem($this->runFile($path, 10)));

        self::assertFalse($outcome->changed);
        self::assertSame(ItemResolution::Evaluated, $outcome->resolution);
        self::assertStringStartsWith('Its checksum was recorded on ', (string) $outcome->report?->summary);
        self::assertSame($first, $this->checksumOf(10)?->checksum, 'the damage is not recorded as the right bytes');
    }

    public function testAFileWhoseTimeChangedIsRecordedAgain(): void
    {
        $path = $this->videoFile(10, 'S01E01.mkv', str_repeat('frame', 1000));
        self::outcome($this->task(RecordFileChecksums::class)->processItem($this->runFile($path, 10)));
        file_put_contents($path, str_repeat('other', 1000));
        touch($path, 1_700_000_500);

        $outcome = self::outcome($this->task(RecordFileChecksums::class)->processItem($this->runFile($path, 10)));

        self::assertTrue($outcome->changed);
        self::assertSame('Recorded the checksum again', $outcome->report?->summary);
        self::assertSame([hash_file('xxh128', $path), 1_700_000_500], [$this->checksumOf(10)?->checksum, $this->checksumOf(10)?->fileMtime]);
    }

    public function testRecordUnchangedFilesAgainTakesTheBytesAsTheyAreNow(): void
    {
        $path = $this->videoFile(10, 'S01E01.mkv', str_repeat('frame', 1000));
        self::outcome($this->task(RecordFileChecksums::class)->processItem($this->runFile($path, 10)));
        $this->damage($path);

        $outcome = self::outcome($this->task(RecordFileChecksums::class, [RecordFileChecksums::OPTION_REPLACE => true])->processItem($this->runFile($path, 10)));

        self::assertTrue($outcome->changed);
        self::assertSame(hash_file('xxh128', $path), $this->checksumOf(10)?->checksum);
        self::assertStringStartsWith(NameMark::fromStars('*Record Unchanged Files Again* is on'), $outcome->report?->details[1]->text ?? '');
    }

    public function testARenamedFileKeepsTheChecksumOfItsEarlierName(): void
    {
        $this->videoFile(10, 'old name.mkv', '', deletedReason: 'renamed');
        $path = $this->videoFile(11, 'S01E01.mkv', str_repeat('frame', 1000));
        self::assertTrue($this->checksums->record(10, new \App\Library\Checksums\ChecksumReading('xxh128', 'aaaa', 5000, 1_700_000_000))->isSuccess());

        $outcome = self::outcome($this->task(RecordFileChecksums::class)->processItem($this->runFile($path, 11)));

        self::assertFalse($outcome->changed);
        self::assertSame([['n' => 1]], $this->rows('SELECT COUNT(*) AS n FROM media_file_checksums'));
    }

    public function testAFileNoScanReadIsSkipped(): void
    {
        $path = $this->videoFile(10, 'S01E01.mkv', 'bytes');

        $outcome = self::outcome($this->task(RecordFileChecksums::class)->processItem($this->runFile($path, null)));

        self::assertSame(ItemResolution::Skipped, $outcome->resolution);
        self::assertSame('No library scan has read the file yet', $outcome->report?->summary);
    }

    public function testADryRunSaysWhatItWouldRecordAndRecordsNothing(): void
    {
        $path = $this->videoFile(10, 'S01E01.mkv', 'bytes');

        $outcome = self::outcome($this->task(RecordFileChecksums::class, dryRun: true)->processItem($this->runFile($path, 10)));

        self::assertTrue($outcome->wouldChange);
        self::assertFalse($outcome->changed);
        self::assertSame('Would record the checksum', $outcome->report?->summary);
        self::assertNull($this->checksumOf(10));
    }

    /**
     * A Stop pressed while either task reads a file ends the read, and the file is logged at Info with
     * the reason, because an Error would make an Events row for a stop a person asked for. A file that
     * cannot be read keeps its error.
     */
    public function testAStopInsideAReadIsNoError(): void
    {
        $path = $this->videoFile(5, 'one.mkv', 'bytes');
        self::assertTrue($this->checksums->record(5, new ChecksumReading(FileChecksumReader::KIND, hash('xxh128', 'bytes'), 5, 1_700_000_000, false))->isSuccess());
        foreach ([RecordFileChecksums::class => [RecordFileChecksums::OPTION_REPLACE => true], CheckFilesAgainstChecksums::class => []] as $class => $options) {
            $levels = [];
            $causes = [];
            $handler = self::createStub(ResultHandler::class);
            $handler->method('log')->willReturnCallback(static function (Result $result) use (&$levels, &$causes): void {
                $levels[$result->getMessage()] = $result->getLogLevel();
                $causes[] = $result->getCause()?->getMessage();
            });
            $clock = self::createStub(MonotonicClock::class);
            $now = 0.0;
            $clock->method('now')->willReturnCallback(static function () use (&$now): float {
                return $now += 2.0;
            });
            $asked = 0;
            $file = $this->runFile($path, 5);
            $batch = new BatchContext([$file]);
            // The loop asks once before the file, so the second answer reaches the read itself.
            $batch->setDeadline($this->deadlineOfAJob($clock, static function () use (&$asked): bool {
                return ++$asked > 1;
            }));

            $this->task($class, $options, handler: $handler)->processBatch($batch);

            self::assertSame(LogLevel::Info, $levels["Could not read the file's checksum"] ?? null, $class);
            self::assertContains('The checksum read stopped before the end of the file', $causes, $class);
            self::assertTrue($batch->isNotReached($file), $class . ': the run was canceled while it worked on the file, which did not fail');
        }

        $missing = $this->runFile($this->dir . '/missing.mkv', 5);
        $failed = $this->task(RecordFileChecksums::class, [RecordFileChecksums::OPTION_REPLACE => true])->processItem($missing);
        self::assertTrue($failed->isFailure());
        self::assertSame(LogLevel::Error, $failed->getLogLevel(), 'a file that cannot be read is an error');
    }

    /**
     * The run's row names the file as its read starts, so a Cancel that ends the worker in the first
     * seconds of a long read leaves the file as the one in work, not as one the run never reached. A
     * file that needs no read asks for no write.
     */
    public function testTheFileIsNamedOnTheRunAsItsReadStarts(): void
    {
        $calls = [];
        $listener = self::createStub(BatchProgressListener::class);
        $listener->method('onItemStarted')->willReturnCallback(static function (int $mediaFileId) use (&$calls): void {
            $calls[] = 'started ' . $mediaFileId;
        });
        $listener->method('onFileReadStarted')->willReturnCallback(static function () use (&$calls): void {
            $calls[] = 'reads it';
        });
        $recorded = $this->videoFile(5, 'one.mkv', 'bytes');
        self::assertTrue($this->checksums->record(5, new ChecksumReading(FileChecksumReader::KIND, hash('xxh128', 'bytes'), 5, 1_700_000_000, false))->isSuccess());
        $batch = new BatchContext([$this->runFile($recorded, 5), $this->runFile($this->videoFile(6, 'two.mkv', 'other bytes'), 6)]);
        $batch->setProgressListener($listener);

        $this->task(RecordFileChecksums::class)->processBatch($batch);

        self::assertSame(['started 5', 'started 6', 'reads it'], $calls);
    }

    public function testTheDefaultsDoWhatTheNameSays(): void
    {
        $task = (new \ReflectionClass(RecordFileChecksums::class))->getAttributes(Task::class)[0]->newInstance();

        self::assertFalse($task->writesFiles);
        self::assertFalse($task->mutatesFiles);
        self::assertSame(['@video', '@audio', '@disc', '@subtitle'], $task->defaults['include_extensions']);
        self::assertFalse($task->defaults[RecordFileChecksums::OPTION_REPLACE]);
        self::assertSame(0, $task->defaults[RecordFileChecksums::OPTION_SPEED_LIMIT]);
        self::assertSame(14_400, $task->defaults['file_time_limit_seconds']);
        $replace = array_values(array_filter($task->optionsSchema, static fn(mixed $f): bool => is_array($f) && $f['key'] === RecordFileChecksums::OPTION_REPLACE));
        self::assertTrue($replace[0]['folded'] ?? false, 'an option that records damage as right sits in Advanced');
    }
}
