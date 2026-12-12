<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Libraries;

use App\Config\Config;
use App\Core\Cache\CacheVersionRepository;
use App\Core\Cache\VersionedCache;
use App\Core\Database\DatabaseEpoch;
use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\SchemaMigrator;
use App\Core\Database\RuntimeDatabase;
use App\Core\Database\Schema\CacheSchema;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Library\Libraries\LibraryPathCache;
use PHPUnit\Framework\TestCase;
use Tests\Support\MigrationStates;
use Tests\Support\Temp\CreatesTemporaryDirectories;

final class LibraryPathCacheTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $tempDir;

    protected function setUp(): void
    {
        $this->tempDir = $this->createTemporaryDirectory('library-path-cache');
    }

    // getAll()

    public function testGetAllReturnsEmptyArrayWhenNoPathsConfigured(): void
    {
        $this->runMigration();
        $cache = $this->createCache();

        self::assertSame([], $cache->getAll()->getValue());
    }

    public function testGetAllReturnsSinglePath(): void
    {
        $db = $this->runMigration();
        $this->insertLibraryPath($db, '/media/Series/ANIME', 'series', 1);

        $cache = $this->createCache();
        $all = $cache->getAll()->getValue();

        self::assertCount(1, $all);
        self::assertSame('/media/Series/ANIME', $all[0]['path']);
        self::assertSame('series', $all[0]['media_type']);
        self::assertSame(1, $all[0]['title_depth']);
    }

    public function testGetAllReturnsPathsSortedLongestFirst(): void
    {
        $db = $this->runMigration();
        $this->insertLibraryPath($db, '/media/Series', 'series', 2);
        $this->insertLibraryPath($db, '/media/Series/ANIME', 'series', 1);
        $this->insertLibraryPath($db, '/media/Videos', 'movie', 1);

        $cache = $this->createCache();
        $paths = array_column($cache->getAll()->getValue(), 'path');

        // Longest path (/media/Series/ANIME = 18 chars) must come before /media/Series (13 chars)
        self::assertSame('/media/Series/ANIME', $paths[0]);
        // /media/Videos (13 chars) and /media/Series (13 chars) - both shorter than ANIME
        self::assertContains('/media/Series', $paths);
        self::assertContains('/media/Videos', $paths);
    }

    // Per-path media servers (the row half; the rule lives in MediaServerPathPolicy and is
    // tested there)

    /** A path that names no server carries an empty list, which is None. */
    public function testAnUnboundPathCarriesAnEmptyList(): void
    {
        $db = $this->runMigration();
        $this->insertLibraryPath($db, '/media/Series/ANIME', 'series', 1);

        self::assertSame([], $this->createCache()->getAll()->getValue()[0]['media_server_connection_ids']);
    }

    /** A bound path surfaces its connection ids, so the policy can act on them. */
    public function testABoundPathSurfacesItsConnectionIds(): void
    {
        $db = $this->runMigration();
        $bound = $this->insertLibraryPath($db, '/media/Series/ANIME', 'series', 1);
        // Real connections rows: the binding table carries an FK to them.
        $db->exec("INSERT INTO connections (id, config_key, name, type) VALUES (1, 'plex_main', 'Plex', 'plex')");
        $db->exec("INSERT INTO connections (id, config_key, name, type) VALUES (2, 'emby_main', 'Emby', 'emby')");
        $db->exec("INSERT INTO library_path_media_servers (library_path_id, connection_id, created_at) VALUES ({$bound}, 1, CURRENT_TIMESTAMP)");
        $db->exec("INSERT INTO library_path_media_servers (library_path_id, connection_id, created_at) VALUES ({$bound}, 2, CURRENT_TIMESTAMP)");

        self::assertSame([1, 2], $this->createCache()->getAll()->getValue()[0]['media_server_connection_ids']);
    }

    public function testGetAllExcludesDeletedPaths(): void
    {
        $db = $this->runMigration();
        $id = $this->insertLibraryPath($db, '/media/Series/ANIME', 'series', 1);
        $db->exec("UPDATE library_paths SET deleted_at = CURRENT_TIMESTAMP WHERE id = {$id}");

        $cache = $this->createCache();

        self::assertSame([], $cache->getAll()->getValue());
    }

    public function testGetAllExcludesPathsFromDeletedLibraries(): void
    {
        $db = $this->runMigration();
        $libId = $this->insertLibrary($db, 'Test Library');
        $this->insertLibraryPathForLibrary($db, $libId, '/media/Series/ANIME', 'series', 1);
        $db->exec("UPDATE libraries SET deleted_at = CURRENT_TIMESTAMP WHERE id = {$libId}");

        $cache = $this->createCache();

        self::assertSame([], $cache->getAll()->getValue());
    }

    /**
     * A read that fails is never kept as the answer, so the next read asks the database again
     * rather than finding no library path until the cache moves on.
     */
    public function testAFailedReadOfTheLibraryPathsIsNotKept(): void
    {
        $db = $this->runMigration();
        $this->insertLibraryPath($db, '/media/Series/ANIME', 'series', 1);
        $cache = $this->createCache();

        $db->exec('ALTER TABLE library_path_media_servers RENAME TO library_path_media_servers_away');
        $failed = $cache->getAll();
        $db->exec('ALTER TABLE library_path_media_servers_away RENAME TO library_path_media_servers');

        self::assertTrue($failed->isFailure(), 'A read that fails says so rather than answering no library path.');
        self::assertSame(['/media/Series/ANIME'], array_column($cache->getAll()->getValue(), 'path'));
    }

    public function testGetAllCachesResultAfterFirstCall(): void
    {
        $db = $this->runMigration();
        $this->insertLibraryPath($db, '/media/Series/ANIME', 'series', 1);

        $cache = $this->createCache();

        $first = $cache->getAll()->getValue();
        // Insert another path AFTER first call. Should NOT appear due to cache
        $this->insertLibraryPath($db, '/media/Videos', 'movie', 1);
        $second = $cache->getAll()->getValue();

        self::assertCount(1, $first);
        self::assertCount(1, $second);
        self::assertSame($first, $second);
    }

    // findMatchForPath()



    /**
     * The list is de-duplicated and stripped of non-positive ids as it is parsed.
     *
     * `media_server_connection_ids` arrives as `group_concat`'s comma-separated string,
     * and `parseConnectionIds()` is the only thing between that text and a policy
     * decision about which media servers may see a path. Every guard on it escaped
     * (`:100` GreaterThan/LogicalAnd, `:94`/`:99` UnwrapTrim), because both existing
     * fixtures hand it a clean, already-distinct pair. A `LEFT JOIN` over a path with
     * more than one binding row per connection produces exactly the repeat this drops.
     */
    public function testTheListIsParsedDeduplicatedAndFreeOfNonPositiveIds(): void
    {
        // The method is static, so it is called with no object, which PHP 8.6 asks for.
        $parse = new \ReflectionMethod(LibraryPathCache::class, 'parseConnectionIds');

        self::assertSame([1, 2], $parse->invoke(null, ' 1 , 2 '), 'Whitespace around an id is not part of it.');
        self::assertSame([1], $parse->invoke(null, '1,1,1'), 'A repeated binding is one connection.');
        self::assertSame([2], $parse->invoke(null, '0,2,-3'), 'A zero or negative id is not a connection.');
        self::assertSame([], $parse->invoke(null, '   '), 'A blank group_concat is an empty list.');
        self::assertSame([], $parse->invoke(null, null), 'So is no binding row at all.');
    }

    /**
     * `title_depth` is floored at 1, not at 0.
     *
     * A depth of 0 means "the library root is itself a title", which is not a shape the
     * scanner has; a row that predates the column reads as NULL and casts to 0.
     * `max(1, …)` (`:73`) is what turns that into the default, and nothing held it.
     */
    public function testAMissingTitleDepthIsFlooredAtOneRatherThanZero(): void
    {
        $db = $this->runMigration();
        $id = $this->insertLibraryPath($db, '/media/Series', 'series', 3);
        $db->exec("UPDATE library_paths SET title_depth = 0 WHERE id = {$id}");

        self::assertSame(1, $this->createCache()->getAll()->getValue()[0]['title_depth']);
    }

    // Helpers

    /** The media server sync never refreshes a work folder, so its path is not in its scope. */
    public function testGetAllExcludesAWorkFoldersPath(): void
    {
        $db = $this->runMigration();
        $this->insertLibraryPath($db, '/media/Series/ANIME', 'series', 1);
        $workFolderId = $this->insertLibrary($db, 'Downloads');
        $db->exec("UPDATE libraries SET kind = 'work_folder' WHERE id = {$workFolderId}");
        $this->insertLibraryPathForLibrary($db, $workFolderId, '/downloads', 'unknown', 1);

        self::assertSame(['/media/Series/ANIME'], array_column($this->createCache()->getAll()->getValue(), 'path'));
    }

    private function runMigration(): SqliteConnection
    {
        $db = $this->createMainDatabase()->getDb();

        $taskDb = self::createStub(RuntimeDatabase::class);
        $taskDb->method('ensureAttached')->willReturn(Result::success('attached.', LogLevel::Debug)->withCategory('RuntimeDatabase'));

        // Use the real CacheSchema so cache_versions is created in the test DB, exactly as
        // production does: this test builds a real VersionedCache/CacheVersionRepository in
        // createCache() and reads that table, so mocking ensure() would leave it missing.
        $cacheSchema = new CacheSchema(self::createStub(LoggerInterface::class));

        $migrator = new SchemaMigrator(new \App\Core\Utils\SystemMonotonicClock(), $this->createMainDatabase(), self::createStub(LoggerInterface::class), $taskDb, $cacheSchema, MigrationStates::temporary(), MigrationStates::temporaryLock());
        $migrator->migrate();
        return $db;
    }

    private function createCache(): LibraryPathCache
    {
        $versionedCache = new VersionedCache(
            new CacheVersionRepository(
                $this->createMainDatabase(),
                self::createStub(LoggerInterface::class),
                new SqliteRunnerFactory(),
            ),
            self::createStub(LoggerInterface::class),
            new DatabaseEpoch(sys_get_temp_dir() . '/versioned-cache-epoch-never-written'),
        );
        return new LibraryPathCache(
            $this->createMainDatabase(),
            $versionedCache,
            new SqliteRunnerFactory(),
            self::createStub(LoggerInterface::class),
        );
    }

    private function createMainDatabase(): MainDatabase
    {
        $config = self::createStub(Config::class);
        $config->method('getDbDir')->willReturn($this->tempDir);

        return new MainDatabase(new \App\Core\Utils\SystemMonotonicClock(), $config, self::createStub(LoggerInterface::class));
    }

    /** Inserts a library and returns its id. */
    private function insertLibrary(SqliteConnection $db, string $name): int
    {
        $db->exec("INSERT INTO libraries (name, deleted_at, created_at, updated_at) VALUES ('{$name}', NULL, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)");
        return (int) $db->lastInsertRowID();
    }

    /**
     * Inserts a library_paths row (creating a throw-away library) and returns the path row id.
     */
    private function insertLibraryPath(SqliteConnection $db, string $path, string $mediaType, int $titleDepth): int
    {
        /** @var int $counter */
        static $counter = 0;
        $counter++;
        $libId = $this->insertLibrary($db, "Auto Library {$counter}");
        return $this->insertLibraryPathForLibrary($db, $libId, $path, $mediaType, $titleDepth);
    }

    private function insertLibraryPathForLibrary(SqliteConnection $db, int $libId, string $path, string $mediaType, int $titleDepth): int
    {
        $db->exec("INSERT INTO library_paths (library_id, path, media_type, title_depth, deleted_at, created_at, updated_at)
                   VALUES ({$libId}, '{$path}', '{$mediaType}', {$titleDepth}, NULL, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)");
        return (int) $db->lastInsertRowID();
    }
}
