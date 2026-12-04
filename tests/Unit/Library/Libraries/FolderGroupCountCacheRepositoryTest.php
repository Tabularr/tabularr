<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Libraries;

use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Library\Libraries\FolderGroupCountCacheRepository;
use PHPUnit\Framework\TestCase;

/**
 * Covers {@see FolderGroupCountCacheRepository}, the read-through cache for the media table's
 * totals. A row is found only under the stamp it was stored with, and
 * {@see FolderGroupCountCacheRepository::stamp()} sums the generations of the libraries a
 * count covers, or of every library when it covers all of them, plus the `media_files`
 * sequence.
 *
 * The tables mirror their owners' DDL, {@see \App\Core\Database\Schema\CacheSchema} and
 * {@see \App\Core\Database\Schema\CurrentSchema}, so the SQL executes for real.
 */
final class FolderGroupCountCacheRepositoryTest extends TestCase
{
    private SqliteConnection $db;
    private FolderGroupCountCacheRepository $repository;
    private \App\Core\Database\MainDatabase $main;

    protected function setUp(): void
    {
        $this->db = new SqliteConnection(':memory:');
        $this->db->exec('CREATE TABLE cache_folder_counts (
            cache_key   TEXT PRIMARY KEY,
            total_files INTEGER NOT NULL,
            total_dirs  INTEGER NOT NULL,
            stamp       INTEGER NOT NULL,
            computed_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
        )');
        $this->db->exec('CREATE TABLE library_file_generations (library_id INTEGER PRIMARY KEY, generation INTEGER NOT NULL)');
        $this->db->exec('CREATE TABLE media_files (id INTEGER PRIMARY KEY AUTOINCREMENT, library_id INTEGER)');

        $main = self::createStub(\App\Core\Database\MainDatabase::class);
        $main->method('getDb')->willReturn($this->db);
        $this->main = $main;

        $this->repository = new FolderGroupCountCacheRepository(
            $this->main,
            self::createStub(LoggerInterface::class),
            new SqliteRunnerFactory(),
        );
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    public function testFindReturnsNullOnAMiss(): void
    {
        self::assertNull($this->find('absent', 0));
    }

    public function testStoreThenFindRoundTrips(): void
    {
        $this->store('k1', 4, 120, 7);

        self::assertSame(['total_files' => 120, 'total_dirs' => 7], $this->find('k1', 4));
    }

    /** A count taken before the stamp moved is never served, whichever way it moved. */
    public function testARowUnderAnotherStampIsAMiss(): void
    {
        $this->store('k1', 4, 120, 7);

        self::assertNull($this->find('k1', 5));
        self::assertNull($this->find('k1', 3));
    }

    public function testStoreReplacesTheCountAndItsStamp(): void
    {
        $this->store('k1', 4, 120, 7);
        $this->store('k1', 6, 130, 8);

        self::assertNull($this->find('k1', 4));
        self::assertSame(['total_files' => 130, 'total_dirs' => 8], $this->find('k1', 6));
        self::assertSame(1, $this->db->querySingle('SELECT COUNT(*) FROM cache_folder_counts'));
    }

    /**
     * A filtered view and a search each store their own row, so the table keeps only its newest
     * rows and the oldest stored gives way, and a view whose row went is counted again.
     */
    public function testTheTableKeepsOnlyItsNewestRows(): void
    {
        $repository = new FolderGroupCountCacheRepository($this->main, self::createStub(LoggerInterface::class), new SqliteRunnerFactory(), 3);
        foreach (['first', 'second', 'third', 'fourth', 'fifth'] as $number => $key) {
            self::assertTrue($repository->store($key, 1, $number, 0)->isSuccess());
        }
        // A view counted again moves up, so it stays.
        self::assertTrue($repository->store('third', 1, 30, 0)->isSuccess());
        self::assertTrue($repository->store('sixth', 1, 6, 0)->isSuccess());

        self::assertSame(3, (int) $this->db->querySingle('SELECT COUNT(*) FROM cache_folder_counts'));
        self::assertNull($this->find('first', 1));
        self::assertNull($this->find('fourth', 1));
        self::assertSame(['total_files' => 30, 'total_dirs' => 0], $this->find('third', 1));
        self::assertSame(['total_files' => 6, 'total_dirs' => 0], $this->find('sixth', 1));
    }

    public function testAnEmptyDatabaseIsStampZero(): void
    {
        self::assertSame(0, $this->stamp([]));
        self::assertSame(0, $this->stamp([3]));
    }

    public function testEveryLibraryIsTheSumOfEveryRowIncludingFilesOutsideTheLibraries(): void
    {
        $this->db->exec('INSERT INTO library_file_generations VALUES (0, 2), (1, 5), (2, 7)');

        self::assertSame(14, $this->stamp([]));
    }

    /** A scoped count ignores the other libraries' generations, so their changes keep its row. */
    public function testAScopeSumsOnlyItsOwnLibraries(): void
    {
        $this->db->exec('INSERT INTO library_file_generations VALUES (0, 2), (1, 5), (2, 7), (3, 11)');

        self::assertSame(5, $this->stamp([1]));
        self::assertSame(12, $this->stamp([2, 1]));
        self::assertSame(12, $this->stamp([1, 2, 1]), 'A repeated id is summed once.');
        self::assertSame(5, $this->stamp([1, 9]), 'A library with no writes yet adds nothing.');
    }

    /**
     * A new file fires no trigger, so the sequence it raises is what retires the counts, in
     * every scope. Deleting the newest file leaves the sequence where it was, so the stamp
     * never falls back to a value an older count was stored under.
     */
    public function testANewFileRaisesEveryStampAndNoDeleteLowersIt(): void
    {
        $this->db->exec('INSERT INTO library_file_generations VALUES (1, 5), (2, 7)');
        $this->db->exec('INSERT INTO media_files (library_id) VALUES (1), (1), (2)');

        self::assertSame(15, $this->stamp([]));
        self::assertSame(8, $this->stamp([1]));
        self::assertSame(10, $this->stamp([2]));

        $this->db->exec('DELETE FROM media_files WHERE id = 3');

        self::assertSame(15, $this->stamp([]));
    }

    private function store(string $key, int $stamp, int $files, int $dirs): void
    {
        self::assertTrue($this->repository->store($key, $stamp, $files, $dirs)->isSuccess());
    }

    /** @return array{total_files: int, total_dirs: int}|null */
    private function find(string $key, int $stamp): ?array
    {
        $result = $this->repository->find($key, $stamp);
        self::assertTrue($result->isSuccess());

        return $result->getValue();
    }

    /** @param int[] $libraryIds */
    private function stamp(array $libraryIds): int
    {
        $result = $this->repository->stamp($libraryIds);
        self::assertTrue($result->isSuccess());

        return $result->getValue();
    }
}
