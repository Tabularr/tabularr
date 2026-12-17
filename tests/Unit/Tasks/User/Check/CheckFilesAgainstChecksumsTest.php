<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\User\Check;

use App\Library\Checksums\ChecksumReading;
use App\Library\Checksums\FileChecksumReader;
use App\Tasks\Batch\Results\ItemResolution;
use App\Tasks\Contracts\Task;
use App\Tasks\User\Check\CheckFilesAgainstChecksums;
use App\Tasks\User\Check\RecordFileChecksums;
use Tests\Support\Checksums\ChecksumTaskDatabaseTest;
use Tests\Support\Clock\SettableMonotonicClock;

/**
 * Check Files Against Checksums lists a file whose bytes changed while its size and modified
 * time stayed as recorded as Damaged, a file whose size or time changed as Changed without
 * reading it, and the rest as Intact, and leaves a file with no checksum or one found intact
 * within Check Again After.
 */
final class CheckFilesAgainstChecksumsTest extends ChecksumTaskDatabaseTest
{
    private function recorded(int $id, string $path): void
    {
        self::outcome($this->task(RecordFileChecksums::class)->processItem($this->runFile($path, $id)));
    }

    public function testAFileWithItsRecordedBytesIsIntactAndNotedAsChecked(): void
    {
        $path = $this->videoFile(10, 'S01E01.mkv', str_repeat('frame', 1000));
        $this->recorded(10, $path);

        $outcome = self::outcome($this->task(CheckFilesAgainstChecksums::class)->processItem($this->runFile($path, 10)));

        self::assertSame(ItemResolution::Evaluated, $outcome->resolution);
        self::assertFalse($outcome->matched);
        self::assertStringStartsWith('The bytes match the checksum recorded on ', (string) $outcome->report?->summary);
        self::assertNotNull($this->checksumOf(10)?->checkedAt);
    }

    public function testBytesThatChangedWhileTheSizeAndTimeStayedAreDamage(): void
    {
        $path = $this->videoFile(10, 'S01E01.mkv', str_repeat('frame', 1000));
        $this->recorded(10, $path);
        $recorded = (string) $this->checksumOf(10)?->checksum;
        $this->damage($path);

        $outcome = self::outcome($this->task(CheckFilesAgainstChecksums::class)->processItem($this->runFile($path, 10)));

        self::assertTrue($outcome->matched);
        self::assertSame('The bytes changed while the size and modified time stayed the same', $outcome->report?->summary);
        self::assertStringContainsString($recorded, $outcome->report?->details[0]->text ?? '');
        self::assertStringContainsString((string) hash_file('xxh128', $path), $outcome->report?->details[0]->text ?? '');
        self::assertNull($this->checksumOf(10)?->checkedAt, 'damage is not noted as a check that found the bytes');
        self::assertSame($recorded, $this->checksumOf(10)?->checksum);
    }

    public function testAFileWhoseSizeAndTimeChangedIsChangedAndNotDamaged(): void
    {
        $path = $this->videoFile(10, 'S01E01.mkv', str_repeat('frame', 1000));
        $this->recorded(10, $path);
        file_put_contents($path, str_repeat('upgrade', 1000));
        touch($path, 1_700_000_900);
        // Under a speed limit every read waits for its first piece, so a wait is a read.
        $waits = 0;
        $clock = new SettableMonotonicClock();
        $this->reader = new FileChecksumReader($clock, static function (int $microseconds) use ($clock, &$waits): void {
            $waits++;
            $clock->advance($microseconds / 1_000_000);
        });

        $outcome = self::outcome($this->task(CheckFilesAgainstChecksums::class, [CheckFilesAgainstChecksums::OPTION_SPEED_LIMIT => 1])->processItem($this->runFile($path, 10)));

        self::assertSame(0, $waits, 'the size and time tell the change apart, so the file is not read');

        self::assertFalse($outcome->matched);
        self::assertSame(ItemResolution::Evaluated, $outcome->resolution);
        self::assertStringStartsWith('Changed since its checksum was recorded on ', (string) $outcome->report?->summary);
        self::assertSame('The size was 4.88 KB and is now 6.84 KB.', $outcome->report?->details[0]->text);
        self::assertStringStartsWith('The modified time was 2023-11-14 22:13', $outcome->report?->details[1]->text ?? '');
    }

    public function testASizeThatRoundsTheSameIsGivenInBytes(): void
    {
        $path = $this->videoFile(10, 'S01E01.mkv', str_repeat('frame', 1_000_000));
        $this->recorded(10, $path);
        file_put_contents($path, 'tag', FILE_APPEND);
        touch($path, 1_700_000_900);

        $outcome = self::outcome($this->task(CheckFilesAgainstChecksums::class)->processItem($this->runFile($path, 10)));

        self::assertSame('The size was 5,000,000 bytes and is now 5,000,003 bytes.', $outcome->report?->details[0]->text);
    }

    public function testARenamedFileIsCheckedAgainstTheChecksumOfItsEarlierName(): void
    {
        $this->videoFile(10, 'old name.mkv', '', deletedReason: 'renamed');
        $path = $this->videoFile(11, 'S01E01.mkv', str_repeat('frame', 1000));
        self::assertTrue($this->checksums->record(10, new ChecksumReading('xxh128', (string) hash_file('xxh128', $path), 5000, 1_700_000_000))->isSuccess());

        $outcome = self::outcome($this->task(CheckFilesAgainstChecksums::class)->processItem($this->runFile($path, 11)));

        self::assertFalse($outcome->matched);
        self::assertStringStartsWith('The bytes match', (string) $outcome->report?->summary);
        self::assertNotNull($this->checksumOf(11)?->checkedAt);
    }

    public function testAFileWithNoChecksumIsSkipped(): void
    {
        $path = $this->videoFile(10, 'S01E01.mkv', 'bytes');

        $outcome = self::outcome($this->task(CheckFilesAgainstChecksums::class)->processItem($this->runFile($path, 10)));

        self::assertSame(ItemResolution::Skipped, $outcome->resolution);
        self::assertSame('No checksum is recorded for the file', $outcome->report?->summary);
    }

    public function testCheckAgainAfterLeavesAFileFoundIntactWithinItsDays(): void
    {
        $path = $this->videoFile(10, 'S01E01.mkv', str_repeat('frame', 1000));
        $this->recorded(10, $path);
        self::assertTrue($this->checksums->markChecked(10)->isSuccess());

        $within = self::outcome($this->task(CheckFilesAgainstChecksums::class, [CheckFilesAgainstChecksums::OPTION_CHECK_AGAIN => 30])->processItem($this->runFile($path, 10)));
        self::assertSame(ItemResolution::Skipped, $within->resolution);
        self::assertStringStartsWith('A check found it intact on ', (string) $within->report?->summary);

        $this->exec("UPDATE media_file_checksums SET checked_at = '2000-01-01 00:00:00'");
        $past = self::outcome($this->task(CheckFilesAgainstChecksums::class, [CheckFilesAgainstChecksums::OPTION_CHECK_AGAIN => 30])->processItem($this->runFile($path, 10)));
        self::assertSame(ItemResolution::Evaluated, $past->resolution);

        $every = self::outcome($this->task(CheckFilesAgainstChecksums::class)->processItem($this->runFile($path, 10)));
        self::assertSame(ItemResolution::Evaluated, $every->resolution, 'at 0 every run checks every file');
    }

    public function testADryRunReadsNothing(): void
    {
        $path = $this->videoFile(10, 'S01E01.mkv', str_repeat('frame', 1000));
        $this->recorded(10, $path);
        $this->damage($path);

        $outcome = self::outcome($this->task(CheckFilesAgainstChecksums::class, dryRun: true)->processItem($this->runFile($path, 10)));

        self::assertTrue($outcome->wouldChange);
        self::assertFalse($outcome->matched);
        self::assertSame('Would check the file against its checksum', $outcome->report?->summary);
    }

    public function testTheDefaultsDoWhatTheNameSays(): void
    {
        $task = (new \ReflectionClass(CheckFilesAgainstChecksums::class))->getAttributes(Task::class)[0]->newInstance();

        self::assertFalse($task->writesFiles);
        self::assertFalse($task->mutatesFiles);
        self::assertFalse($task->defaults['skip_processed'], 'each run checks again what the last one checked');
        self::assertSame(0, $task->defaults[CheckFilesAgainstChecksums::OPTION_CHECK_AGAIN]);
        self::assertSame([RecordFileChecksums::class], $task->resultTasks);
        self::assertSame(['match' => 'Damaged', 'related' => 'Changed', 'not_match' => 'Intact'], $task->resultWords);
    }
}
