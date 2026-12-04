<?php

declare(strict_types=1);

namespace Tests\Integration\MediaManager;

use App\Config\Model\Library;
use App\Config\Model\LibraryPath;
use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionRepository;
use App\Core\Cache\VersionedCache;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\SystemMonotonicClock;
use App\Library\Files\MediaWriteTransaction;
use App\Library\Identity\MediaIdentityRepository;
use App\Library\Libraries\LibraryRepository;
use App\Library\TitleNames\TitleNameRepository;
use App\MediaManager\Repositories\MediaManagerConnectionPurge;
use App\MediaManager\Repositories\MediaManagerSatelliteRepository;
use App\MediaManager\Repositories\MediaManagerTitleRepository;
use App\Web\Repositories\MediaManagerLookupRepository;
use PHPUnit\Framework\TestCase;
use Tests\Support\Tasks\CreatesMigratedJobDatabase;

/** Exercises library rebind selection and satellite replacement through the real SQLite repositories. */
final class MediaManagerRebindTest extends TestCase
{
    use CreatesMigratedJobDatabase;

    private const string NOW = '2026-10-24 16:00:00';
    private MediaManagerSatelliteRepository $satellites;
    private MediaManagerTitleRepository $titles;
    private LibraryRepository $libraries;
    private MediaWriteTransaction $writes;

    protected function setUp(): void
    {
        $this->createJobDatabase();
        $this->db->exec("INSERT INTO connections (id, config_key, name, type, api_key) VALUES
            (10, 'hd', 'HD', 'radarr', 'spy'), (20, '4k', '4K', 'radarr', 'spy')");
        $this->db->exec("INSERT INTO media_titles (id, title_path, kind, created_at, updated_at) VALUES
            (1, '/movies/Title', 'movie', CURRENT_TIMESTAMP, CURRENT_TIMESTAMP),
            (2, '/movies sibling/Title', 'movie', CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)");
        $this->db->exec("INSERT INTO mediamanager_titles
            (media_title_id, connection_id, service, remote_id, remote_updated_at, created_at, updated_at) VALUES
            (1, 10, 'radarr', '111', CURRENT_TIMESTAMP, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP),
            (2, 10, 'radarr', '112', CURRENT_TIMESTAMP, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)");
        $cache = self::createStub(VersionedCache::class);
        $cache->method('get')->willReturnCallback(static fn(string $namespace, string $key, callable $loader): mixed => $loader());
        $cache->method('bump')->willReturn(Result::successWithInt(1));
        $factory = new SqliteRunnerFactory();
        $handler = new ResultHandler($this->logger);
        $this->satellites = new MediaManagerSatelliteRepository(
            $this->library,
            $this->logger,
            $factory,
            $cache,
            new MediaIdentityRepository($this->library, $this->logger, $factory),
            $handler,
        );
        $this->titles = new MediaManagerTitleRepository(
            $this->library,
            $this->logger,
            $factory,
            new TitleNameRepository($this->library, $this->logger, $factory),
        );
        $this->libraries = new LibraryRepository(new SystemMonotonicClock(), $this->library, $factory, $this->logger, $cache, $handler);
        $this->writes = new MediaWriteTransaction($this->library, $this->logger, $factory);
        $this->bind('hd');
    }

    protected function tearDown(): void
    {
        $this->closeJobDatabase();
    }

    /** A rebind schedules a title whose old connection already holds a complete row. */
    public function testQuickSyncSelectsTheNewlyBoundConnectionsMissingRow(): void
    {
        self::assertSame([], $this->satellites->findTitlesNeedingSync());
        $this->bind('4k');
        self::assertSame([1], array_column($this->satellites->findTitlesNeedingSync(), 'id'));
        self::assertSame([1], array_column($this->satellites->findTitlesNeedingSync('/movies'), 'id'));
        self::assertSame([], $this->satellites->findTitlesNeedingSync('/movies sibling'));
        self::assertSame(10, $this->pick());
    }

    /** The new bound row removes the old title and subordinate satellites while preserving identity and restore history. */
    public function testWritingTheBoundRowReplacesEveryOldSatelliteGrain(): void
    {
        $this->seedChildren();
        $this->bind('4k');
        $this->writeBoundTitle();
        self::assertSame(20, $this->pick());
        foreach (['mediamanager_titles', 'mediamanager_volumes', 'mediamanager_entries', 'mediamanager_files'] as $table) {
            self::assertSame($table === 'mediamanager_titles' ? 1 : 0, $this->db->querySingle('SELECT count(*) FROM ' . $table . ' WHERE connection_id = 10'));
        }
        self::assertSame(0, $this->db->querySingle('SELECT count(*) FROM mediamanager_file_custom_formats'));
        self::assertSame(0, $this->db->querySingle('SELECT count(*) FROM media_title_names WHERE connection_id = 10'));
        self::assertSame(1, $this->db->querySingle('SELECT count(*) FROM media_file_unmonitored_items'));
        foreach (['media_items', 'media_volumes', 'media_entries'] as $table) {
            self::assertSame(1, $this->db->querySingle('SELECT count(*) FROM ' . $table));
        }
        self::assertSame(2, $this->db->querySingle('SELECT count(*) FROM media_titles'));
        self::assertSame([], $this->satellites->findTitlesNeedingSync());
    }

    /** Disabling an instance keeps its rows and their winning metadata. */
    public function testDisabledConnectionRowsStay(): void
    {
        $factory = new SqliteRunnerFactory();
        $connections = new ConnectionRepository(
            $this->library,
            $factory,
            $this->logger,
            new MediaManagerConnectionPurge($this->library, $this->logger, $factory),
            new \App\Connections\Registry\ConnectionDataClearRepository($this->library, $this->logger, $factory),
        );
        $result = $connections->syncFromConfig([
            new Connection('hd', 'HD', 'radarr', false, 'spy.invalid', 80, false, '', 'spy', ''),
            new Connection('4k', '4K', 'radarr', true, 'spy.invalid', 80, false, '', 'spy', ''),
        ])->log(new ResultHandler($this->logger), __METHOD__);
        self::assertTrue($result->isSuccess());
        self::assertSame(10, $this->pick());
        self::assertSame([], $this->satellites->findTitlesNeedingSync());
        self::assertSame(2, $this->db->querySingle('SELECT count(*) FROM mediamanager_titles WHERE connection_id = 10'));
    }

    /** A rebind removes a deleted instance's winning row before the type map resolves the live instance. */
    public function testReboundTypeMapUsesTheLiveConnection(): void
    {
        $this->bind('4k');
        $this->db->exec('UPDATE connections SET deleted_at = CURRENT_TIMESTAMP WHERE id = 10');
        $this->writeBoundTitle();
        $lookup = new MediaManagerLookupRepository($this->library, $this->logger, new SqliteRunnerFactory());
        $map = $lookup->loadTitleConnectionTypeMap([1])->log(new ResultHandler($this->logger), __METHOD__);
        self::assertTrue($map->isSuccess());
        self::assertSame([1 => 'radarr'], $map->getValue());
        self::assertSame(20, $this->pick());
    }

    /** A failed cleanup rolls back the new title row together with every old satellite deletion. */
    public function testCleanupFailureKeepsTheOldRowsAndRollsBackTheNewRow(): void
    {
        $this->seedChildren();
        $this->bind('4k');
        $this->db->enableExceptions(false);
        $this->db->exec("CREATE TRIGGER refuse_rebind BEFORE DELETE ON mediamanager_titles
            BEGIN SELECT RAISE(ABORT, 'rebind refused'); END");
        $result = $this->writes->run(fn() => $this->titles->upsertTitle(1, 20, ['remote_id' => 211], self::NOW));
        self::assertNotNull($result);
        self::assertTrue($result->isFailure());
        $result->log(new ResultHandler($this->logger), __METHOD__);
        self::assertSame(10, $this->pick());
        self::assertSame(0, $this->db->querySingle('SELECT count(*) FROM mediamanager_titles WHERE connection_id = 20'));
        self::assertSame(1, $this->db->querySingle('SELECT count(*) FROM mediamanager_files WHERE connection_id = 10'));
        self::assertSame(1, $this->db->querySingle('SELECT count(*) FROM mediamanager_file_custom_formats'));
    }

    /** An unchanged bound row still schedules cleanup when the previous instance remains. */
    public function testExistingNewRowStillRequiresCleanup(): void
    {
        $this->writeBoundTitle();
        $this->bind('4k');
        self::assertSame([1], array_column($this->satellites->findTitlesNeedingSync(), 'id'));
        $held = $this->titles->holdsTitle(1, 20, ['remote_id' => 211])->log(new ResultHandler($this->logger), __METHOD__);
        self::assertTrue($held->isSuccess());
        self::assertFalse($held->getValue());
        $this->writeBoundTitle();
        self::assertSame(20, $this->pick());
    }

    /** Writing an unbound instance cannot remove the library's current instance. */
    public function testUnboundWriterKeepsTheBoundInstancesRows(): void
    {
        $this->writeBoundTitle();
        self::assertSame(10, $this->pick());
        self::assertSame(2, $this->db->querySingle('SELECT count(*) FROM mediamanager_titles WHERE media_title_id = 1'));
    }

    private function bind(string $key): void
    {
        $result = $this->libraries->syncFromConfig([new Library('movies', 'Movies', '', [new LibraryPath('/movies', 'movie', 1, $key, false)])]);
        $result->log(new ResultHandler($this->logger), __METHOD__);
        self::assertTrue($result->isSuccess(), $result->getMessage());
    }

    private function writeBoundTitle(): void
    {
        $result = $this->writes->run(fn() => $this->titles->upsertTitle(1, 20, ['remote_id' => 211], self::NOW));
        self::assertNotNull($result);
        $result->log(new ResultHandler($this->logger), __METHOD__);
        self::assertTrue($result->isSuccess(), $result->getMessage());
    }

    private function pick(): ?int
    {
        $result = $this->satellites->findTitleByPath('/movies/Title')->log(new ResultHandler($this->logger), __METHOD__);
        self::assertTrue($result->isSuccess());
        return $result->getValue()['connection_id'] ?? null;
    }

    /** Synthetic subordinate rows exercise all grains even though a movie normally has none. */
    private function seedChildren(): void
    {
        $this->satellites->upsertEpisode(1, 10, ['season' => 1, 'episode' => 1, 'remote_id' => 7], self::NOW, true);
        $volume = $this->satellites->findVolumeId(1, 1);
        $this->satellites->upsertVolume($volume, 10, true, self::NOW);
        $this->db->exec("INSERT INTO media_items (id, media_title_id, created_at, updated_at) VALUES (1, 1, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)");
        $this->db->exec("INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at)
            VALUES (1, 1, '/movies/Title/a.mkv', 'a.mkv', 'mkv', 1, 1, CURRENT_TIMESTAMP)");
        $this->satellites->upsertServarrCustomFormats(10, [['id' => 7, 'name' => 'HD']]);
        self::assertTrue($this->satellites->upsertFile(1, 10, ['remote_file_id' => 7, 'custom_formats' => [7]], self::NOW));
        $this->db->exec("INSERT INTO media_file_unmonitored_items (media_file_id, connection_id, target, remote_id, unmonitored_at)
            VALUES (1, 10, 'movie', 111, CURRENT_TIMESTAMP)");
        $this->db->exec("INSERT INTO media_title_names (media_title_id, connection_id, kind, name, name_normalized)
            VALUES (1, 10, 'original', 'Old title', 'old title')");
    }
}
