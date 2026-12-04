<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Services;

use App\Core\Database\MainDatabase;
use App\Core\Database\RuntimeDatabase;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Library\Files\FileHistoryStorage;
use App\Library\Files\FileHistoryStorageRepository;
use App\Web\Models\DatabaseFileUsage;
use App\Web\Services\DatabaseStorageService;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The Settings to Database storage report.
 *
 * Measured against real files in a temp directory rather than a mocked
 * filesystem: what this code does is `is_file` + `filesize`, and a stub of those
 * would only assert that the test's own fake agrees with itself.
 */
final class DatabaseStorageServiceTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $dir = '';

    protected function setUp(): void
    {
        $this->dir = $this->createTemporaryDirectory('db-storage');
    }

    public function testMeasuresAFileAndItsWriteAheadLogSeparately(): void
    {
        file_put_contents($this->dir . '/main.db', str_repeat('x', 4096));
        file_put_contents($this->dir . '/main.db-wal', str_repeat('x', 1024));

        $usage = DatabaseFileUsage::measure('Main', $this->dir . '/main.db');

        self::assertTrue($usage->exists);
        self::assertSame(4096, $usage->bytes);
        self::assertSame(1024, $usage->walBytes);
        self::assertSame(5120, $usage->totalBytes());
    }

    public function testAShmSiblingIsNotCountedAsStoredData(): void
    {
        file_put_contents($this->dir . '/main.db', str_repeat('x', 100));
        file_put_contents($this->dir . '/main.db-shm', str_repeat('x', 32768));

        $usage = DatabaseFileUsage::measure('Main', $this->dir . '/main.db');

        self::assertSame(100, $usage->totalBytes());
    }

    /**
     * The freelist is read from an open connection rather than from the file, so it arrives
     * as an argument. It is part of `bytes`, not something added to it, which is what the
     * total below has to keep being.
     */
    public function testReclaimableSpaceIsCarriedAndNeverAddedToTheTotal(): void
    {
        file_put_contents($this->dir . '/main.db', str_repeat('x', 8192));

        $usage = DatabaseFileUsage::measure('Main', $this->dir . '/main.db', 4096);

        self::assertSame(4096, $usage->reclaimableBytes);
        self::assertSame(8192, $usage->bytes);
        self::assertSame(8192, $usage->totalBytes());
    }

    /**
     * Null and zero are different answers. Zero is a compact database, which is the state
     * Optimize Databases leaves behind. Null is no measurement at all, and the page has to
     * be able to say nothing rather than claim a compact file.
     */
    public function testAnUnmeasuredFreelistIsNullRatherThanZero(): void
    {
        file_put_contents($this->dir . '/main.db', str_repeat('x', 4096));

        self::assertNull(DatabaseFileUsage::measure('Main', $this->dir . '/main.db')->reclaimableBytes);
        self::assertSame(0, DatabaseFileUsage::measure('Main', $this->dir . '/main.db', 0)->reclaimableBytes);
    }

    public function testAMissingDatabaseIsReportedAsAbsentRatherThanZeroBytes(): void
    {
        // runtime.db does not exist until the first task runs. Reporting "0 B" for
        // it would read as an empty database rather than as no database.
        $usage = DatabaseFileUsage::measure('Tasks', $this->dir . '/never-created.db', 4096);

        self::assertFalse($usage->exists);
        self::assertSame(0, $usage->totalBytes());
        // A file that is not there has no free space inside it, whatever the connection said.
        self::assertNull($usage->reclaimableBytes);
    }

    public function testUsageAsksEachDatabaseForItsOwnPath(): void
    {
        file_put_contents($this->dir . '/tabularr.db', str_repeat('x', 2048));
        file_put_contents($this->dir . '/runtime.db', str_repeat('x', 512));
        file_put_contents($this->dir . '/runtime.db-wal', str_repeat('x', 256));

        $service = new DatabaseStorageService(
            $this->mainDatabaseAt($this->dir . '/tabularr.db'),
            $this->runtimeDatabaseAt($this->dir . '/runtime.db'),
            self::createStub(FileHistoryStorageRepository::class),
            self::createStub(\App\MediaInfo\History\MediaInfoSnapshotRepository::class),
            new \Tests\Support\MediaInfo\RecordingMediaInfoHistory(),
            new ResultHandler(self::createStub(LoggerInterface::class)),
        );

        $usage = $service->usage();

        self::assertCount(2, $usage);
        self::assertSame($this->dir . '/tabularr.db', $usage[0]->path);
        self::assertSame($this->dir . '/runtime.db', $usage[1]->path);
        // 2048 + 512 + 256. The write-ahead log counts towards the disk total
        // even though it is listed apart from the file it belongs to.
        self::assertSame(2816, $service->totalBytes($usage));
    }

    private function mainDatabaseAt(string $path): MainDatabase
    {
        $db = self::createStub(MainDatabase::class);
        $db->method('getDatabasePath')->willReturn($path);

        return $db;
    }

    public function testHistoryIsMeasuredAgainOnEachCardRefresh(): void
    {
        $before = new FileHistoryStorage(3, 1, 100, 30);
        $after = new FileHistoryStorage(4, 2, 200, 60);
        $repository = $this->createMock(FileHistoryStorageRepository::class);
        $repository->expects($this->exactly(2))->method('measure')->willReturnOnConsecutiveCalls(
            Result::successWithObject($before),
            Result::successWithObject($after),
        );
        $service = new DatabaseStorageService(
            $this->mainDatabaseAt('unused'),
            $this->runtimeDatabaseAt('unused'),
            $repository,
            self::createStub(\App\MediaInfo\History\MediaInfoSnapshotRepository::class),
            new \Tests\Support\MediaInfo\RecordingMediaInfoHistory(),
            new ResultHandler(self::createStub(LoggerInterface::class)),
        );

        self::assertSame($before, $service->fileHistory());
        self::assertSame($after, $service->fileHistory());
    }

    public function testAnUnavailableHistoryMeasurementIsLoggedAndRemainsUnknown(): void
    {
        $failure = Result::databaseFailure('History read failed.');
        $repository = self::createStub(FileHistoryStorageRepository::class);
        $repository->method('measure')->willReturn($failure);
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('log')->with(\App\Core\Models\LogLevel::Error, 'History read failed.');
        $service = new DatabaseStorageService(
            $this->mainDatabaseAt('unused'),
            $this->runtimeDatabaseAt('unused'),
            $repository,
            self::createStub(\App\MediaInfo\History\MediaInfoSnapshotRepository::class),
            new \Tests\Support\MediaInfo\RecordingMediaInfoHistory(),
            new ResultHandler($logger),
        );

        self::assertNull($service->fileHistory());
        self::assertTrue($failure->isHandled());
    }

    public function testMediaInfoHistoryIsMeasuredOnEachRefreshAndAFailureIsUnknown(): void
    {
        $measured = new \App\MediaInfo\History\MediaInfoSnapshotStorage(3, 2400, '2026-08-11 00:00:00');
        $failure = Result::databaseFailure('Snapshot read failed.');
        $snapshots = $this->createMock(\App\MediaInfo\History\MediaInfoSnapshotRepository::class);
        $snapshots->expects($this->exactly(2))->method('measure')->willReturnOnConsecutiveCalls(Result::successWithObject($measured), $failure);
        $service = new DatabaseStorageService(
            $this->mainDatabaseAt('unused'),
            $this->runtimeDatabaseAt('unused'),
            self::createStub(FileHistoryStorageRepository::class),
            $snapshots,
            new \Tests\Support\MediaInfo\RecordingMediaInfoHistory(),
            new ResultHandler(self::createStub(LoggerInterface::class)),
        );

        self::assertSame($measured, $service->mediaInfoHistory());
        self::assertNull($service->mediaInfoHistory());
        self::assertTrue($failure->isHandled());
        self::assertSame(90, $service->mediaInfoHistoryDays());
    }

    private function runtimeDatabaseAt(string $path): RuntimeDatabase
    {
        $db = self::createStub(RuntimeDatabase::class);
        $db->method('getDatabasePath')->willReturn($path);

        return $db;
    }
}
