<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\User\Check;

use App\Core\Utils\NameMark;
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
 * reading it, and the rest as Intact, and leaves a file with no checksum, one found intact within
 * Check Again After, or one only Tabularr's own tasks wrote since its checksum, naming the task.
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

    /**
     * A file a task of Tabularr rewrote after its checksum was recorded is named with the task and
     * the day, not Changed and not Damaged, and is left, so the run counts it apart.
     */
    public function testAFileATaskOfTabularrRewroteIsNamedWithTheTask(): void
    {
        $this->rewrittenByRemux();

        $outcome = self::outcome($this->task(CheckFilesAgainstChecksums::class)->processItem($this->runFile($this->dir . '/S01E01.mkv', 11)));

        self::assertSame(ItemResolution::Skipped, $outcome->resolution);
        self::assertFalse($outcome->matched);
        self::assertSame('Rewritten by Remux on 2026-12-20 09:00:00, after its checksum was recorded', NameMark::plain((string) $outcome->report?->summary));
        self::assertSame(NameMark::of('Remux'), substr((string) $outcome->report?->summary, strlen('Rewritten by '), strlen(NameMark::of('Remux'))), 'the task is named as a task');
    }

    /** A run that kept no task key still wrote the file itself, so Tabularr is named. */
    public function testARewriteOfNoKnownTaskNamesTabularr(): void
    {
        $this->rewrittenByRemux();
        $this->exec("UPDATE jobs SET task_key = 'gone-task'");
        $this->exec("UPDATE media_file_events SET task_key = 'gone-task'");

        $outcome = self::outcome($this->task(CheckFilesAgainstChecksums::class)->processItem($this->runFile($this->dir . '/S01E01.mkv', 11)));

        self::assertSame('Rewritten by Tabularr on 2026-12-20 09:00:00, after its checksum was recorded', $outcome->report?->summary);
    }

    /** A file another program renamed after Tabularr rewrote it holds the bytes Tabularr wrote, so the task is still named. */
    public function testARenameAfterTabularrsRewriteKeepsTheTasksName(): void
    {
        $this->rewrittenByRemux();
        $this->exec("UPDATE media_files SET deleted_at = '2026-12-20 10:00:00', deleted_reason = 'renamed' WHERE id = 11");
        rename($this->dir . '/S01E01.mkv', $this->dir . '/Show S01E01.mkv');
        $this->exec(sprintf(
            "INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at)
             VALUES (12, 1, '%s', 'Show S01E01.mkv', 'mkv', 7000, 1700000900, '2026-12-20 10:00:00')",
            \SQLite3::escapeString($this->dir . '/Show S01E01.mkv'),
        ));

        $outcome = self::outcome($this->task(CheckFilesAgainstChecksums::class)->processItem($this->runFile($this->dir . '/Show S01E01.mkv', 12)));

        self::assertSame(ItemResolution::Skipped, $outcome->resolution);
        self::assertStringStartsWith('Rewritten by Remux on ', NameMark::plain((string) $outcome->report?->summary));
    }

    /** A file another program wrote after Tabularr's rewrite, which no scan has read yet, is Changed. */
    public function testAWriteAfterTabularrsRewriteIsChanged(): void
    {
        $this->rewrittenByRemux();
        file_put_contents($this->dir . '/S01E01.mkv', 'tag', FILE_APPEND);
        touch($this->dir . '/S01E01.mkv', 1_700_001_000);

        $outcome = self::outcome($this->task(CheckFilesAgainstChecksums::class)->processItem($this->runFile($this->dir . '/S01E01.mkv', 11)));

        self::assertSame(ItemResolution::Evaluated, $outcome->resolution);
        self::assertStringStartsWith('Changed since its checksum was recorded on ', (string) $outcome->report?->summary);
    }

    /** A file another program changed before a task of Tabularr renamed it is Changed, because the rename wrote no bytes. */
    public function testAChangeBeforeTabularrsRenameIsChanged(): void
    {
        $path = $this->videoFile(10, 'S01E01.mkv', str_repeat('frame', 1000));
        $this->recorded(10, $path);
        $this->exec("UPDATE media_files SET deleted_at = '2026-12-19 08:00:00', deleted_reason = 'changed' WHERE id = 10");
        $this->videoFile(11, 'S01E01.mkv', str_repeat('upgrade', 1000), 1_700_000_900);
        $this->exec("UPDATE media_files SET deleted_at = '2026-12-20 09:00:00', deleted_reason = 'processed' WHERE id = 11");
        rename($path, $this->dir . '/Show S01E01.mkv');
        $this->exec(sprintf(
            "INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at)
             VALUES (12, 1, '%s', 'Show S01E01.mkv', 'mkv', 7000, 1700000900, '2026-12-20 09:00:00')",
            \SQLite3::escapeString($this->dir . '/Show S01E01.mkv'),
        ));
        $this->exec("INSERT INTO jobs (id, task_key, status, created_at) VALUES (6, 'remux-key', 'completed', '2026-12-20 09:00:00')");
        $this->exec("INSERT INTO media_file_events (media_file_id, new_media_file_id, job_id, task_key, kind, created_at) VALUES (11, 12, 6, 'remux-key', 'evaluated', '2026-12-20 09:00:00')");

        $outcome = self::outcome($this->task(CheckFilesAgainstChecksums::class)->processItem($this->runFile($this->dir . '/Show S01E01.mkv', 12)));

        self::assertSame(ItemResolution::Evaluated, $outcome->resolution);
        self::assertStringStartsWith('Changed since its checksum was recorded on ', (string) $outcome->report?->summary);
    }

    /**
     * Row 10 with its checksum recorded, then rewritten by a run of Remux on 2026-12-20 09:00:00
     * into row 11 at the same path, with other bytes and another modified time.
     */
    private function rewrittenByRemux(): void
    {
        $path = $this->videoFile(10, 'S01E01.mkv', str_repeat('frame', 1000));
        $this->recorded(10, $path);
        $this->exec("UPDATE media_files SET deleted_at = '2026-12-20 09:00:00', deleted_reason = 'processed' WHERE id = 10");
        $this->videoFile(11, 'S01E01.mkv', str_repeat('remuxed', 1000), 1_700_000_900);
        $this->exec("INSERT INTO jobs (id, task_key, status, created_at) VALUES (5, 'remux-key', 'completed', '2026-12-20 09:00:00')");
        $this->exec("INSERT INTO media_file_events (media_file_id, new_media_file_id, job_id, task_key, kind, created_at) VALUES (10, 11, 5, 'remux-key', 'evaluated', '2026-12-20 09:00:00')");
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
