<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Batch\Processors;

use App\Core\Process\ProcessIdentity;
use App\Core\Utils\ResultHandler;
use App\Library\Rename\OwedRenameNote;
use App\MediaManager\FileRecords\FileRecordDetails;
use App\MediaManager\FileRecords\KeptFileRecords;
use App\MediaManager\FileRecords\ManagedFileRecord;
use App\MediaManager\FileRecords\OwedFileRecord;
use App\MediaManager\FileRecords\RenamedFilePlace;
use App\MediaManager\MediaManagerChangeSink;
use App\Tasks\Batch\Processors\StoppedFileRecord;
use App\Tasks\Batch\Processors\StoppedFileRecords;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\MediaManager\OwedFileRecordsFactory;

/** The details of files that a run renamed and did not give back reach their media manager with nobody starting anything. */
final class StoppedFileRecordsTest extends TestCase
{
    private OwedFileRecordsFactory $owed;
    private KeptFileRecords&MockObject $records;
    private MediaManagerChangeSink&MockObject $mediaManagers;

    #[\Override]
    protected function setUp(): void
    {
        $this->owed = new OwedFileRecordsFactory();
        $this->records = $this->createMock(KeptFileRecords::class);
        $this->records->method('managerOf')->willReturn('Lab Sonarr');
        $this->records->method('isLeft')->willReturnCallback(static fn(OwedFileRecord $row): bool => $row->writer->pid !== 1);
        $this->mediaManagers = $this->createMock(MediaManagerChangeSink::class);
    }

    public function testEachTitleIsScannedAndItsFilesGetTheirRecordsOnce(): void
    {
        $this->written('/tv/A', 'E01', new OwedRenameNote(asks: true));
        $this->written('/tv/A', 'E02', new OwedRenameNote(asks: true));
        $this->written('/tv/B', 'E01', new OwedRenameNote(asks: true));
        $calls = [];
        $this->mediaManagers->expects(self::exactly(2))->method('afterInPlaceChange')->willReturnCallback(static function (array $paths) use (&$calls): void {
            self::assertCount(1, $paths);
            $calls[] = 'library scan of ' . (is_string($paths[0] ?? null) ? $paths[0] : '');
        });
        $this->records->expects(self::exactly(2))->method('settle')->willReturnCallback(static function (string $title) use (&$calls): null {
            $calls[] = 'records of ' . $title;

            return null;
        });
        $this->records->expects(self::never())->method('leave');

        $done = $this->finish();

        self::assertSame(['library scan of /tv/A', 'records of /tv/A', 'library scan of /tv/B', 'records of /tv/B'], $calls);
        self::assertEquals([new StoppedFileRecord('Lab Sonarr', 'A', 2, null, true), new StoppedFileRecord('Lab Sonarr', 'B', 1, null, true)], $done);
    }

    public function testATitleOfARunThatAsksNobodyToRescanIsNotScanned(): void
    {
        $this->written('/tv/A', 'E01', new OwedRenameNote(asks: false));
        $this->mediaManagers->expects(self::never())->method('afterInPlaceChange');
        $this->records->expects(self::once())->method('settle')->willReturn(null);

        self::assertCount(1, $this->finish());
    }

    public function testWhatIsNotDueAndWhatARunIsAtWorkOnWaits(): void
    {
        $this->written('/tv/A', 'E01', new OwedRenameNote(), new ProcessIdentity(1, 'live'));
        $waiting = $this->written('/tv/B', 'E01', new OwedRenameNote());
        self::assertTrue($this->owed->repository->rows->waits($waiting, new OwedRenameNote(), 'Lab Sonarr did not answer', 100)->isSuccess());
        $this->records->expects(self::never())->method('settle');
        $this->mediaManagers->expects(self::never())->method('afterInPlaceChange');

        self::assertSame([], $this->finish(now: 101));
    }

    /** A Sonarr that is away for days is told of once, so the task's line does not repeat itself. */
    public function testAReasonIsNewsTheFirstTime(): void
    {
        $id = $this->written('/tv/A', 'E01', new OwedRenameNote(asks: false));
        $this->mediaManagers->expects(self::never())->method('afterInPlaceChange');
        $this->records->expects(self::exactly(2))->method('settle')->willReturn('Lab Sonarr did not answer');
        $this->records->expects(self::exactly(2))->method('leave')->with('/tv/A', 'Lab Sonarr did not answer');

        self::assertEquals([new StoppedFileRecord('Lab Sonarr', 'A', 1, 'Lab Sonarr did not answer', true)], $this->finish());

        self::assertTrue($this->owed->repository->rows->waits($id, new OwedRenameNote(), 'Lab Sonarr did not answer', 1)->isSuccess());
        self::assertEquals([new StoppedFileRecord('Lab Sonarr', 'A', 1, 'Lab Sonarr did not answer', false)], $this->finish());
    }

    /** @return list<StoppedFileRecord> */
    private function finish(int $now = 1_800_000_000): array
    {
        return (new StoppedFileRecords($this->owed->repository, $this->records, $this->mediaManagers, new ResultHandler(new SpyLogger())))->finish($now);
    }

    private function written(string $title, string $name, OwedRenameNote $note, ?ProcessIdentity $writer = null): int
    {
        $before = array_column($this->rows(), 'id');
        self::assertTrue($this->owed->repository->write([new OwedFileRecord(
            0,
            $title,
            $title . '/' . $name . '.mkv',
            $title . '/New ' . $name . '.mkv',
            RenamedFilePlace::Held,
            1,
            7,
            ['size' => 1, 'mtime' => 1, 'inode' => 1],
            new ManagedFileRecord(5, [1], new FileRecordDetails()),
            writer: $writer ?? ProcessIdentity::none(),
            note: $note,
        )])->isSuccess());

        return array_values(array_diff(array_column($this->rows(), 'id'), $before))[0];
    }

    /** @return list<OwedFileRecord> */
    private function rows(): array
    {
        return $this->owed->repository->all()->getValue();
    }
}
