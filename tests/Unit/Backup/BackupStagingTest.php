<?php

declare(strict_types=1);

namespace Tests\Unit\Backup;

use App\Backup\BackupRoom;
use App\Backup\BackupStaging;
use App\Config\SettingsRegistry;
use App\Core\Database\SqliteConnection;
use App\Core\Files\PrivateDataFile;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\GzipFile;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

final class BackupStagingTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $dir;

    protected function setUp(): void
    {
        $this->dir = $this->createTemporaryDirectory('backup-staging');
    }

    /** @return iterable<string, array{bool}> */
    public static function shapes(): iterable
    {
        yield 'a compressed backup' => [true];
        yield 'a plain backup' => [false];
    }

    /**
     * A restore copies the backup beside the database before anything else, so a disk without
     * room for that copy is the reason the restore stops, and the person reads that the disk is
     * full and that nothing was changed, rather than that the backup could not be expanded.
     */
    #[DataProvider('shapes')]
    public function testARestoreWhoseDiskHasNoRoomForTheCopySaysTheDiskIsFull(bool $compressed): void
    {
        $backup = $this->backupFile($compressed);
        $staging = $this->dir . '/tabularr.db.restore-staging';
        $staged = new BackupStaging(self::createStub(LoggerInterface::class), new PrivateDataFile(), room: new BackupRoom(static fn(string $folder): float => 12_288.0));

        $result = $staged->materialiseSource($backup, $staging);

        self::assertTrue($result->isFailure());
        self::assertStringStartsWith(basename($backup) . ' was not restored, because the disk that holds the database is full.', $result->getMessage());
        self::assertStringContainsString(' has 12.00 KB free. Nothing was changed. Free up space on that disk and restore again.', $result->getMessage());
        self::assertFileDoesNotExist($staging);
    }

    /** The control: a disk with room stages the backup. */
    #[DataProvider('shapes')]
    public function testARestoreWhoseDiskHasRoomStagesTheBackup(bool $compressed): void
    {
        $backup = $this->backupFile($compressed);
        $staging = $this->dir . '/tabularr.db.restore-staging';
        $staged = new BackupStaging(self::createStub(LoggerInterface::class), new PrivateDataFile(), room: new BackupRoom(static fn(string $folder): float => 1e12));

        self::assertTrue($staged->materialiseSource($backup, $staging)->isSuccess());
        self::assertFileExists($staging);
    }

    private function backupFile(bool $compressed): string
    {
        $path = $this->dir . '/backup_v0.1.0_20261127_120000.db';
        $db = new SqliteConnection($path);
        $db->exec('CREATE TABLE media_files (id INTEGER PRIMARY KEY, file_path TEXT)');
        $db->exec("WITH RECURSIVE n(i) AS (SELECT 1 UNION ALL SELECT i + 1 FROM n WHERE i < 2000) INSERT INTO media_files (file_path) SELECT printf('/media/%d.mkv', i) FROM n");
        $db->close();
        if (!$compressed) {
            return $path;
        }
        self::assertTrue(GzipFile::compress($path, $path . GzipFile::SUFFIX, SettingsRegistry::ARCHIVE_COMPRESSION_LEVEL));
        unlink($path);

        return $path . GzipFile::SUFFIX;
    }
}
