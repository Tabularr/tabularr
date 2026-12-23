<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Libraries;

use App\Config\Model\Library;
use App\Config\Model\LibraryKind;
use App\Config\Model\LibraryPath;
use App\Config\SettingsRegistry;
use App\Core\Cache\CacheNamespace;
use App\Core\Cache\VersionedCache;
use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Library\Libraries\LibraryRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class LibraryRepositoryTest extends TestCase
{
    private function createInMemoryDb(): SqliteConnection
    {
        $db = new SqliteConnection(':memory:');
        $db->exec(
            'CREATE TABLE libraries (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                config_key TEXT,
                name TEXT NOT NULL,
                description TEXT,
                kind TEXT NOT NULL DEFAULT \'library\' CHECK (kind IN (\'library\', \'work_folder\')),
                settings_json TEXT NOT NULL DEFAULT \'{}\',
                position INTEGER NOT NULL DEFAULT 0,
                deleted_at TEXT,
                created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
            )',
        );
        $db->exec(
            'CREATE TABLE library_paths (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                library_id INTEGER NOT NULL,
                path TEXT NOT NULL,
                media_type TEXT NOT NULL DEFAULT \'unknown\',
                title_depth INTEGER NOT NULL DEFAULT 1,
                media_manager_connection_id INTEGER,
                settings_json TEXT NOT NULL DEFAULT \'{}\',
                position INTEGER NOT NULL DEFAULT 0,
                deleted_at TEXT,
                first_scan_started_at TEXT,
                created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
                FOREIGN KEY(library_id) REFERENCES libraries(id),
                FOREIGN KEY(media_manager_connection_id) REFERENCES connections(id)
            )',
        );
        // The media servers each path allows. syncFromConfig rewrites it per path, and a
        // failed write aborts the whole save by design, because the path would otherwise
        // be saved without the servers it was saved with. So the fixture must carry it or
        // every sync test fails.
        $db->exec(
            'CREATE TABLE library_path_media_servers (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                library_path_id INTEGER NOT NULL,
                connection_id INTEGER NOT NULL,
                created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
                FOREIGN KEY(library_path_id) REFERENCES library_paths(id) ON DELETE CASCADE,
                FOREIGN KEY(connection_id) REFERENCES connections(id) ON DELETE CASCADE,
                UNIQUE(library_path_id, connection_id)
            )',
        );
        // connections table needed for FK references
        $db->exec(
            'CREATE TABLE connections (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                config_key TEXT NOT NULL,
                name TEXT NOT NULL,
                type TEXT NOT NULL,
                enabled INTEGER NOT NULL DEFAULT 1,
                address TEXT NOT NULL DEFAULT \'\',
                port INTEGER NOT NULL DEFAULT 0,
                ssl INTEGER NOT NULL DEFAULT 0,
                base_url TEXT NOT NULL DEFAULT \'\',
                api_key TEXT NOT NULL DEFAULT \'\',
                web_url TEXT NOT NULL DEFAULT \'\',
                settings_json TEXT NOT NULL DEFAULT \'{}\',
                position INTEGER NOT NULL DEFAULT 0,
                deleted_at TEXT,
                created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
            )',
        );

        // `directory` is a VIRTUAL generated column in the real schema (see
        // CurrentSchema::createMediaFilesIndexes) and recomputeMediaFileLibraryAffinity()
        // resolves affinity through it, so the definition is reproduced verbatim here.
        // a plain TEXT column would let the tests pass while the production query
        // resolved against something else.
        $db->exec(
            'CREATE TABLE media_files (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                file_path TEXT NOT NULL,
                filename TEXT NOT NULL,
                library_id INTEGER,
                deleted_at TEXT,
                directory TEXT GENERATED ALWAYS AS (
                    COALESCE(substr(file_path, 1, length(file_path) - length(filename) - 1), \'\') COLLATE NOCASE
                ) VIRTUAL
            )',
        );

        return $db;
    }

    private function createRepository(SqliteConnection $db): LibraryRepository
    {
        $mainDatabase = self::createStub(MainDatabase::class);
        $mainDatabase->method('getDb')->willReturn($db);

        $logger = self::createStub(LoggerInterface::class);
        $cache = self::createStub(VersionedCache::class);
        $cache->method('bump')->willReturn(Result::success());
        $cache->method('get')->willReturnCallback(
            static fn(string $ns, string $key, callable $loader) => $loader(),
        );
        $resultHandler = self::createStub(ResultHandler::class);

        return new LibraryRepository(new \App\Core\Utils\SystemMonotonicClock(), $mainDatabase, new SqliteRunnerFactory(), $logger, $cache, $resultHandler);
    }

    /** @param array{config_key?: string, name: string, description?: string, kind?: string} $row */
    private function insertLibrary(SqliteConnection $db, array $row): int
    {
        $stmt = $db->prepare(
            'INSERT INTO libraries (config_key, name, description, kind, deleted_at)
             VALUES (:config_key, :name, :description, :kind, NULL)',
        );
        self::assertNotFalse($stmt);

        $stmt->bindValue(':config_key', $row['config_key'] ?? null, $row['config_key'] ?? false ? SQLITE3_TEXT : SQLITE3_NULL);
        $stmt->bindValue(':name', $row['name'], SQLITE3_TEXT);
        $stmt->bindValue(':description', $row['description'] ?? '', SQLITE3_TEXT);
        $stmt->bindValue(':kind', $row['kind'] ?? 'library', SQLITE3_TEXT);

        $result = $stmt->execute();
        self::assertNotFalse($result);

        return (int) $db->lastInsertRowID();
    }

    private function insertLibraryPath(SqliteConnection $db, int $libraryId, string $path, string $mediaType = 'unknown'): int
    {
        $stmt = $db->prepare(
            'INSERT INTO library_paths (library_id, path, media_type, deleted_at)
             VALUES (:library_id, :path, :media_type, NULL)',
        );
        self::assertNotFalse($stmt);

        $stmt->bindValue(':library_id', $libraryId, SQLITE3_INTEGER);
        $stmt->bindValue(':path', $path, SQLITE3_TEXT);
        $stmt->bindValue(':media_type', $mediaType, SQLITE3_TEXT);

        $result = $stmt->execute();
        self::assertNotFalse($result);

        return (int) $db->lastInsertRowID();
    }

    // listLibraries()

    public function testListLibrariesReturnsEmptyWhenNoRows(): void
    {
        $db = $this->createInMemoryDb();
        $repo = $this->createRepository($db);

        $result = $repo->listLibraries();
        self::assertTrue($result->isSuccess());
        self::assertSame([], $result->getValue());
    }

    public function testListLibrariesReturnsActiveLibraries(): void
    {
        $db = $this->createInMemoryDb();
        $this->insertLibrary($db, ['config_key' => 'lib-tv', 'name' => 'TV Shows']);
        $this->insertLibrary($db, ['config_key' => 'lib-movies', 'name' => 'Movies']);
        // Soft-delete one
        $db->exec("UPDATE libraries SET deleted_at = CURRENT_TIMESTAMP WHERE name = 'Movies'");

        $repo = $this->createRepository($db);
        $result = $repo->listLibraries();

        self::assertTrue($result->isSuccess());
        /** @var list<array{name: string}> $rows */
        $rows = $result->getValue();
        self::assertCount(1, $rows);
        self::assertSame('TV Shows', $rows[0]['name']);
    }

    public function testListLibrariesReturnsIdNameDescriptionConfigKey(): void
    {
        $db = $this->createInMemoryDb();
        $id = $this->insertLibrary($db, [
            'config_key'  => 'lib-tv',
            'name'        => 'TV Shows',
            'description' => 'All television series',
        ]);

        $repo = $this->createRepository($db);
        $result = $repo->listLibraries();
        /** @var list<array{id: int, config_key: string, name: string, description: string}> $rows */
        $rows = $result->isSuccess() ? $result->getValue() : [];

        self::assertCount(1, $rows);
        self::assertSame($id, $rows[0]['id']);
        self::assertSame('lib-tv', $rows[0]['config_key']);
        self::assertSame('TV Shows', $rows[0]['name']);
        self::assertSame('All television series', $rows[0]['description']);
    }

    // loadNameMap()

    public function testLoadNameMapReturnsIdToNameMapping(): void
    {
        $db = $this->createInMemoryDb();
        $tvId = $this->insertLibrary($db, ['config_key' => 'lib-tv', 'name' => 'TV Shows']);
        $movieId = $this->insertLibrary($db, ['config_key' => 'lib-movies', 'name' => 'Movies']);

        $repo = $this->createRepository($db);
        $map = $repo->loadNameMap();

        self::assertCount(2, $map);
        self::assertSame('TV Shows', $map[$tvId]);
        self::assertSame('Movies', $map[$movieId]);
    }

    public function testLoadNameMapSkipsDeletedLibraries(): void
    {
        $db = $this->createInMemoryDb();
        $this->insertLibrary($db, ['config_key' => 'lib-tv', 'name' => 'TV Shows']);
        $this->insertLibrary($db, ['config_key' => 'lib-movies', 'name' => 'Movies']);
        $db->exec("UPDATE libraries SET deleted_at = CURRENT_TIMESTAMP WHERE name = 'Movies'");

        $repo = $this->createRepository($db);
        $map = $repo->loadNameMap();

        self::assertCount(1, $map);
    }

    // listActivePaths()

    public function testListActivePathsReturnsOnlyTheActivePathsOfTheGivenLibraries(): void
    {
        $db = $this->createInMemoryDb();
        $libId = $this->insertLibrary($db, ['config_key' => 'lib-tv', 'name' => 'TV Shows']);
        $otherId = $this->insertLibrary($db, ['config_key' => 'lib-movies', 'name' => 'Movies']);
        $this->insertLibraryPath($db, $libId, '/media/shows');
        $this->insertLibraryPath($db, $otherId, '/media/movies');
        $retiredId = $this->insertLibraryPath($db, $libId, '/media/old-shows');
        self::assertTrue($db->exec("UPDATE library_paths SET deleted_at = CURRENT_TIMESTAMP WHERE id = $retiredId"));

        $result = $this->createRepository($db)->listActivePaths([$libId]);

        self::assertTrue($result->isSuccess());
        self::assertSame(['/media/shows'], $result->getValue());
    }

    public function testListActivePathsReturnsEmptyForNoPaths(): void
    {
        $db = $this->createInMemoryDb();
        $this->insertLibrary($db, ['config_key' => 'lib-tv', 'name' => 'TV Shows']);

        $repo = $this->createRepository($db);
        $result = $repo->listActivePaths();

        self::assertTrue($result->isSuccess());
        self::assertSame([], $result->getValue());
    }

    // listPathSources()

    /**
     * The Media Table's scan menu offers Update from only for these types, so a path
     * that names no server must read as an empty list and a retired connection must not
     * count.
     */
    public function testListPathMediaServerTypesNamesEachPathsServerTypes(): void
    {
        $db = $this->createInMemoryDb();
        $libId = $this->insertLibrary($db, ['config_key' => 'lib-movies', 'name' => 'Movies']);
        $workId = $this->insertLibrary($db, ['config_key' => 'work', 'name' => 'Work', 'kind' => 'work_folder']);
        $nonePath = $this->insertLibraryPath($db, $libId, '/media/none');
        $plexPath = $this->insertLibraryPath($db, $libId, '/media/plex');
        $allPath = $this->insertLibraryPath($db, $libId, '/media/all');
        $workPath = $this->insertLibraryPath($db, $workId, '/work');
        self::assertTrue($db->exec(
            "INSERT INTO connections (id, config_key, name, type, deleted_at) VALUES
                (1, 'plex-1', 'Plex', 'Plex', NULL),
                (2, 'jellyfin-1', 'Jellyfin', 'jellyfin', NULL),
                (3, 'emby-1', 'Emby', 'emby', NULL),
                (4, 'plex-old', 'Old Plex', 'plex', CURRENT_TIMESTAMP),
                (5, 'jellyfin-old', 'Old Jellyfin', 'jellyfin', CURRENT_TIMESTAMP)",
        ));
        self::assertTrue($db->exec(
            "INSERT INTO library_path_media_servers (library_path_id, connection_id) VALUES
                ($plexPath, 1), ($plexPath, 5), ($allPath, 1), ($allPath, 2), ($allPath, 3), ($allPath, 4),
                ($nonePath, 5), ($workPath, 1)",
        ));

        $result = $this->createRepository($db)->listPathSources();

        self::assertTrue($result->isSuccess());
        self::assertSame([
            '/media/all'  => ['emby', 'jellyfin', 'plex'],
            '/media/none' => [],
            '/media/plex' => ['plex'],
        ], $result->getValue());
    }

    // the guard that refuses an overlapping config

    /**
     * `validateNoPathOverlaps()` is the only thing standing between config.json and two
     * libraries claiming the same files, and none of it was held: the pair loop, the
     * normalization, and the label the message is built from could each be edited away
     * with the suite green. It runs BEFORE the transaction, so a slip here is not caught
     * downstream. The sync simply succeeds and the library is doubly claimed.
     */
    public function testSyncFromConfigRefusesTwoLibrariesWhoseSecondPathNests(): void
    {
        $db = $this->createInMemoryDb();
        $repo = $this->createRepository($db);

        // The clash is between the SECOND path of each library, so a loop that only
        // compares first entries. Or stops at the first non-overlapping pair. Misses it.
        $result = $repo->syncFromConfig([
            new Library('lib-a', 'Alpha', '', [
                new LibraryPath('/media/one', 'movie', 1, null, false),
                new LibraryPath('/media/shared', 'movie', 1, null, false),
            ]),
            new Library('lib-b', 'Bravo', '', [
                new LibraryPath('/media/two', 'movie', 1, null, false),
                new LibraryPath('/media/shared/inside', 'movie', 1, null, false),
            ]),
        ]);

        self::assertFalse($result->isSuccess());
        $message = $result->getMessage();
        self::assertStringContainsString('/media/shared', $message);
        self::assertStringContainsString('Alpha', $message, 'the message names the library, not just the path');
        self::assertStringContainsString('Bravo', $message);
        self::assertSame('The path "/media/shared" of the library "Alpha" holds "/media/shared/inside", which is already a path of the library "Bravo", and one library path cannot hold another.', $message);
        self::assertSame(
            'The path "Z:\\shared" of the library "Alpha" holds "Z:\\shared\\inside", which is already a path of the library "Bravo", and one library path cannot hold another.',
            ReaderMessage::of($result, static fn(string $path): string => str_replace('/media', 'Z:', $path)),
            'the answer spells both paths itself',
        );

        // The refusal happens before any write. Nothing was created.
        self::assertSame(0, $db->querySingle('SELECT COUNT(*) FROM libraries'));
    }

    /**
     * Two paths that merely share a prefix are legal siblings, and the guard must not
     * refuse them. Same silent-prefix-miss class as `pathsOverlap()` elsewhere.
     */
    public function testSyncFromConfigAcceptsSiblingPathsThatOnlyShareAPrefix(): void
    {
        $db = $this->createInMemoryDb();
        $repo = $this->createRepository($db);

        $result = $repo->syncFromConfig([
            new Library('lib-a', 'Alpha', '', [new LibraryPath('/media/movies', 'movie', 1, null, false)]),
            new Library('lib-b', 'Bravo', '', [new LibraryPath('/media/movies2', 'movie', 1, null, false)]),
        ]);

        self::assertTrue($result->isSuccess(), 'two sibling directories are not an overlap');
        self::assertSame(2, $db->querySingle('SELECT COUNT(*) FROM libraries'));
    }

    /**
     * A path spelled with backslashes and a trailing slash is the same path. The guard
     * normalizes before comparing; without that, one config.json spelling silently
     * sidesteps the whole check.
     */
    public function testSyncFromConfigNormalizesBeforeComparingPaths(): void
    {
        $db = $this->createInMemoryDb();
        $repo = $this->createRepository($db);

        $result = $repo->syncFromConfig([
            new Library('lib-a', 'Alpha', '', [new LibraryPath('D:/media/shared', 'movie', 1, null, false)]),
            new Library('lib-b', 'Bravo', '', [new LibraryPath('D:\media\shared\\', 'movie', 1, null, false)]),
        ]);

        self::assertFalse($result->isSuccess());
    }

    /** A library with no usable name is still named in the message, by its config key. */
    public function testTheOverlapMessageFallsBackToTheConfigKeyWhenThereIsNoName(): void
    {
        $db = $this->createInMemoryDb();
        $repo = $this->createRepository($db);

        $result = $repo->syncFromConfig([
            new Library('  lib-key  ', '   ', '', [new LibraryPath('/media/shared', 'movie', 1, null, false)]),
            new Library('lib-b', 'Bravo', '', [new LibraryPath('/media/shared', 'movie', 1, null, false)]),
        ]);

        self::assertFalse($result->isSuccess());
        self::assertStringContainsString('lib-key', $result->getMessage());
    }

    /** An unchanged configuration leaves the library projection untouched. */
    public function testRepeatedConfigurationSyncDoesNotWriteUnchangedLibraryRowsOrPaths(): void
    {
        $db = $this->createInMemoryDb();
        $repo = $this->createRepository($db);
        $libraries = [new Library('movies', 'Movies', '', [new LibraryPath('/media/movies', 'movie', 1, null, false)])];
        $first = $repo->syncFromConfig($libraries);
        self::assertTrue($first->isSuccess(), $first->getMessage());
        $before = $db->querySingle('SELECT total_changes()');

        $again = $repo->syncFromConfig($libraries);

        self::assertTrue($again->isSuccess(), $again->getMessage());
        self::assertSame($before, $db->querySingle('SELECT total_changes()'));
    }

    /** A changed library does not rewrite its unchanged path. */
    #[DataProvider('libraryChanges')]
    public function testConfigurationSyncWritesOnlyTheChangedLibrary(string $name, string $description, LibraryKind $kind): void
    {
        $db = $this->createInMemoryDb();
        $repo = $this->createRepository($db);
        $paths = [new LibraryPath('/media/movies', 'movie', 1, null, false)];
        $first = $repo->syncFromConfig([new Library('movies', 'Movies', '', $paths)]);
        self::assertTrue($first->isSuccess(), $first->getMessage());
        $before = $db->querySingle('SELECT total_changes()');
        self::assertIsInt($before);

        $changed = $repo->syncFromConfig([new Library('movies', $name, $description, $paths, $kind)]);

        self::assertTrue($changed->isSuccess(), $changed->getMessage());
        self::assertSame($before + 1, $db->querySingle('SELECT total_changes()'));
        self::assertSame(['name' => $name, 'description' => $description, 'kind' => $kind->value], $db->querySingle('SELECT name, description, kind FROM libraries', true));
    }

    /** @return iterable<string, array{string, string, LibraryKind}> */
    public static function libraryChanges(): iterable
    {
        yield 'name' => ['Films', '', LibraryKind::Library];
        yield 'description' => ['Movies', 'Feature films', LibraryKind::Library];
        yield 'kind' => ['Movies', '', LibraryKind::WorkFolder];
    }

    /** A changed path does not rewrite its unchanged library. */
    #[DataProvider('pathChanges')]
    public function testConfigurationSyncWritesOnlyTheChangedPath(string $path, string $mediaType, int $titleDepth): void
    {
        $db = $this->createInMemoryDb();
        $repo = $this->createRepository($db);
        $first = $repo->syncFromConfig([new Library('movies', 'Movies', '', [new LibraryPath('/media/movies', 'movie', 1, null, false)])]);
        self::assertTrue($first->isSuccess(), $first->getMessage());
        $before = $db->querySingle('SELECT total_changes()');
        self::assertIsInt($before);

        $changed = $repo->syncFromConfig([new Library('movies', 'Movies', '', [new LibraryPath($path, $mediaType, $titleDepth, null, false)])]);

        self::assertTrue($changed->isSuccess(), $changed->getMessage());
        self::assertSame($before + 1, $db->querySingle('SELECT total_changes()'));
        self::assertSame(['path' => $path, 'media_type' => $mediaType, 'title_depth' => $titleDepth], $db->querySingle('SELECT path, media_type, title_depth FROM library_paths', true));
    }

    /** @return iterable<string, array{string, string, int}> */
    public static function pathChanges(): iterable
    {
        yield 'path spelling' => ['/media/Movies', 'movie', 1];
        yield 'media type' => ['/media/movies', 'series', 1];
        yield 'title depth' => ['/media/movies', 'movie', 2];
    }

    /** A nullable manager binding changes independently of the other path values. */
    #[DataProvider('managerChanges')]
    public function testConfigurationSyncWritesOnlyTheChangedManagerBinding(?string $beforeManager, ?string $afterManager, ?int $expectedId): void
    {
        $db = $this->createInMemoryDb();
        self::assertTrue($db->exec("INSERT INTO connections (id, config_key, name, type) VALUES (1, 'manager', 'Manager', 'sonarr')"));
        $repo = $this->createRepository($db);
        $first = $repo->syncFromConfig([new Library('movies', 'Movies', '', [new LibraryPath('/media/movies', 'movie', 1, $beforeManager, false)])]);
        self::assertTrue($first->isSuccess(), $first->getMessage());
        $before = $db->querySingle('SELECT total_changes()');
        self::assertIsInt($before);

        $changed = $repo->syncFromConfig([new Library('movies', 'Movies', '', [new LibraryPath('/media/movies', 'movie', 1, $afterManager, false)])]);

        self::assertTrue($changed->isSuccess(), $changed->getMessage());
        self::assertSame($before + 1, $db->querySingle('SELECT total_changes()'));
        self::assertSame($expectedId, $db->querySingle('SELECT media_manager_connection_id FROM library_paths'));
    }

    /** @return iterable<string, array{?string, ?string, ?int}> */
    public static function managerChanges(): iterable
    {
        yield 'assign' => [null, 'manager', 1];
        yield 'clear' => ['manager', null, null];
    }

    /** Soft-deleted projection rows become active even when their other values match. */
    public function testConfigurationSyncRestoresLibraryAndPathWithoutOtherChanges(): void
    {
        $db = $this->createInMemoryDb();
        $repo = $this->createRepository($db);
        $libraries = [new Library('movies', 'Movies', '', [new LibraryPath('/media/movies', 'movie', 1, null, false)])];
        $first = $repo->syncFromConfig($libraries);
        self::assertTrue($first->isSuccess(), $first->getMessage());
        self::assertTrue($db->exec("UPDATE libraries SET deleted_at = '2000-01-01 00:00:00'"));
        self::assertTrue($db->exec("UPDATE library_paths SET deleted_at = '2000-01-01 00:00:00'"));

        $restored = $repo->syncFromConfig($libraries);

        self::assertTrue($restored->isSuccess(), $restored->getMessage());
        self::assertNull($db->querySingle('SELECT deleted_at FROM libraries'));
        self::assertNull($db->querySingle('SELECT deleted_at FROM library_paths'));
    }

    // writes trim, and every write invalidates the cross-worker cache

    /**
     * Names, descriptions and paths are trimmed on the way in. A path stored with a
     * stray space matches nothing on disk, and a library name with one sorts and
     * de-duplicates as a different library.
     */
    public function testSyncFromConfigTrimsWhatItStores(): void
    {
        $db = $this->createInMemoryDb();

        $result = $this->createRepository($db)->syncFromConfig([
            new Library('lib-padded', '  Padded Library  ', '  padded description  ', [
                new LibraryPath('  /media/padded  ', 'movie', 1, null, false),
            ]),
        ]);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame('Padded Library', $db->querySingle("SELECT name FROM libraries WHERE config_key = 'lib-padded'"));
        self::assertSame('padded description', $db->querySingle("SELECT description FROM libraries WHERE config_key = 'lib-padded'"));
        self::assertSame('/media/padded', $db->querySingle('SELECT path FROM library_paths'));
    }

    /**
     * Production runs FrankenPHP worker mode, so a library written on one worker stays
     * invisible to the others until its cache namespace is bumped. The config sync is the
     * one library write, and it bumps the path list and the name map.
     */
    public function testSyncFromConfigBumpsTheCrossWorkerCache(): void
    {
        $db = $this->createInMemoryDb();
        $cache = self::createStub(VersionedCache::class);
        $cache->method('get')->willReturnCallback(
            static fn(string $ns, string $key, callable $loader) => $loader(),
        );

        $bumped = [];
        $cache->method('bump')->willReturnCallback(
            static function (string $namespace) use (&$bumped): Result {
                $bumped[] = $namespace;

                return Result::success();
            },
        );

        $mainDatabase = self::createStub(MainDatabase::class);
        $mainDatabase->method('getDb')->willReturn($db);
        $repo = new LibraryRepository(
            new \App\Core\Utils\SystemMonotonicClock(),
            $mainDatabase,
            new SqliteRunnerFactory(),
            self::createStub(LoggerInterface::class),
            $cache,
            self::createStub(ResultHandler::class),
        );

        $result = $repo->syncFromConfig([
            new Library('lib-movies', 'Movies', '', [new LibraryPath('/media/films', 'movie', 1, null, false)]),
        ]);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame([CacheNamespace::LIBRARY_PATHS, CacheNamespace::LIBRARY_NAME_MAP], $bumped);
    }

    // syncFromConfig removed_paths

    public function testSyncFromConfigReturnsLibraryPathDeletedWhenPathRemoved(): void
    {
        $db = $this->createInMemoryDb();

        // Seed a library with two active paths.
        $libId = $this->insertLibrary($db, ['config_key' => 'lib-movies', 'name' => 'Movies']);
        $this->insertLibraryPath($db, $libId, '/media/movies/scifi');
        $this->insertLibraryPath($db, $libId, '/media/movies/drama');

        $repo = $this->createRepository($db);

        // Config that keeps only the scifi path. Drama should be removed.
        $libraries = [
            new Library('lib-movies', 'Movies', '', [
                new LibraryPath('/media/movies/scifi', 'movie', 1, null, false),
            ]),
        ];

        $result = $repo->syncFromConfig($libraries);
        self::assertTrue($result->isSuccess());

        /** @var array{removed_paths: array{library_path_deleted: list<string>, library_deleted: list<string>}} $data */
        $data = $result->getValue();

        self::assertContains(
            '/media/movies/drama',
            $data['removed_paths']['library_path_deleted'],
            'The removed path should appear in library_path_deleted.',
        );
        self::assertEmpty(
            $data['removed_paths']['library_deleted'],
            'No library was deleted, so library_deleted should be empty.',
        );

        // Verify the scifi path is still active, drama is deleted.
        $pathsResult = $repo->listActivePaths([$libId]);
        $paths = $pathsResult->isSuccess() ? $pathsResult->getValue() : [];
        self::assertContains('/media/movies/scifi', $paths);
        self::assertNotContains('/media/movies/drama', $paths);
    }

    public function testSyncFromConfigReturnsLibraryDeletedWhenLibraryRemoved(): void
    {
        $db = $this->createInMemoryDb();

        // Seed a library with two active paths.
        $libId = $this->insertLibrary($db, ['config_key' => 'lib-tv', 'name' => 'TV Shows']);
        $this->insertLibraryPath($db, $libId, '/media/tv/comedy');
        $this->insertLibraryPath($db, $libId, '/media/tv/drama');

        $repo = $this->createRepository($db);

        // Config that omits the library entirely to library_deleted.
        $libraries = [];

        $result = $repo->syncFromConfig($libraries);
        self::assertTrue($result->isSuccess());

        /** @var array{removed_paths: array{library_path_deleted: list<string>, library_deleted: list<string>}} $data */
        $data = $result->getValue();

        self::assertEmpty(
            $data['removed_paths']['library_path_deleted'],
            'No individual path was removed, so library_path_deleted should be empty.',
        );
        self::assertContains(
            '/media/tv/comedy',
            $data['removed_paths']['library_deleted'],
        );
        self::assertContains(
            '/media/tv/drama',
            $data['removed_paths']['library_deleted'],
        );
        self::assertCount(
            2,
            $data['removed_paths']['library_deleted'],
            'Both paths should appear in library_deleted.',
        );

        // Verify library and paths are marked deleted.
        $activeLibsResult = $repo->listLibraries();
        $activeLibs = $activeLibsResult->isSuccess() ? $activeLibsResult->getValue() : [];
        self::assertCount(0, $activeLibs, 'Library should be soft-deleted.');

        $activePathsResult = $repo->listActivePaths();
        $activePaths = $activePathsResult->isSuccess() ? $activePathsResult->getValue() : [];
        self::assertCount(0, $activePaths, 'All paths should be soft-deleted.');
    }

    public function testSyncFromConfigKeepsTheTimeARowWasRetired(): void
    {
        $db = $this->createInMemoryDb();
        $libId = $this->insertLibrary($db, ['config_key' => 'lib-movies', 'name' => 'Movies']);
        $this->insertLibraryPath($db, $libId, '/media/movies/scifi');
        $dramaId = $this->insertLibraryPath($db, $libId, '/media/movies/drama');
        $goneId = $this->insertLibrary($db, ['config_key' => 'lib-gone', 'name' => 'Gone']);
        $retired = '2020-01-01 00:00:00';
        self::assertTrue($db->exec("UPDATE library_paths SET deleted_at = '$retired' WHERE id = $dramaId"));
        self::assertTrue($db->exec("UPDATE libraries SET deleted_at = '$retired' WHERE id = $goneId"));

        $result = $this->createRepository($db)->syncFromConfig([
            new Library('lib-movies', 'Movies', '', [new LibraryPath('/media/movies/scifi', 'movie', 1, null, false)]),
        ]);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame($retired, $db->querySingle("SELECT deleted_at FROM library_paths WHERE id = $dramaId"));
        self::assertSame($retired, $db->querySingle("SELECT deleted_at FROM libraries WHERE id = $goneId"));
    }

    public function testSyncFromConfigRollsBackPartialWritesOnFailure(): void
    {
        // A CHECK constraint lets the first (valid) library insert succeed and the
        // second fail mid-transaction. This proves two things at once: the statement
        // error surfaces as a failure (never swallowed as success), and the whole
        // batch rolls back rather than committing the partial library + path writes.
        $db = new SqliteConnection(':memory:');
        $db->exec(
            'CREATE TABLE libraries (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                config_key TEXT,
                name TEXT NOT NULL UNIQUE CHECK (name <> \'bad\'),
                description TEXT,
                settings_json TEXT NOT NULL DEFAULT \'{}\',
                position INTEGER NOT NULL DEFAULT 0,
                deleted_at TEXT,
                created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
            )',
        );
        $db->exec(
            'CREATE TABLE library_paths (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                library_id INTEGER NOT NULL,
                path TEXT NOT NULL,
                media_type TEXT NOT NULL DEFAULT \'unknown\',
                title_depth INTEGER NOT NULL DEFAULT 1,
                media_manager_connection_id INTEGER,
                settings_json TEXT NOT NULL DEFAULT \'{}\',
                position INTEGER NOT NULL DEFAULT 0,
                deleted_at TEXT,
                first_scan_started_at TEXT,
                created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
            )',
        );
        // Present so the ONLY reason this sync fails is the CHECK constraint below.
        // Without it the path-binding write fails first, and the test would still go
        // green with the constraint removed. Passing for the wrong reason.
        $db->exec(
            'CREATE TABLE library_path_media_servers (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                library_path_id INTEGER NOT NULL,
                connection_id INTEGER NOT NULL,
                created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
                UNIQUE(library_path_id, connection_id)
            )',
        );

        $repo = $this->createRepository($db);
        $libraries = [
            new Library('lib-good', 'Good', '', [
                new LibraryPath('/media/good', 'movie', 1, null, false),
            ]),
            new Library('lib-bad', 'bad', '', [
                new LibraryPath('/media/bad', 'movie', 1, null, false),
            ]),
        ];

        $result = $repo->syncFromConfig($libraries);
        self::assertTrue($result->isFailure(), 'A CHECK violation must surface as a failure, not a successful sync');

        self::assertSame(0, $db->querySingle('SELECT COUNT(*) FROM libraries'), 'The valid first library must roll back with the failing batch');
        self::assertSame(0, $db->querySingle('SELECT COUNT(*) FROM library_paths'), 'The valid first path must roll back with the failing batch');
    }

    // recomputeMediaFileLibraryAffinity()

    // The query resolves affinity once per DIRECTORY rather than once per file, and
    // only for directories whose stored library_id already disagrees with the resolved
    // one. That is what makes it affordable on a real library (~137k live rows), but it
    // is also a rewrite of a load-bearing predicate, so these tests execute it against
    // a real SQLite schema. Including the generated `directory` column it now leans on.

    public function testRecomputeAffinityAssignsLongestMatchingLibrary(): void
    {
        $db = $this->createInMemoryDb();
        $repo = $this->createRepository($db);

        $movies = $this->insertLibrary($db, ['name' => 'Movies']);
        $action = $this->insertLibrary($db, ['name' => 'Action']);
        $this->insertLibraryPath($db, $movies, '/media/movies');
        $this->insertLibraryPath($db, $action, '/media/movies/action');

        $nested = $this->insertMediaFile($db, '/media/movies/action/Film/Film.mkv');
        $parent = $this->insertMediaFile($db, '/media/movies/Comedy/Gag/Gag.mkv');
        $root = $this->insertMediaFile($db, '/media/movies/Loose.mkv');
        $outside = $this->insertMediaFile($db, '/media/other/Thing.mkv');
        // A sibling sharing a name prefix must not be swept in by the descendant match.
        $sibling = $this->insertMediaFile($db, '/media/movies2/Film.mkv');

        $result = $repo->recomputeMediaFileLibraryAffinity();
        self::assertTrue($result->isSuccess(), 'Recompute must succeed: ' . $result->getMessage());

        self::assertSame($action, $this->libraryIdOf($db, $nested), 'The deeper library path must win.');
        self::assertSame($movies, $this->libraryIdOf($db, $parent));
        self::assertSame($movies, $this->libraryIdOf($db, $root), 'A file directly in the library root belongs to it.');
        self::assertNull($this->libraryIdOf($db, $outside));
        self::assertNull($this->libraryIdOf($db, $sibling), '/media/movies2 is not under /media/movies.');
    }

    public function testRecomputeAffinityCorrectsAStaleLibraryIdAndClearsAnOrphan(): void
    {
        $db = $this->createInMemoryDb();
        $repo = $this->createRepository($db);

        $movies = $this->insertLibrary($db, ['name' => 'Movies']);
        $tv = $this->insertLibrary($db, ['name' => 'TV']);
        $this->insertLibraryPath($db, $movies, '/media/movies');
        $this->insertLibraryPath($db, $tv, '/media/tv');

        // Pointed at the wrong library, and at a library that no longer owns its path.
        $misfiled = $this->insertMediaFile($db, '/media/movies/Film/Film.mkv', libraryId: $tv);
        $orphan = $this->insertMediaFile($db, '/media/gone/Old.mkv', libraryId: $movies);

        $result = $repo->recomputeMediaFileLibraryAffinity();
        self::assertTrue($result->isSuccess());

        self::assertSame($movies, $this->libraryIdOf($db, $misfiled));
        self::assertNull($this->libraryIdOf($db, $orphan), 'A file under no active path must lose its library.');

        $data = $result->getValue();
        self::assertIsArray($data);
        self::assertSame(2, $data['updated_rows']);
    }

    public function testRecomputeAffinityLeavesSoftDeletedRowsAlone(): void
    {
        $db = $this->createInMemoryDb();
        $repo = $this->createRepository($db);

        $movies = $this->insertLibrary($db, ['name' => 'Movies']);
        $this->insertLibraryPath($db, $movies, '/media/movies');

        // Soft-deleted rows are out of scope by design: library affinity is only ever
        // populated for live rows, and purge scoping resolves paths independently
        // (see LibraryPathAffinitySql).

        // The soft-deleted row deliberately SHARES a directory with a live one. Because
        // the query is now driven by a per-directory `stale` relation, a directory that
        // needs updating is visited once and then joined back to its rows. So
        // `deleted_at IS NULL` has to be repeated on that join, or the dead row rides
        // along with its live neighbor. A soft-deleted file in a directory of its own
        // would never notice the difference.
        $deleted = $this->insertMediaFile($db, '/media/movies/Old/Old.mkv', deletedAt: '2026-01-01 00:00:00');
        $live = $this->insertMediaFile($db, '/media/movies/Old/New.mkv');

        self::assertTrue($repo->recomputeMediaFileLibraryAffinity()->isSuccess());
        self::assertNull($this->libraryIdOf($db, $deleted));
        self::assertSame($movies, $this->libraryIdOf($db, $live));
    }

    public function testRecomputeAffinityIsANoOpOnASecondRun(): void
    {
        $db = $this->createInMemoryDb();
        $repo = $this->createRepository($db);

        $movies = $this->insertLibrary($db, ['name' => 'Movies']);
        $this->insertLibraryPath($db, $movies, '/media/movies');
        $this->insertMediaFile($db, '/media/movies/Film/Film.mkv');
        $this->insertMediaFile($db, '/media/movies/Film/Extra.mkv');

        $first = $repo->recomputeMediaFileLibraryAffinity();
        self::assertTrue($first->isSuccess());
        $firstData = $first->getValue();
        self::assertIsArray($firstData);
        self::assertSame(2, $firstData['updated_rows']);

        // The steady state is the common case. Every scan launch calls this. And it
        // must touch nothing. A non-zero count here means the `stale` gate is leaking
        // and the query is rewriting rows that already hold the right value.
        $second = $repo->recomputeMediaFileLibraryAffinity();
        self::assertTrue($second->isSuccess());
        $secondData = $second->getValue();
        self::assertIsArray($secondData);
        self::assertSame(0, $secondData['updated_rows']);
    }

    public function testRecomputeAffinityIgnoresSoftDeletedLibrariesAndPaths(): void
    {
        $db = $this->createInMemoryDb();
        $repo = $this->createRepository($db);

        $live = $this->insertLibrary($db, ['name' => 'Live']);
        $dead = $this->insertLibrary($db, ['name' => 'Dead']);
        $this->insertLibraryPath($db, $live, '/media/live');
        $deadPathId = $this->insertLibraryPath($db, $live, '/media/retired');
        $this->insertLibraryPath($db, $dead, '/media/dead');
        $db->exec('UPDATE library_paths SET deleted_at = CURRENT_TIMESTAMP WHERE id = ' . $deadPathId);
        $db->exec('UPDATE libraries SET deleted_at = CURRENT_TIMESTAMP WHERE id = ' . $dead);

        $ok = $this->insertMediaFile($db, '/media/live/A/A.mkv');
        $retired = $this->insertMediaFile($db, '/media/retired/B/B.mkv', libraryId: $live);
        $orphaned = $this->insertMediaFile($db, '/media/dead/C/C.mkv', libraryId: $dead);

        self::assertTrue($repo->recomputeMediaFileLibraryAffinity()->isSuccess());

        self::assertSame($live, $this->libraryIdOf($db, $ok));
        self::assertNull($this->libraryIdOf($db, $retired), 'A soft-deleted path owns nothing.');
        self::assertNull($this->libraryIdOf($db, $orphaned), 'A soft-deleted library owns nothing.');
    }

    /**
     * The affinity inputs are the active paths of active libraries, ordered by library and
     * path, so two reads of one state compare equal and a soft-deleted path or library is
     * absent as it is to the affinity.
     */
    public function testAffinityInputsListTheActivePathsTheAffinityResolvesAgainst(): void
    {
        $db = $this->createInMemoryDb();
        $repo = $this->createRepository($db);

        $live = $this->insertLibrary($db, ['name' => 'Live']);
        $dead = $this->insertLibrary($db, ['name' => 'Dead']);
        $this->insertLibraryPath($db, $live, '/media/live/b');
        $this->insertLibraryPath($db, $live, '/media/live/a');
        $retired = $this->insertLibraryPath($db, $live, '/media/retired');
        $this->insertLibraryPath($db, $dead, '/media/dead');
        $db->exec('UPDATE library_paths SET deleted_at = CURRENT_TIMESTAMP WHERE id = ' . $retired);
        $db->exec('UPDATE libraries SET deleted_at = CURRENT_TIMESTAMP WHERE id = ' . $dead);

        $result = $repo->affinityInputs();

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame([
            ['library_id' => $live, 'path' => '/media/live/a'],
            ['library_id' => $live, 'path' => '/media/live/b'],
        ], $result->getValue());
        self::assertSame($result->getValue(), $repo->affinityInputs()->getValue());
    }

    // work folders: written with their kind, left out of every list read by default

    public function testSyncFromConfigWritesEachEntrysKind(): void
    {
        $db = $this->createInMemoryDb();

        $result = $this->createRepository($db)->syncFromConfig([
            new Library('films', 'Films', '', [new LibraryPath('/media/films', 'movie', 1, null, false)]),
            new Library('downloads', 'Downloads', '', [new LibraryPath('/downloads', 'unknown', 1, null, false)], LibraryKind::WorkFolder),
        ]);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame('library', $db->querySingle("SELECT kind FROM libraries WHERE config_key = 'films'"));
        self::assertSame('work_folder', $db->querySingle("SELECT kind FROM libraries WHERE config_key = 'downloads'"));
    }

    /** An entry whose kind changed in config.json keeps its row and takes the new kind. */
    public function testSyncFromConfigRewritesTheKindOfAnExistingRow(): void
    {
        $db = $this->createInMemoryDb();
        $id = $this->insertLibrary($db, ['config_key' => 'downloads', 'name' => 'Downloads']);

        $result = $this->createRepository($db)->syncFromConfig([
            new Library('downloads', 'Downloads', '', [new LibraryPath('/downloads', 'unknown', 1, null, false)], LibraryKind::WorkFolder),
        ]);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame('work_folder', $db->querySingle('SELECT kind FROM libraries WHERE id = ' . $id));
    }

    /**
     * A library with a work folder's name gets a row of its own. Rebinding by name across
     * kinds would hand the library the work folder's row, and with it the work folder's files.
     */
    public function testARebindByNameStaysWithinOneKind(): void
    {
        $db = $this->createInMemoryDb();
        $workFolderId = $this->insertLibrary($db, ['config_key' => 'downloads', 'name' => 'Downloads', 'kind' => 'work_folder']);

        $result = $this->createRepository($db)->syncFromConfig([
            new Library('dl', 'Downloads', '', [new LibraryPath('/media/downloads', 'movie', 1, null, false)]),
        ]);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame('downloads', $db->querySingle('SELECT config_key FROM libraries WHERE id = ' . $workFolderId));
        self::assertSame('library', $db->querySingle("SELECT kind FROM libraries WHERE config_key = 'dl'"));
        self::assertNotSame($workFolderId, $db->querySingle("SELECT id FROM libraries WHERE config_key = 'dl'"));
    }

    /**
     * Two entries with one name are refused before anything is written, because the database
     * keeps each live name once. Without the check, the second entry took the first one's row
     * by its name and left the first library with none.
     */
    public function testSyncFromConfigRefusesTwoEntriesWithOneName(): void
    {
        $db = $this->createInMemoryDb();
        $first = $this->insertLibrary($db, ['config_key' => 'movies', 'name' => 'Movies']);

        $result = $this->createRepository($db)->syncFromConfig([
            new Library('movies', 'Movies', '', []),
            new Library('movies-2', ' Movies ', '', []),
        ]);

        self::assertFalse($result->isSuccess());
        self::assertSame('Two libraries are named "Movies", and each one needs a name of its own. Rename one of them.', $result->getMessage());
        self::assertSame('movies', $db->querySingle('SELECT config_key FROM libraries WHERE id = ' . $first));
        self::assertSame(1, $db->querySingle('SELECT COUNT(*) FROM libraries'));
    }

    public function testSyncFromConfigRefusesALibraryNamedLikeAWorkFolder(): void
    {
        $result = $this->createRepository($this->createInMemoryDb())->syncFromConfig([
            new Library('downloads', 'Downloads', '', [], LibraryKind::WorkFolder),
            new Library('dl', 'Downloads', '', []),
        ]);

        self::assertFalse($result->isSuccess());
        self::assertSame('A work folder and a library are named "Downloads", and each one needs a name of its own. Rename one of them.', $result->getMessage());
    }

    /** A library whose id changed in config.json keeps its row, which the rebind by name finds. */
    public function testARebindByNameKeepsTheRowOfALibraryWhoseIdChanged(): void
    {
        $db = $this->createInMemoryDb();
        $id = $this->insertLibrary($db, ['config_key' => 'movies', 'name' => 'Movies']);

        $result = $this->createRepository($db)->syncFromConfig([new Library('films', 'Movies', '', [])]);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame('films', $db->querySingle('SELECT config_key FROM libraries WHERE id = ' . $id));
    }

    public function testTheListReadsLeaveWorkFoldersOutUnlessAskedFor(): void
    {
        $db = $this->createInMemoryDb();
        $films = $this->insertLibrary($db, ['config_key' => 'films', 'name' => 'Films']);
        $downloads = $this->insertLibrary($db, ['config_key' => 'downloads', 'name' => 'Downloads', 'kind' => 'work_folder']);
        $this->insertLibraryPath($db, $films, '/media/films');
        $workFolderPathId = $this->insertLibraryPath($db, $downloads, '/downloads');
        $repo = $this->createRepository($db);

        $names = static fn(Result $result): array => array_column(self::rowsOf($result), 'name');
        self::assertSame(['Films'], $names($repo->listLibraries()));
        self::assertSame(['Downloads', 'Films'], $names($repo->listLibraries(includeWorkFolders: true)));
        self::assertSame('work_folder', self::rowsOf($repo->listLibraries(includeWorkFolders: true))[0]['kind'] ?? null);
        self::assertSame(['Films'], $names($repo->listLibrariesWithPaths()));
        self::assertSame(['/media/films'], $repo->listPathStrings()->getValue());
        self::assertSame(['/downloads', '/media/films'], $repo->listPathStrings(includeWorkFolders: true)->getValue());
        self::assertSame(['/media/films'], $repo->listActivePaths()->getValue());
        self::assertSame([], $repo->listActivePaths([$downloads])->getValue());
        self::assertSame([], $repo->getPathById($workFolderPathId)->getValue());
        self::assertSame([$films => 'Films'], $repo->loadNameMap());
    }

    /** A new work folder avoids every key and name a row holds, removed rows included. */
    public function testTheTakenKeysAndNamesIncludeRemovedRowsOfEitherKind(): void
    {
        $db = $this->createInMemoryDb();
        $this->insertLibrary($db, ['config_key' => 'films', 'name' => 'Films']);
        $this->insertLibrary($db, ['config_key' => 'downloads', 'name' => 'Downloads', 'kind' => 'work_folder']);
        $removed = $this->insertLibrary($db, ['config_key' => 'old', 'name' => 'Old']);
        self::assertTrue($db->exec("UPDATE libraries SET deleted_at = '2026-09-01 00:00:00' WHERE id = " . $removed));

        $taken = $this->createRepository($db)->listTakenKeysAndNames()->getValue();

        self::assertEqualsCanonicalizing(
            [
                ['config_key' => 'films', 'name' => 'Films'],
                ['config_key' => 'downloads', 'name' => 'Downloads'],
                ['config_key' => 'old', 'name' => 'Old'],
            ],
            $taken,
        );
    }

    /**
     * The media table hides every work folder, a removed one included, and every removed
     * library, and no library in use.
     */
    public function testTheHiddenLibraryIdsAreEveryWorkFolderAndEveryRemovedLibrary(): void
    {
        $db = $this->createInMemoryDb();
        $this->insertLibrary($db, ['config_key' => 'films', 'name' => 'Films']);
        $downloads = $this->insertLibrary($db, ['config_key' => 'downloads', 'name' => 'Downloads', 'kind' => 'work_folder']);
        $removed = $this->insertLibrary($db, ['config_key' => 'old', 'name' => 'Old', 'kind' => 'work_folder']);
        $gone = $this->insertLibrary($db, ['config_key' => 'shows', 'name' => 'Shows']);
        self::assertTrue($db->exec("UPDATE libraries SET deleted_at = '2026-09-01 00:00:00' WHERE id IN (" . $removed . ', ' . $gone . ')'));

        self::assertSame([$downloads, $removed, $gone], $this->createRepository($db)->listHiddenLibraryIds()->getValue());
    }

    /** A work folder's files carry its id, which `purgeByLibrary()` and the orphan count read. */
    public function testRecomputeAffinityGivesAWorkFoldersFilesItsId(): void
    {
        $db = $this->createInMemoryDb();
        $downloads = $this->insertLibrary($db, ['name' => 'Downloads', 'kind' => 'work_folder']);
        $this->insertLibraryPath($db, $downloads, '/downloads');
        $file = $this->insertMediaFile($db, '/downloads/Film/Film.srt');

        $result = $this->createRepository($db)->recomputeMediaFileLibraryAffinity();

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame($downloads, $this->libraryIdOf($db, $file));
    }

    /**
     * The recompute a save runs reads only the files under the paths it changed. A file under
     * another path keeps the library it holds, even a wrong one, which only the whole-table
     * recompute corrects, so this fails when a save goes back to reading every file.
     */
    public function testRecomputeAffinityUnderAPathPointsOnlyItsFilesAtTheirLibrary(): void
    {
        $db = $this->createInMemoryDb();
        $films = $this->insertLibrary($db, ['name' => 'Films']);
        $shows = $this->insertLibrary($db, ['name' => 'Shows']);
        $this->insertLibraryPath($db, $films, '/media/4K');
        $this->insertLibraryPath($db, $shows, '/media/shows');
        $moved = $this->insertMediaFile($db, '/media/4K/Film (2020)/Film.mkv', $shows);
        $direct = $this->insertMediaFile($db, '/media/4K/Loose.mkv', $shows);
        $elsewhere = $this->insertMediaFile($db, '/media/shows/Show/S01E01.mkv', $films);
        $repository = $this->createRepository($db);

        $result = $repository->recomputeMediaFileLibraryAffinityUnder(['/media/4K']);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(2, $result->getValue()['updated_rows'] ?? null);
        self::assertSame([$films, $films, $films], [$this->libraryIdOf($db, $moved), $this->libraryIdOf($db, $direct), $this->libraryIdOf($db, $elsewhere)]);
        self::assertSame(0, $repository->recomputeMediaFileLibraryAffinityUnder([])->getValue()['updated_rows'] ?? null);
        self::assertTrue($repository->recomputeMediaFileLibraryAffinity()->isSuccess());
        self::assertSame($shows, $this->libraryIdOf($db, $elsewhere));
    }

    /** A fresh install holds no file, and a removed file or library does not count either. */
    public function testHasLibraryFilesIsFalseUntilALiveLibraryHoldsALiveFile(): void
    {
        $db = $this->createInMemoryDb();
        $repo = $this->createRepository($db);
        self::assertFalse($repo->hasLibraryFiles()->getValue());

        $films = $this->insertLibrary($db, ['config_key' => 'films', 'name' => 'Films']);
        self::assertFalse($repo->hasLibraryFiles()->getValue());

        $this->insertMediaFile($db, '/films/Gone/Gone.mkv', $films, '2026-11-01 00:00:00');
        self::assertFalse($repo->hasLibraryFiles()->getValue());

        $old = $this->insertLibrary($db, ['config_key' => 'old', 'name' => 'Old']);
        $this->insertMediaFile($db, '/old/Film/Film.mkv', $old);
        self::assertTrue($db->exec("UPDATE libraries SET deleted_at = '2026-11-01 00:00:00' WHERE id = " . $old));
        self::assertFalse($repo->hasLibraryFiles()->getValue());

        $this->insertMediaFile($db, '/films/Film/Film.mkv', $films);
        self::assertTrue($repo->hasLibraryFiles()->getValue());
    }

    /** The library band covers libraries only, so a work folder's files leave the answer false. */
    public function testHasLibraryFilesLeavesWorkFoldersOut(): void
    {
        $db = $this->createInMemoryDb();
        $downloads = $this->insertLibrary($db, ['name' => 'Downloads', 'kind' => 'work_folder']);
        $this->insertMediaFile($db, '/downloads/Film/Film.mkv', $downloads);

        self::assertFalse($this->createRepository($db)->hasLibraryFiles()->getValue());
    }

    /**
     * @param Result<mixed> $result
     * @return list<array<mixed>>
     */
    private static function rowsOf(Result $result): array
    {
        self::assertTrue($result->isSuccess(), $result->getMessage());
        $rows = [];
        foreach ((array) $result->getValue() as $row) {
            self::assertIsArray($row);
            $rows[] = $row;
        }

        return $rows;
    }

    private function insertMediaFile(
        SqliteConnection $db,
        string $filePath,
        ?int $libraryId = null,
        ?string $deletedAt = null,
    ): int {
        $stmt = $db->prepare(
            'INSERT INTO media_files (file_path, filename, library_id, deleted_at)
             VALUES (:file_path, :filename, :library_id, :deleted_at)',
        );
        self::assertNotFalse($stmt);

        $stmt->bindValue(':file_path', $filePath, SQLITE3_TEXT);
        $stmt->bindValue(':filename', basename($filePath), SQLITE3_TEXT);
        $stmt->bindValue(':library_id', $libraryId, $libraryId === null ? SQLITE3_NULL : SQLITE3_INTEGER);
        $stmt->bindValue(':deleted_at', $deletedAt, $deletedAt === null ? SQLITE3_NULL : SQLITE3_TEXT);

        $result = $stmt->execute();
        self::assertNotFalse($result);

        return (int) $db->lastInsertRowID();
    }

    private function libraryIdOf(SqliteConnection $db, int $mediaFileId): ?int
    {
        $stmt = $db->prepare('SELECT library_id FROM media_files WHERE id = :id');
        self::assertNotFalse($stmt);
        $stmt->bindValue(':id', $mediaFileId, SQLITE3_INTEGER);

        $result = $stmt->execute();
        self::assertNotFalse($result);
        $row = $result->fetchArray(SQLITE3_ASSOC);
        self::assertIsArray($row);

        $libraryId = $row['library_id'] ?? null;
        if ($libraryId === null) {
            return null;
        }
        self::assertIsInt($libraryId);

        return $libraryId;
    }

    /**
     * The stale directories are packed into writes of one library each, with at most
     * LIBRARY_AFFINITY_CHUNK_FILES files and LIBRARY_AFFINITY_CHUNK_DIRECTORIES directories, and a directory
     * that holds a whole chunk or more is written alone without closing the chunk it interrupts.
     */
    public function testAffinityChunksPackDirectoriesByLibraryAndFiles(): void
    {
        $rows = [
            ['directory' => '/a', 'library_id' => 1, 'files' => 15_000],
            ['directory' => '/big', 'library_id' => 1, 'files' => 30_000],
            ['directory' => '/b', 'library_id' => 1, 'files' => 4_000],
            ['directory' => '/c', 'library_id' => 1, 'files' => 2_000],
            ['directory' => '/gone', 'library_id' => null, 'files' => 3],
            ['directory' => '/d', 'library_id' => 2, 'files' => 1],
        ];

        self::assertSame([
            [1, ['/big']],
            [1, ['/a', '/b']],
            [1, ['/c']],
            [null, ['/gone']],
            [2, ['/d']],
        ], LibraryRepository::affinityChunks($rows));

        $many = [];
        for ($index = 0; $index < SettingsRegistry::LIBRARY_AFFINITY_CHUNK_DIRECTORIES + 1; $index++) {
            $many[] = ['directory' => '/m' . $index, 'library_id' => 3, 'files' => 1];
        }
        $chunks = LibraryRepository::affinityChunks($many);
        self::assertCount(2, $chunks);
        self::assertCount(SettingsRegistry::LIBRARY_AFFINITY_CHUNK_DIRECTORIES, $chunks[0][1]);
    }

}
