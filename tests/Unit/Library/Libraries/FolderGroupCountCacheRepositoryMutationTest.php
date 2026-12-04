<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Libraries;

use App\Core\Database\Schema\CacheSchema;
use App\Core\Models\ResultSubtype;
use App\Library\Libraries\FolderGroupCountCacheRepository;
use Tests\Support\LibraryMutationDatabaseTest;

/** Pins cache failure propagation against the real schema and its generation triggers. */
final class FolderGroupCountCacheRepositoryMutationTest extends LibraryMutationDatabaseTest
{
    protected function setUp(): void
    {
        parent::setUp();
        self::assertSucceeded((new CacheSchema($this->logger))->ensure($this->db));
    }

    public function testFindAndStoreFailuresRetainTheirDatabaseSubtype(): void
    {
        $repo = $this->repository();
        $this->exec('DROP TABLE cache_folder_counts');
        self::assertSame(ResultSubtype::DatabaseFailure, $repo->find('key', 0)->getSubtype());
        self::assertSame(ResultSubtype::DatabaseFailure, $repo->store('key', 0, 1, 1)->getSubtype());
    }

    public function testAMissingGenerationTableIsADatabaseFailure(): void
    {
        $repo = $this->repository();
        $this->exec('DROP TABLE library_file_generations');
        self::assertSame(ResultSubtype::DatabaseFailure, $repo->stamp([])->getSubtype());
        self::assertSame(ResultSubtype::DatabaseFailure, $repo->stamp([1])->getSubtype());
    }

    /** A write the app never made, such as a hand edit, still retires the counts it changes. */
    public function testAWriteFromOutsideTheAppRetiresTheCount(): void
    {
        $repo = $this->repository();
        $stamp = self::assertSucceeded($repo->stamp([]));
        self::assertSucceeded($repo->store('key', $stamp, 1, 1));

        $this->exec("INSERT INTO media_files (file_path, filename, file_extension, file_size, file_mtime, created_at) VALUES ('/x/a.mkv', 'a.mkv', 'mkv', 1, 1, 'now')");

        self::assertNull(self::assertSucceeded($repo->find('key', self::assertSucceeded($repo->stamp([])))));

        $stamp = self::assertSucceeded($repo->stamp([]));
        self::assertSucceeded($repo->store('key', $stamp, 2, 1));
        $this->exec("UPDATE media_files SET deleted_at = 'now' WHERE file_path = '/x/a.mkv'");

        self::assertNull(self::assertSucceeded($repo->find('key', self::assertSucceeded($repo->stamp([])))));
    }

    private function repository(): FolderGroupCountCacheRepository
    {
        return new FolderGroupCountCacheRepository($this->main, $this->logger, $this->factory);
    }
}
