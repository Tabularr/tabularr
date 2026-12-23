<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Config\Config;
use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\SchemaMigrator;
use App\Core\Database\RuntimeDatabase;
use App\Core\Database\Schema\CacheSchema;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Library\Exclusions\ScanExclusionPolicyFactory;
use App\Library\Identity\PeopleRepository;
use App\MediaServer\Repositories\MediaServerEntryRepository;
use App\MediaServer\Repositories\MediaServerFileRepository;
use App\MediaServer\Repositories\MediaServerLibraryRepository;
use App\MediaServer\Repositories\MediaServerSweepRepository;
use App\MediaServer\Repositories\MediaServerTagRepository;
use App\MediaServer\Repositories\MediaServerTargetRepository;
use App\MediaServer\Repositories\MediaServerTitleRepository;
use App\MediaServer\Repositories\MediaServerVolumeRepository;
use Tests\Support\Tasks\MigratedDatabaseFiles;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * A migrated temporary main database with the media-server satellite repositories and
 * `PeopleRepository` built on it, for the repository tests. Call
 * {@see setUpSatelliteDatabase()} from `setUp()`.
 */
trait MediaServerSatelliteDatabase
{
    use CreatesTemporaryDirectories;

    private string $satelliteDbDir;

    private ?MainDatabase $satelliteMainDatabase = null;

    private function setUpSatelliteDatabase(): void
    {
        $this->satelliteDbDir = $this->createTemporaryDirectory('msrepo');
        MigratedDatabaseFiles::putInto($this->satelliteDbDir, 'main alone');
        $taskDb = self::createStub(RuntimeDatabase::class);
        $taskDb->method('ensureAttached')->willReturn(Result::success('attached.', LogLevel::Debug)->withCategory('RuntimeDatabase'));
        $cacheDb = self::createStub(CacheSchema::class);
        $cacheDb->method('ensure')->willReturn(Result::success('ensured.', LogLevel::Debug)->withCategory('CacheSchema'));

        (new SchemaMigrator(new \App\Core\Utils\SystemMonotonicClock(), $this->mainDatabase(), self::createStub(LoggerInterface::class), $taskDb, $cacheDb, MigrationStates::temporary(), MigrationStates::temporaryLock()))->migrate();
        MigratedDatabaseFiles::keep($this->satelliteDbDir, $this->db(), 'main alone');
    }

    /**
     * The test's one main database, shared by every repository as the container shares it,
     * so the connection's TEMP tables are the same for all of them.
     */
    private function mainDatabase(): MainDatabase
    {
        if ($this->satelliteMainDatabase === null) {
            $config = self::createStub(Config::class);
            $config->method('getDbDir')->willReturn($this->satelliteDbDir);
            $this->satelliteMainDatabase = new MainDatabase(new \App\Core\Utils\SystemMonotonicClock(), $config, self::createStub(LoggerInterface::class));
        }

        return $this->satelliteMainDatabase;
    }

    private function db(): SqliteConnection
    {
        return $this->mainDatabase()->getDb();
    }

    private function rowCount(string $sql): int
    {
        return (int) $this->db()->querySingle($sql);
    }

    private function scalar(string $sql): string
    {
        $v = $this->db()->querySingle($sql);
        return is_scalar($v) ? (string) $v : '';
    }

    private function titles(): MediaServerTitleRepository
    {
        return new MediaServerTitleRepository($this->mainDatabase(), new SqliteRunnerFactory(), self::createStub(LoggerInterface::class));
    }

    private function volumes(): MediaServerVolumeRepository
    {
        return new MediaServerVolumeRepository($this->mainDatabase(), new SqliteRunnerFactory(), self::createStub(LoggerInterface::class));
    }

    private function entries(): MediaServerEntryRepository
    {
        return new MediaServerEntryRepository($this->mainDatabase(), new SqliteRunnerFactory(), self::createStub(LoggerInterface::class));
    }

    private function files(): MediaServerFileRepository
    {
        return new MediaServerFileRepository($this->mainDatabase(), new SqliteRunnerFactory(), self::createStub(LoggerInterface::class));
    }

    private function tags(): MediaServerTagRepository
    {
        return new MediaServerTagRepository($this->mainDatabase(), new SqliteRunnerFactory(), self::createStub(LoggerInterface::class));
    }

    private function libraries(): MediaServerLibraryRepository
    {
        return new MediaServerLibraryRepository($this->mainDatabase(), new SqliteRunnerFactory(), self::createStub(LoggerInterface::class));
    }

    /** @phpstan-impure */
    private function sweeps(): MediaServerSweepRepository
    {
        return new MediaServerSweepRepository($this->mainDatabase(), new SqliteRunnerFactory(), self::createStub(LoggerInterface::class));
    }

    private function targets(): MediaServerTargetRepository
    {
        return new MediaServerTargetRepository($this->mainDatabase(), new SqliteRunnerFactory(), self::createStub(LoggerInterface::class), self::createStub(ScanExclusionPolicyFactory::class));
    }

    /** The target repository with every library at a live library's size, see {@see LargeLibraryTargetRepository}. */
    private function largeLibraryTargets(): LargeLibraryTargetRepository
    {
        return new LargeLibraryTargetRepository($this->mainDatabase(), new SqliteRunnerFactory(), self::createStub(LoggerInterface::class), self::createStub(ScanExclusionPolicyFactory::class));
    }

    private function people(): PeopleRepository
    {
        return new PeopleRepository($this->mainDatabase(), new SqliteRunnerFactory(), self::createStub(LoggerInterface::class));
    }

    /**
     * Seeds the canonical identity chain for a title: title, volume, entry, item and file.
     */
    private function seedTitleChain(int $titleId, string $titlePath, string $filePath): void
    {
        $now = '2026-07-10 00:00:00';
        $db = $this->db();
        $db->exec("INSERT INTO media_titles (id, title_path, created_at, updated_at) VALUES ({$titleId}, '{$titlePath}', '{$now}', '{$now}')");
        $db->exec("INSERT INTO media_volumes (media_title_id, number, created_at, updated_at) VALUES ({$titleId}, 1, '{$now}', '{$now}')");
        $db->exec("INSERT INTO media_entries (media_volume_id, media_title_id, number, created_at, updated_at) VALUES ((SELECT id FROM media_volumes WHERE media_title_id = {$titleId} LIMIT 1), {$titleId}, 1, '{$now}', '{$now}')");
        $db->exec("INSERT INTO media_items (media_title_id, part_number, created_at, updated_at) VALUES ({$titleId}, 1, '{$now}', '{$now}')");
        $filename = basename($filePath);
        $ext = pathinfo($filename, PATHINFO_EXTENSION);
        $db->exec("INSERT INTO media_files (media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at) VALUES ((SELECT id FROM media_items WHERE media_title_id = {$titleId} LIMIT 1), '{$filePath}', '{$filename}', '{$ext}', 1, 1, '{$now}')");
    }
}
