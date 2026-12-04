<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Repositories;

use App\Core\Cache\CacheNamespace;
use App\Core\Cache\CacheVersionRepository;
use App\Core\Cache\VersionedCache;
use App\Core\Database\DatabaseEpoch;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Web\Repositories\FileExtensionCountRepository;
use PHPUnit\Framework\TestCase;

/** The live files' extensions, lowercase and most used first, through a real cache. */
final class FileExtensionCountRepositoryTest extends TestCase
{
    private SqliteConnection $db;
    private VersionedCache $cache;
    private FileExtensionCountRepository $repository;

    protected function setUp(): void
    {
        $this->db = new SqliteConnection(':memory:');
        $this->db->exec('CREATE TABLE media_files (id INTEGER PRIMARY KEY, file_extension TEXT, deleted_at TEXT)');
        $this->db->exec('CREATE INDEX idx_media_files_sort_file_extension ON media_files(file_extension COLLATE NOCASE, id DESC) WHERE deleted_at IS NULL');
        $this->db->exec('CREATE TABLE cache_versions (namespace TEXT PRIMARY KEY, version INTEGER NOT NULL DEFAULT 0, updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP)');

        $mainDatabase = self::createStub(MainDatabase::class);
        $mainDatabase->method('getDb')->willReturn($this->db);
        $logger = self::createStub(LoggerInterface::class);
        $this->cache = new VersionedCache(
            new CacheVersionRepository($mainDatabase, $logger, new SqliteRunnerFactory()),
            $logger,
            new DatabaseEpoch(sys_get_temp_dir() . '/versioned-cache-epoch-never-written'),
        );
        $this->repository = new FileExtensionCountRepository($mainDatabase, $logger, new SqliteRunnerFactory(), $this->cache);
    }

    /** @param list<array{0: string|null, 1: string|null}> $rows extension and deleted_at per file */
    private function seed(array $rows): void
    {
        foreach ($rows as [$extension, $deletedAt]) {
            $statement = $this->db->prepare('INSERT INTO media_files (file_extension, deleted_at) VALUES (:extension, :deleted)');
            self::assertNotFalse($statement);
            $statement->bindValue(':extension', $extension);
            $statement->bindValue(':deleted', $deletedAt);
            $statement->execute();
        }
    }

    public function testExtensionsCountLiveFilesWithoutCaseMostUsedFirst(): void
    {
        $this->seed([
            ['mkv', null], ['MKV', null], ['srt', null], ['srt', '2026-10-03'], ['srt', '2026-10-03'],
            ['mp3', null], ['mp3', null], ['mp3', null], ['', null], [null, null],
        ]);

        $extensions = $this->repository->extensions();

        self::assertTrue($extensions->isSuccess(), $extensions->getMessage());
        self::assertSame([
            ['extension' => 'mp3', 'files' => 3],
            ['extension' => 'mkv', 'files' => 2],
            ['extension' => 'srt', 'files' => 1],
        ], $extensions->getValue());
    }

    public function testTheListIsServedFromTheCacheUntilALibraryScanBumpsIt(): void
    {
        $this->seed([['mkv', null]]);
        self::assertCount(1, $this->repository->extensions()->getValue());

        $this->seed([['srt', null]]);
        self::assertCount(1, $this->repository->extensions()->getValue());

        self::assertTrue($this->cache->bump(CacheNamespace::FIELD_POPULATION)->isSuccess());
        $this->cache->beginRequest();
        self::assertCount(2, $this->repository->extensions()->getValue());
    }

    public function testAMissingIndexIsAFailureRatherThanAScan(): void
    {
        $this->db->exec('DROP INDEX idx_media_files_sort_file_extension');

        self::assertTrue($this->repository->extensions()->isFailure());
    }
}
