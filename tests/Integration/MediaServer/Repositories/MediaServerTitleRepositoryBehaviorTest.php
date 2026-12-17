<?php

declare(strict_types=1);

namespace Tests\Integration\MediaServer\Repositories;

use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Models\LogLevel;
use App\MediaServer\MediaServerService;
use App\MediaServer\Repositories\MediaServerTitleRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\MediaServerSatelliteDatabase;

final class MediaServerTitleRepositoryBehaviorTest extends TestCase
{
    use AssertsResults;
    use MediaServerSatelliteDatabase;

    private const string NOW = '2026-10-06 12:00:00';
    private MainDatabase $titleDatabase;
    private MediaServerTitleRepository $repository;
    private SpyLogger $logger;

    protected function setUp(): void
    {
        $this->setUpSatelliteDatabase();
        $this->titleDatabase = $this->mainDatabase();
        $this->logger = new SpyLogger();
        $this->repository = new MediaServerTitleRepository($this->titleDatabase, new SqliteRunnerFactory(), $this->logger);
        $this->db()->exec("INSERT INTO connections (id, config_key, name, type) VALUES (1, 'plex-first', 'First', 'plex'), (2, 'plex-second', 'Second', 'plex')");
        $this->seedTitleChain(1, '/Media/First', '/Media/First/one.mkv');
        $this->seedTitleChain(2, '/Media/Second', '/Media/Second/two.mkv');
    }

    public function testEnrichmentUpdatesOnlyTheMatchedConnectionAndRemoteId(): void
    {
        self::assertSucceeded($this->repository->upsertTitle(1, MediaServerService::from('plex'), 1, ['remote_id' => 'remote', 'title' => 'Listing Title'], self::NOW));
        self::assertSucceeded($this->repository->upsertTitle(2, MediaServerService::from('plex'), 2, ['remote_id' => 'remote'], self::NOW));
        self::assertSucceeded($this->repository->upsertTitle(1, MediaServerService::from('plex'), 2, ['remote_id' => 'other'], self::NOW));
        $this->repository->updateTitleEnrichment(1, 'remote', $this->enrichment(), '2026-10-06 13:00:00');
        self::assertSame(
            ['Listing Title', '7.2', '8.3', '91', '88', '["Kids"]', '["Favorites"]', self::NOW, '2026-10-06 13:00:00'],
            [
                $this->scalar("SELECT title FROM mediaserver_titles WHERE connection_id = 1 AND remote_id = 'remote'"),
                $this->scalar('SELECT rating_imdb FROM mediaserver_titles WHERE media_title_id = 1'),
                $this->scalar('SELECT rating_tmdb FROM mediaserver_titles WHERE media_title_id = 1'),
                $this->scalar('SELECT rating_rt_critic FROM mediaserver_titles WHERE media_title_id = 1'),
                $this->scalar('SELECT rating_rt_audience FROM mediaserver_titles WHERE media_title_id = 1'),
                $this->scalar('SELECT labels_json FROM mediaserver_titles WHERE media_title_id = 1'),
                $this->scalar('SELECT collections_json FROM mediaserver_titles WHERE media_title_id = 1'),
                $this->scalar('SELECT created_at FROM mediaserver_titles WHERE media_title_id = 1'),
                $this->scalar('SELECT updated_at FROM mediaserver_titles WHERE media_title_id = 1'),
            ],
        );
        self::assertSame(2, $this->rowCount("SELECT COUNT(*) FROM mediaserver_titles WHERE media_title_id = 2 AND rating_imdb IS NULL AND updated_at = '2026-10-06 12:00:00'"));
        $this->repository->updateTitleEnrichment(1, 'unmatched', $this->enrichment(), self::NOW);
        self::assertSame(3, $this->rowCount('SELECT COUNT(*) FROM mediaserver_titles'));
    }

    /** The IDs of the items one connection holds of the titles at the folders asked, and of no other connection or title. */
    public function testHeldItemIdsAreTheConnectionsItemsOfTheTitlesAtTheFolders(): void
    {
        self::assertSucceeded($this->repository->upsertTitle(1, MediaServerService::from('plex'), 1, ['remote_id' => '41'], self::NOW));
        self::assertSucceeded($this->repository->upsertTitle(1, MediaServerService::from('plex'), 1, ['remote_id' => '43', 'remote_library_id' => '9'], self::NOW));
        self::assertSucceeded($this->repository->upsertTitle(2, MediaServerService::from('plex'), 1, ['remote_id' => '77'], self::NOW));
        self::assertSucceeded($this->repository->upsertTitle(1, MediaServerService::from('plex'), 2, ['remote_id' => '42'], self::NOW));

        self::assertSame(['41', '43'], self::assertSucceeded($this->repository->heldItemIds('plex-first', ['/Media/First', '/Media/Gone'])));
        self::assertSame(['77'], $this->repository->heldItemIds('plex-second', ['/Media/First'])->getValue());
        self::assertSame([], $this->repository->heldItemIds('plex-first', [''])->getValue());
        $this->titleDatabase->getDb()->exec("UPDATE connections SET enabled = 0 WHERE config_key = 'plex-second'");
        self::assertSame([], $this->repository->heldItemIds('plex-second', ['/Media/First'])->getValue(), 'A connection that is off holds nothing to refresh.');
    }

    public function testRemoteResolutionTrimsAndChunksWithoutCrossingAConnectionOrService(): void
    {
        foreach ([[1, MediaServerService::from('plex'), 1, 'first'], [1, MediaServerService::from('plex'), 2, 'last'], [2, MediaServerService::from('plex'), 2, 'foreign'], [1, MediaServerService::from('emby'), 2, 'wrong-service'], [1, MediaServerService::from('plex'), null, 'unmatched'], [1, MediaServerService::from('plex'), 1, ' ']] as [$connection, $service, $title, $remote]) {
            $result = $this->repository->upsertTitle($connection, $service, $title, ['remote_id' => $remote], self::NOW);
            if ($title === null) {
                self::assertTrue($result->isFailure());
                continue;
            }
            self::assertSucceeded($result);
        }
        $ids = array_merge([' first ', '', ' ', 'first', 'foreign', 'wrong-service', 'unmatched', ' '], array_map(static fn(int $id): string => 'missing-' . $id, range(1, 401)), ['last']);
        self::assertSame(['first' => 1, 'last' => 2], $this->repository->resolveTitleIdsByRemoteIds(1, MediaServerService::from('plex'), $ids));
        self::assertSame([], $this->repository->resolveTitleIdsByRemoteIds(1, MediaServerService::from('plex'), [' ', '']));
    }

    public function testAReadFailureAfterTheFirstChunkDiscardsThePartialMap(): void
    {
        self::assertSucceeded($this->repository->upsertTitle(1, MediaServerService::from('plex'), 1, ['remote_id' => 'first'], self::NOW));
        $db = $this->titleDatabase->getDb();
        $firstRemoteId = 'first';
        $db->setAuthorizer(static function (int $action) use ($firstRemoteId): int {
            if ($action !== 21) {
                return \SQLite3::OK;
            }
            foreach (debug_backtrace() as $frame) {
                if (($frame['class'] ?? '') === \App\Core\Database\SqliteStatementRunner::class && ($frame['args'][2] ?? null) === 'resolveTitleIdsByRemoteIds') {
                    return is_array($frame['args'][1] ?? null) && is_array($frame['args'][1][':r0'] ?? null) && ($frame['args'][1][':r0'][0] ?? null) === $firstRemoteId ? \SQLite3::OK : \SQLite3::DENY;
                }
            }
            return \SQLite3::OK;
        });
        try {
            $ids = array_merge(['first'], array_map(static fn(int $id): string => 'missing-' . $id, range(1, 401)));
            self::assertSame([], $this->repository->resolveTitleIdsByRemoteIds(1, MediaServerService::from('plex'), $ids));
        } finally {
            $db->setAuthorizer(null);
        }
    }

    #[DataProvider('writeFailures')]
    public function testFailedWritesLogAnErrorAndKeepTheStoredRow(string $operation, bool $execute): void
    {
        self::assertSucceeded($this->repository->upsertTitle(1, MediaServerService::from('plex'), 1, ['remote_id' => 'remote', 'title' => 'Original'], self::NOW));
        if ($execute) {
            $this->db()->exec("CREATE TRIGGER refuse_title_update BEFORE UPDATE ON mediaserver_titles BEGIN SELECT RAISE(ABORT, 'title update refused'); END");
        } else {
            $this->titleDatabase->getDb()->exec('ALTER TABLE mediaserver_titles RENAME TO unavailable_titles');
        }
        if ($operation === 'upsert') {
            self::assertTrue($this->repository->upsertTitle(1, MediaServerService::from('plex'), 1, ['remote_id' => 'remote', 'title' => 'Replacement'], self::NOW)->isFailure());
        } else {
            $this->repository->updateTitleEnrichment(1, 'remote', $this->enrichment(), self::NOW);
        }
        self::assertNotEmpty($this->logger->messagesAt(LogLevel::Error));
        if ($execute) {
            self::assertSame(['Original', ''], [$this->scalar('SELECT title FROM mediaserver_titles'), $this->scalar('SELECT rating_imdb FROM mediaserver_titles')]);
        }
    }

    /** @return iterable<string, array{string, bool}> */
    public static function writeFailures(): iterable
    {
        foreach (['upsert', 'enrichment'] as $operation) {
            yield $operation . ' prepare' => [$operation, false];
            yield $operation . ' execute' => [$operation, true];
        }
    }

    /** @return array{rating_imdb: float, rating_tmdb: float, rating_rt_critic: int, rating_rt_audience: int, genres: list<string>, labels: list<string>, collections: list<string>} */
    private function enrichment(): array
    {
        return ['rating_imdb' => 7.2, 'rating_tmdb' => 8.3, 'rating_rt_critic' => 91, 'rating_rt_audience' => 88, 'genres' => ['Drama'], 'labels' => ['Kids'], 'collections' => ['Favorites']];
    }
}
