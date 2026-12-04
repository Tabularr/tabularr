<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Libraries;

use App\Config\Model\Library;
use App\Config\Model\LibraryPath;
use App\Core\Cache\VersionedCache;
use App\Core\Models\Result;
use App\Core\Models\ResultSubtype;
use App\Core\Utils\ResultHandler;
use App\Library\Libraries\LibraryRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\LibraryMutationDatabaseTest;

/** Pins complete library projections and atomic synchronization failures. */
final class LibraryRepositoryMutationTest extends LibraryMutationDatabaseTest
{
    public function testSyncRetainsConnectionsFlagsAndDescriptionAcrossInsertAndUpdate(): void
    {
        $this->exec("INSERT INTO connections (id, config_key, name, type) VALUES
            (1, 'manager', 'Manager', 'sonarr'), (2, 'server', 'Server', 'plex')");
        $repo = $this->repository();
        $path = new LibraryPath('/media', 'series', 3, 'manager', false, ['server']);
        self::assertSucceeded($repo->syncFromConfig([new Library(' series ', ' Series ', ' Description ', [$path]) ]));
        $expectedPath = ['id' => 1, 'path' => '/media', 'media_type' => 'series', 'title_depth' => 3,
            'connection_id' => 1, 'connection_config_key' => 'manager', 'media_servers' => ['server']];
        self::assertSame([['id' => 1, 'config_key' => 'series', 'name' => 'Series', 'description' => 'Description',
            'paths' => [$expectedPath]]], self::assertSucceeded($repo->listLibrariesWithPaths()));
        self::assertSame(['id' => 1, 'library_id' => 1, 'path' => '/media'], self::assertSucceeded($repo->getPathById(1)));
        self::assertSame(['/media'], self::assertSucceeded($repo->listPathStrings([])));

        $path = new LibraryPath('/MEDIA', 'music', 2, null, false, []);
        self::assertSucceeded($repo->syncFromConfig([new Library('series', 'Renamed', 'Updated', [$path]) ]));
        $expectedPath = array_replace($expectedPath, ['path' => '/MEDIA', 'media_type' => 'music', 'title_depth' => 2,
            'connection_id' => null, 'connection_config_key' => null, 'media_servers' => []]);
        self::assertSame([['id' => 1, 'config_key' => 'series', 'name' => 'Renamed', 'description' => 'Updated',
            'paths' => [$expectedPath]]], self::assertSucceeded($repo->listLibrariesWithPaths()));
    }

    public function testPreflightNormalizesKeysAndPathsAndDeduplicatesRemovedPaths(): void
    {
        $this->exec("INSERT INTO libraries (id, config_key, name) VALUES (1, ' series ', 'Series'), (2, 'gone', 'Gone')");
        $this->exec("INSERT INTO library_paths (library_id, path) VALUES (1, ' /MEDIA '), (1, '/remove'), (2, '/remove')");
        $library = new Library(' series ', 'Series', '', [new LibraryPath(' /media ', 'series', 1, null, false)]);
        self::assertSame(['/remove'], self::assertSucceeded($this->repository()->capturePathsForRemovedLibraries([$library])));
    }

    #[DataProvider('refusedWrites')]
    public function testSyncFailurePreservesTheExistingProjection(string $table, string $operation): void
    {
        $repo = $this->repository();
        $original = new Library('series', 'Series', 'Original', [new LibraryPath('/media', 'series', 1, null, false)]);
        self::assertSucceeded($repo->syncFromConfig([$original]));
        $before = self::assertSucceeded($repo->listLibrariesWithPaths());
        $this->exec("CREATE TRIGGER refuse_sync BEFORE {$operation} ON {$table}
            BEGIN SELECT RAISE(ABORT, 'sync refused'); END");
        $changed = new Library('series', 'Changed', 'Changed', [new LibraryPath('/new', 'music', 2, null, false)]);
        self::assertSame(ResultSubtype::DatabaseFailure, $repo->syncFromConfig([$changed])->getSubtype());
        self::assertSame($before, self::assertSucceeded($repo->listLibrariesWithPaths()));
    }

    /** @return iterable<string, array{string, string}> */
    public static function refusedWrites(): iterable
    {
        yield 'library update' => ['libraries', 'UPDATE'];
        yield 'path insert' => ['library_paths', 'INSERT'];
        yield 'path retirement' => ['library_paths', 'UPDATE'];
    }

    public function testReadFailuresRetainTheirDatabaseSubtype(): void
    {
        $repo = $this->repository();
        $this->exec('DROP TABLE libraries');
        foreach ([$repo->listHiddenLibraryIds(), $repo->listTakenKeysAndNames(), $repo->listLibraries(),
            $repo->listLibrariesWithPaths(), $repo->getPathById(1)] as $result) {
            self::assertSame(ResultSubtype::DatabaseFailure, $result->getSubtype());
        }
    }

    private function repository(): LibraryRepository
    {
        $cache = self::createStub(VersionedCache::class);
        $cache->method('get')->willReturnCallback(static fn(string $namespace, string $key, callable $loader): mixed => $loader());
        $cache->method('bump')->willReturn(Result::success());
        return new LibraryRepository(
            new \App\Core\Utils\SystemMonotonicClock(),
            $this->main,
            $this->factory,
            $this->logger,
            $cache,
            self::createStub(ResultHandler::class),
        );
    }
}
