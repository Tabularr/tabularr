<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Repositories;

use App\Core\Database\Changes\ConnectionChangeProbe;
use App\Core\Database\Schema\CacheSchema;
use App\Core\Utils\ResultHandler;
use App\Library\Libraries\FolderGroupCountCacheRepository;
use App\Web\Models\MediaQueryState;
use App\Web\Query\AdditionalFilesMaterializer;
use App\Web\Query\CalculatedRollupMaterializer;
use App\Web\Query\FilterSetMaterializer;
use App\Web\Query\MediaTableQueryBuilder;
use App\Web\Query\TransientCountMemo;
use App\Web\Repositories\FolderInterleavedPaginator;
use App\Web\Repositories\MediaTableRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\LibraryMutationDatabaseTest;
use Tests\Support\Web\RowHydratorFactory;

/**
 * Covers {@see MediaTableRepository::countRows()}, which serves an unfiltered flat total from
 * the folder view's `cache_folder_counts` table under its libraries' stamp.
 *
 * The database is the real schema, so the generation triggers run. The tests prove a total is
 * served from the cache, that every kind of file write retires it, that a scoped total keeps
 * its row through changes to another library's files, and that a filtered total never reaches
 * the table.
 */
final class MediaTableRepositoryCountCacheTest extends LibraryMutationDatabaseTest
{
    private FolderGroupCountCacheRepository $cache;
    private MediaTableRepository $repository;
    private int $nextFile = 1;

    protected function setUp(): void
    {
        parent::setUp();
        self::assertSucceeded((new CacheSchema($this->logger))->ensure($this->db));
        $this->exec("INSERT INTO libraries (id, name) VALUES (1, 'Movies'), (2, 'TV')");

        $this->cache = new FolderGroupCountCacheRepository($this->main, $this->logger, $this->factory);
        $this->repository = $this->worker();

        $this->givenFiles(3, 1, '/media/Movies');
    }

    /** A repository with a count memo of its own, as each FrankenPHP worker has one over the shared database. */
    private function worker(): MediaTableRepository
    {
        return new MediaTableRepository(
            new \App\Core\Utils\SystemMonotonicClock(),
            $this->main,
            $this->logger,
            new MediaTableQueryBuilder(),
            $this->factory,
            RowHydratorFactory::withoutDiskCheck(),
            self::createStub(FolderInterleavedPaginator::class),
            self::createStub(CalculatedRollupMaterializer::class),
            self::createStub(FilterSetMaterializer::class),
            self::createStub(AdditionalFilesMaterializer::class),
            $this->cache,
            self::createStub(ResultHandler::class),
            new TransientCountMemo(new ConnectionChangeProbe($this->main, $this->factory, $this->logger, new ResultHandler($this->logger))),
            self::createStub(\App\Web\Repositories\SearchFileEstimate::class),
        );
    }

    public function testTheUnfilteredFlatTotalIsStoredAndThenServedFromTheCache(): void
    {
        self::assertSame(3, $this->totalOf(self::flat()));
        self::assertSame(1, $this->cachedRowCount(), 'the first load stores its total');

        // A doctored row proves the next total came from the cache and not from the count.
        $this->exec('UPDATE cache_folder_counts SET total_files = 99');

        self::assertSame(99, $this->totalOf(self::flat()));
    }

    /** @return iterable<string, array{string}> */
    public static function fileWrites(): iterable
    {
        yield 'insert' => ["INSERT INTO media_files (library_id, file_path, filename, file_extension, file_size, file_mtime, created_at) VALUES (1, '/media/Movies/new.mkv', 'new.mkv', 'mkv', 1, 1, 'now')"];
        yield 'soft delete' => ["UPDATE media_files SET deleted_at = 'now' WHERE id = 1"];
        yield 'move to another library' => ['UPDATE media_files SET library_id = 2 WHERE id = 1'];
        yield 'hard delete' => ['DELETE FROM media_files WHERE id = 1'];
    }

    /** Every write that can change the total retires it, with no call from the writer. */
    #[DataProvider('fileWrites')]
    public function testAFileWriteRetiresTheTotal(string $write): void
    {
        $this->totalOf(self::flat());

        $this->exec($write);

        self::assertSame($this->liveFileCount(), $this->totalOf(self::flat()));
    }

    public function testARestoreIsCountedAgain(): void
    {
        $this->exec("UPDATE media_files SET deleted_at = 'now' WHERE id = 1");
        self::assertSame(2, $this->totalOf(self::flat()));

        $this->exec('UPDATE media_files SET deleted_at = NULL WHERE id = 1');

        self::assertSame(3, $this->totalOf(self::flat()));
    }

    /**
     * A library, work folder, path or type scope reads files and the identity chain alone, so
     * it is cached too, and each follows a write into it.
     *
     * @return iterable<string, array{\Closure(): MediaQueryState, int}>
     */
    public static function scopedStates(): iterable
    {
        yield 'library scope' => [static function (): MediaQueryState {
            $state = self::flat();
            $state->activeLibraryIds = [1];
            return $state;
        }, 3];
        yield 'work folder scope' => [static function (): MediaQueryState {
            $state = self::flat();
            $state->workFolderId = 1;
            return $state;
        }, 3];
        yield 'path scope' => [static function (): MediaQueryState {
            $state = self::flat();
            $state->path = '/media/Movies/';
            return $state;
        }, 3];
        yield 'other type' => [static function (): MediaQueryState {
            $state = self::flat();
            $state->type = 'other';
            return $state;
        }, 3];
    }

    /** @param \Closure(): MediaQueryState $state */
    #[DataProvider('scopedStates')]
    public function testAScopedTotalIsCachedAndFollowsAWriteIntoIt(\Closure $state, int $expected): void
    {
        self::assertSame($expected, $this->totalOf($state()));
        self::assertSame(1, $this->cachedRowCount());

        $this->givenFiles(1, 1, '/media/Movies');

        self::assertSame($expected + 1, $this->totalOf($state()));
    }

    /**
     * A change to another library's files leaves a scoped total's row standing. A new file
     * anywhere raises the one `media_files` sequence, so it retires the row.
     */
    public function testAnotherLibrarysChangeKeepsAScopedTotalAndANewFileRetiresIt(): void
    {
        $this->givenFiles(2, 2, '/media/TV/Show');
        $state = self::flat();
        $state->activeLibraryIds = [1];
        self::assertSame(3, $this->totalOf($state));
        $this->exec('UPDATE cache_folder_counts SET total_files = 99');

        $this->exec("UPDATE media_files SET deleted_at = 'now' WHERE library_id = 2");

        self::assertSame(99, $this->totalOf($state));

        $this->givenFiles(1, 2, '/media/TV/Show');

        self::assertSame(3, $this->totalOf($state));
    }

    /**
     * A count carries the stamp read before it ran, so a write that landed while
     * it ran leaves the stored row unreachable and the next load counts again.
     */
    public function testACountRacedByAWriteIsNeverServed(): void
    {
        $stamp = self::assertSucceeded($this->cache->stamp([]));
        $this->givenFiles(1, 1, '/media/Movies');

        self::assertSucceeded($this->cache->store(self::flat()->cacheKey(), $stamp, 3, 0));

        self::assertSame(4, $this->totalOf(self::flat()));
    }

    /** A folder view state belongs to the paginator, so its total is never stored here. */
    public function testAFolderTotalNeverReachesTheTable(): void
    {
        $folder = self::flat();
        $folder->view = 'folder';

        self::assertSame(3, $this->totalOf($folder));

        self::assertSame(0, $this->cachedRowCount());
    }

    /**
     * A filtered total is stored under the change counts of what it read, so another worker's
     * memo finds it rather than counting again, until a file it counts changes. The stored row is
     * changed by hand, so a total that shows it was read rather than counted.
     */
    public function testAFilteredTotalOneWorkerReadIsFoundByTheOther(): void
    {
        $filtered = MediaQueryState::forFilterRules([['source' => 'file', 'field' => 'filename', 'operator' => 'is_not_null', 'values' => []]]);
        self::assertSame(3, $this->totalOf($filtered));
        self::assertSame(1, $this->cachedRowCount());
        $this->exec('UPDATE cache_folder_counts SET total_files = 99');

        self::assertSame(99, $this->totalOf($filtered, $this->worker()), 'The other worker counted the total again.');

        $this->exec("UPDATE media_files SET deleted_at = 'now' WHERE id = 1");
        self::assertSame(2, $this->totalOf($filtered, $this->worker()));
    }

    /**
     * A filter on a time some seconds ago finds other files as time passes with no write, so its
     * total is never served from a row stored while that time was another. A total of a date that
     * names the same time whatever now is stays kept. Each stored row is changed by hand, so a
     * total that shows it was read rather than counted.
     */
    public function testAFilteredTotalOfATimeFromNowIsCountedAgainOnceThatTimeMoved(): void
    {
        $fromNow = MediaQueryState::forFilterRules([['source' => 'file', 'field' => 'created_at', 'operator' => 'gt', 'values' => ['3650 days ago'], 'connector' => 'and']]);
        $fixed = MediaQueryState::forFilterRules([['source' => 'file', 'field' => 'created_at', 'operator' => 'gt', 'values' => ['2020-01-01'], 'connector' => 'and']]);
        self::assertSame(3, $this->totalOf($fromNow));
        self::assertSame(3, $this->totalOf($fixed));
        $this->exec('UPDATE cache_folder_counts SET total_files = 99');

        // The next whole second, so the time ten years ago is another.
        usleep((int) ((1.05 - fmod(microtime(true), 1.0)) * 1_000_000));
        self::assertSame(3, $this->totalOf($fromNow, $this->worker()), 'A total stored for another time was served.');
        self::assertSame(99, $this->totalOf($fixed, $this->worker()), 'A total of a fixed date was counted again.');
        self::assertSame(2, $this->cachedRowCount(), 'Each view keeps one row, whatever time it names.');
    }

    public function testAFilteredTotalIgnoresAPersistentRowAndFollowsWrites(): void
    {
        $state = MediaQueryState::forFilterRules([['source' => 'file', 'field' => 'filename', 'operator' => 'is_not_null', 'values' => []]]);
        $stamp = self::assertSucceeded($this->cache->stamp([]));
        self::assertSucceeded($this->cache->store($state->cacheKey(), $stamp, 999, 0));
        self::assertSame(3, $this->totalOf($state));
        self::assertSame(3, $this->totalOf($state));
        $this->givenFiles(1, 1, '/media/Movies');
        self::assertSame(4, $this->totalOf($state));
    }

    private static function flat(): MediaQueryState
    {
        return MediaQueryState::forFilterRules([]);
    }

    /** @phpstan-impure */
    private function totalOf(MediaQueryState $state, ?MediaTableRepository $repository = null): int
    {
        $result = ($repository ?? $this->repository)->countRows($state);
        self::assertTrue($result->isSuccess(), $result->getMessage());

        return $result->getValue();
    }

    private function givenFiles(int $count, int $libraryId, string $directory): void
    {
        for ($i = 0; $i < $count; $i++) {
            $id = $this->nextFile++;
            $name = 'file-' . $id . '.mkv';
            $stmt = $this->db->prepare(
                'INSERT INTO media_files (id, library_id, file_path, filename, file_extension, file_size, file_mtime, created_at)
                 VALUES (:id, :library_id, :path, :name, :ext, 1, 1, :created)',
            );
            self::assertNotFalse($stmt);
            $stmt->bindValue(':id', $id, SQLITE3_INTEGER);
            $stmt->bindValue(':library_id', $libraryId, SQLITE3_INTEGER);
            $stmt->bindValue(':path', $directory . '/' . $name, SQLITE3_TEXT);
            $stmt->bindValue(':name', $name, SQLITE3_TEXT);
            $stmt->bindValue(':ext', 'mkv', SQLITE3_TEXT);
            $stmt->bindValue(':created', '2026-10-21 00:00:00', SQLITE3_TEXT);
            self::assertNotFalse($stmt->execute(), $this->db->lastErrorMsg());
            $stmt->close();
        }
    }

    private function liveFileCount(): int
    {
        return (int) $this->db->querySingle('SELECT COUNT(*) FROM media_files WHERE deleted_at IS NULL');
    }

    private function cachedRowCount(): int
    {
        return (int) $this->db->querySingle('SELECT COUNT(*) FROM cache_folder_counts');
    }
}
