<?php

declare(strict_types=1);

namespace Tests\Integration\Contracts;

use App\Connections\Servarr\Clients\LidarrAlbumClient;
use App\Connections\Servarr\Clients\LidarrTrackClient;
use App\Connections\Servarr\Clients\LidarrTrackFileClient;
use App\Connections\Servarr\Clients\ServarrBulkClient;
use App\Connections\Servarr\Clients\ServarrCustomFormatClient;
use App\Connections\Servarr\Clients\ServarrFetchFailureTracker;
use App\Connections\Servarr\Clients\ServarrFilesClient;
use App\Connections\Servarr\Clients\ServarrItemClient;
use App\Connections\Servarr\Clients\ServarrLookupClient;
use App\Connections\Servarr\Clients\ServarrQualityProfileClient;
use App\Connections\Servarr\Clients\ServarrTagClient;
use App\Connections\Servarr\Clients\SonarrEpisodeClient;
use App\Connections\Servarr\Models\ServarrContext;
use App\Connections\Servarr\Models\ServarrTypeMeta;
use App\Connections\Servarr\Resolution\LidarrArtistResolver;
use App\Connections\Servarr\Services\ServarrContextProcessor;
use App\Connections\Servarr\Services\ServarrRootFolderRecorder;
use App\Connections\Servarr\Services\ServarrSyncService;
use App\Connections\Servarr\Sync\ServarrFileSync;
use App\Connections\Servarr\Updates\ServarrOwedPathSender;
use App\Core\Cache\VersionedCache;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\ResultHandler;
use App\Library\Exclusions\ScanExclusionPolicyFactory;
use App\Library\Files\MediaWriteTransaction;
use App\Library\Identity\MediaIdentityRepository;
use App\Library\Merge\MetadataMergeService;
use App\Library\Scanner\ScanFence;
use App\Library\TitleNames\TitleNameRepository;
use App\MediaManager\Repositories\MediaManagerSatelliteRepository;
use App\MediaManager\Repositories\MediaManagerTitleAbsenceRepository;
use App\MediaManager\Repositories\MediaManagerTitleRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Connections\ServarrSyncGraph;
use Tests\Support\Contracts\RecordedSyncDatabaseTest;

/** Pins scan scope and retry behavior through recorded Servarr responses. */
final class ServarrSyncCoverageTest extends RecordedSyncDatabaseTest
{
    /** @var array<array-key, mixed> */
    private array $item;
    private string $titlePath;
    private bool $removed = false;
    private bool $filesFail = false;
    private bool $bulkFail = false;
    private ?string $externalId = null;
    private ServarrFetchFailureTracker $failures;
    /** @var list<string> */
    private array $recoveryPaths = [];

    /** @return list<array{string}> */
    public static function products(): array
    {
        return [['sonarr'], ['radarr']];
    }

    /** @return iterable<string, array{string, bool}> */
    public static function bulkLookupOrders(): iterable
    {
        foreach (['sonarr', 'radarr'] as $product) {
            yield $product . ' bulk first' => [$product, true];
            yield $product . ' bulk fallback' => [$product, false];
        }
    }

    /**
     * An outage answers for no title, so the owed reads stay due without counting a read, and
     * the next owed read pass fills both titles and retires the debt of each it answers for.
     */
    #[DataProvider('bulkLookupOrders')]
    public function testBulkOutageKeepsEveryOwedTitleDue(string $product, bool $preferBulk): void
    {
        $service = $this->service($product);
        $this->oweReads($this->recoveryPaths);
        $owed = $this->owedReadRows();
        $this->bulkFail = true;
        $stats = $service->syncForce(preferBulkPathLookup: $preferBulk);

        self::assertSame(2, $stats->getFailed());
        self::assertSame(1, $this->failures->count());
        self::assertSame(0, $this->db->querySingle('SELECT count(*) FROM mediamanager_title_absences'));
        $bulkUrl = self::fixture($product, 'bulk-catalog')->url;
        self::assertCount(1, array_filter($this->requests, static fn(string $url): bool => $url === $bulkUrl));
        self::assertSame($owed, $this->owedReadRows(), 'an unanswered read neither counts nor waits');

        $this->bulkFail = false;
        $stats = $service->syncOwedTitles($product, ScanFence::everyLibrary());
        self::assertSame(2, $stats->getUpdated());
        self::assertSame(0, $stats->getFailed());
        self::assertSame(2, $this->db->querySingle('SELECT count(*) FROM mediamanager_titles'));
        // The recording holds the tracked title's file list only, so the neighbor's file fetch
        // fails and its read stays due, uncounted, while the tracked title's debt is retired.
        self::assertSame($this->recoveryPaths[1] . '|0|due', $this->owedReadRows());
    }

    #[DataProvider('bulkLookupOrders')]
    public function testAnsweredEmptyBulkCatalogRecordsEveryTitleAsAbsent(string $product, bool $preferBulk): void
    {
        $service = $this->service($product);
        $this->removed = true;
        $stats = $service->syncForce(preferBulkPathLookup: $preferBulk);

        self::assertSame([0, 2], [$stats->getFailed(), $stats->unlisted()->total()]);
        self::assertSame(0, $this->failures->count());
        self::assertSame(2, $this->db->querySingle('SELECT count(*) FROM mediamanager_title_absences'));
        $bulkUrl = self::fixture($product, 'bulk-catalog')->url;
        self::assertCount(1, array_filter($this->requests, static fn(string $url): bool => $url === $bulkUrl));
    }

    #[DataProvider('products')]
    public function testRefusedFileTransactionRecordsNoSuccessfulWrite(string $product): void
    {
        $logger = $this->createMock(\App\Core\Logging\LoggerInterface::class);
        $logger->expects(self::once())->method('error')->with(
            'File metadata write failed for connection 1. No files are recorded as upserted.',
            'ServarrSyncService',
        );
        $this->logger = $logger;
        $transaction = $this->createMock(MediaWriteTransaction::class);
        $transaction->expects(self::once())->method('run')->willReturn(null);
        $service = $this->service($product, $transaction);
        $meta = ServarrTypeMeta::forType($product);
        self::assertNotNull($meta);
        $context = new ServarrContext($meta, $this->titlePath, 'http://' . $product . '.fixture', 'fixture-token', 1, $product);
        $pass = ServarrSyncGraph::passOf($service);
        $stats = $pass->stats;
        $before = $this->writes();
        $files = ServarrSyncGraph::partOf($service, ServarrFilesClient::class);

        ServarrSyncGraph::partOf($service, ServarrFileSync::class)->syncFiles($pass, $context, static fn(): array => $files->getFiles($context, 1));

        self::assertSame(0, $this->writes() - $before);
        self::assertSame(0, $this->db->querySingle('SELECT count(*) FROM mediamanager_files'));
        self::assertSame(0, $stats->getFilesMatched());
        self::assertSame([], $stats->getUpsertedFileIds());
        self::assertGreaterThan(0, $stats->getFilesFetched());
        self::assertSame(1, $stats->getFailed());
    }

    /** The recorded catalog also holds the neighbor, so widening the scope decorates it. */
    #[DataProvider('products')]
    public function testQuickSyncDecoratesOnlyTheChangedTitle(string $product): void
    {
        $service = $this->service($product);
        $service->syncChangedTitles($product, [$this->titlePath, $this->titlePath . '/', '']);

        self::assertSame('1', $this->db->querySingle('SELECT group_concat(media_title_id) FROM mediamanager_titles'));
        self::assertSame(Cast::toString($this->item['title']), $this->db->querySingle('SELECT title FROM mediamanager_titles WHERE media_title_id = 1'));
    }

    /** Empty and whitespace paths represent an empty changed-title ledger. */
    #[DataProvider('products')]
    public function testAnEmptyLedgerMakesNoRequestOrWrite(string $product): void
    {
        $service = $this->service($product);
        $before = $this->writes();
        $service->syncChangedTitles($product, ['', ' ']);

        self::assertSame([[], 0], [$this->requests, $this->writes() - $before]);
    }

    /**
     * A file Sonarr or Radarr replaced is a new row with no file data under a title that is
     * still fresh. The scan names that title, and the pass reads it again by the id this
     * connection stored rather than through the catalog, and the file gets its row back.
     */
    #[DataProvider('products')]
    public function testAChangedTitleIsReadAgainByItsIdAndItsFileGetsItsRowBack(string $product): void
    {
        $service = $this->service($product);
        $service->syncChangedTitles($product, [$this->titlePath]);
        $this->execute('DELETE FROM mediamanager_files');
        $this->requests = [];
        $stats = $service->syncChangedTitles($product, [$this->titlePath]);

        self::assertContains(self::fixture($product, 'item-detail')->url, $this->requests);
        self::assertNotContains(self::fixture($product, 'bulk-catalog')->url, $this->requests);
        self::assertSame(1, $this->db->querySingle('SELECT count(*) FROM mediamanager_files WHERE media_file_id = 1'));
        self::assertNotNull($this->db->querySingle('SELECT remote_updated_at FROM mediamanager_titles WHERE media_title_id = 1'));
        self::assertSame(0, $stats->getFailed());
    }

    /** A stale title value still has its freshness stamp and requires the force gate. */
    #[DataProvider('products')]
    public function testForceRefreshesAnAlreadySyncedTitleWithoutTouchingItsNeighbor(string $product): void
    {
        $service = $this->service($product);
        $service->syncChangedTitles($product, [$this->titlePath]);
        $this->execute('UPDATE mediamanager_titles SET title = \'Outdated\' WHERE media_title_id = 1');
        $stats = $service->syncForceForDirectories($product, [$this->titlePath, $this->titlePath . '/']);

        self::assertSame([1, Cast::toString($this->item['title']), 1], [$stats->getUpdated(), $this->db->querySingle('SELECT title FROM mediamanager_titles WHERE media_title_id = 1'), $this->db->querySingle('SELECT count(*) FROM mediamanager_titles')]);
    }

    /**
     * EPISODE-MATCHING-WRONG-FILE-DIALOG item 7: a title is managed by Sonarr, Radarr, or Lidarr
     * only while that manager holds it, as its latest answer says. Once the manager answers that it
     * lists no title in the folder, the title keeps its identity, a no match verdict is recorded,
     * and the manager's rows of the title go, so Rename Files and every other reader of
     * `mediamanager_titles` agree that the manager no longer holds it. The connection holds the
     * neighbor too, because an answer that lists none of a connection's titles releases none.
     */
    #[DataProvider('products')]
    public function testARemovedRemoteTitleKeepsIdentityRecordsANoMatchVerdictAndIsNoLongerManaged(string $product): void
    {
        $service = $this->service($product);
        $service->syncChangedTitles($product, [$this->titlePath]);
        self::assertSame(1, $this->db->querySingle('SELECT count(*) FROM mediamanager_titles WHERE media_title_id = 1'));
        $this->execute('INSERT INTO mediamanager_titles (media_title_id, connection_id, service, created_at, updated_at) VALUES (2, 1, :service, \'2000-01-01 00:00:00\', \'2000-01-01 00:00:00\')', [':service' => $product]);
        $this->removed = true;
        $stats = $service->syncForceForDirectories($product, [$this->titlePath], preferBulkPathLookup: true);

        self::assertSame([0, 1, 2, 0, 1], [$stats->getFailed(), $stats->unlisted()->total(), $this->db->querySingle('SELECT count(*) FROM media_titles'), $this->db->querySingle('SELECT count(*) FROM mediamanager_titles WHERE media_title_id = 1'), $this->db->querySingle('SELECT count(*) FROM mediamanager_title_absences WHERE media_title_id = 1')]);
    }

    /** A successful title response cannot make a failed file response look complete. */
    #[DataProvider('products')]
    public function testAPartialResponseWithdrawsFreshnessAndTheNextQuickSyncRetries(string $product): void
    {
        $service = $this->service($product);
        $this->filesFail = true;
        $service->syncChangedTitles($product, [$this->titlePath]);

        self::assertNull($this->db->querySingle('SELECT remote_updated_at FROM mediamanager_titles WHERE media_title_id = 1'));
        $this->filesFail = false;
        $stats = $service->syncChangedTitles($product, [$this->titlePath]);

        self::assertSame([1, 1], [$stats->getUpdated(), $this->db->querySingle('SELECT count(*) FROM mediamanager_files WHERE media_file_id = 1')]);
    }

    /**
     * A scan resolves a held series through lookup and detail, preserving its alternate titles.
     * The first forced read leaves the stored record unchanged.
     */
    public function testAScanStoresASeriesAlternateTitlesAndTheFirstForcedReadChangesNothing(): void
    {
        $service = $this->service('sonarr');
        $lookup = self::fixture('sonarr', 'item-lookup');
        $this->externalId = substr($lookup->queryValue('term'), strlen('tvdb:'));
        $looked = $lookup->bodyArray()[0] ?? null;
        self::assertIsArray($looked);
        self::assertArrayNotHasKey('alternateTitles', $looked);
        self::assertSame($this->item['id'], $looked['id'] ?? null);
        $alternates = $this->item['alternateTitles'] ?? null;
        self::assertIsArray($alternates);
        $expected = array_values(array_map(static fn(mixed $entry): string => is_array($entry) ? Cast::toString($entry['title'] ?? '') : '', $alternates));
        self::assertNotSame([], $expected);

        $scan = $service->syncChangedTitles('sonarr', [$this->titlePath]);

        self::assertSame($expected, $this->alternateNames());
        $seriesRequests = array_values(array_filter($this->requests, static fn(string $url): bool => str_contains($url, '/series')));
        self::assertSame([$lookup->url, self::fixture('sonarr', 'item-detail')->url], $seriesRequests);

        $forced = $service->syncForceForDirectories('sonarr', [$this->titlePath]);

        self::assertSame([1, 0, 1], [$scan->getUpdated(), $forced->getUpdated(), $forced->getUnchanged()]);
    }

    /** @return list<string> The alternate names stored for title 1, in order. */
    private function alternateNames(): array
    {
        $result = $this->db->query("SELECT name FROM media_title_names WHERE media_title_id = 1 AND kind = 'alternate' ORDER BY id");
        self::assertNotFalse($result);
        $names = [];
        while (($row = $result->fetchArray(SQLITE3_NUM)) !== false) {
            $names[] = Cast::toString($row[0]);
        }
        $result->finalize();

        return $names;
    }

    /** Episodes and seasons keep their metadata on separate canonical ordinals. */
    public function testRecordedSonarrEpisodesCreateOrdinalsAndSeasonMetadata(): void
    {
        $this->service('sonarr')->syncChangedTitles('sonarr', [$this->titlePath]);
        $episode = self::recordedRows('sonarr', 'episodes')[1];

        self::assertSame(Cast::toString($episode['title']), $this->db->querySingle('SELECT title FROM mediamanager_entries WHERE remote_id = ' . Cast::toInt($episode['id'])));
        self::assertSame(1, $this->db->querySingle('SELECT monitored FROM mediamanager_volumes s JOIN media_volumes v ON v.id = s.media_volume_id WHERE v.number = 1'));
    }

    /** An empty force scope selects the library rather than the empty changed-title ledger. */
    #[DataProvider('products')]
    public function testAnEmptyForceScopeRefreshesAllTrackedTitles(string $product): void
    {
        $this->service($product)->syncForceForDirectories($product, [], preferBulkPathLookup: true);

        self::assertSame('1,2', $this->db->querySingle('SELECT group_concat(media_title_id) FROM mediamanager_titles'));
    }

    /** Builds real clients and repositories for a recorded Sonarr or Radarr conversation. */
    private function service(string $product, ?MediaWriteTransaction $transaction = null): ServarrSyncService
    {
        $this->item = self::fixture($product, 'item-detail')->bodyArray();
        $this->titlePath = Cast::toString($this->item['path']);
        $files = self::recordedRows($product, 'files');
        $kind = $product === 'sonarr' ? 'series' : 'movie';
        $this->seedTrackedFile(1, Cast::toString($files[0]['path']), 'Tracked', $kind);
        $this->execute('UPDATE media_titles SET title_path = :path WHERE id = 1', [':path' => $this->titlePath]);
        $neighbor = self::recordedRows($product, 'bulk-catalog')[1];
        $this->recoveryPaths = [$this->titlePath, Cast::toString($neighbor['path'])];
        $this->seedTrackedFile(2, Cast::toString($neighbor['path']) . '/neighbor.mkv', 'Neighbor', $kind);
        $this->execute('INSERT INTO connections (id, config_key, name, type) VALUES (1, :key, :name, :type)', [':key' => $product, ':name' => $product, ':type' => $product]);
        $fixtures = [];
        foreach (['bulk-catalog', 'item-detail', 'files', 'quality-profile', 'tags'] as $case) {
            $fixture = self::fixture($product, $case);
            $fixtures[$fixture->url] = $fixture;
        }
        if ($product === 'sonarr') {
            foreach (['episodes', 'item-lookup'] as $case) {
                $fixture = self::fixture($product, $case);
                $fixtures[$fixture->url] = $fixture;
            }
        }
        $http = $this->http(function (string $url) use ($fixtures): array {
            $fixture = $fixtures[$url] ?? null;
            if ($fixture === null) {
                return [503, ''];
            }
            if (($this->filesFail && $fixture->case === 'files') || ($this->bulkFail && $fixture->case === 'bulk-catalog')) {
                return [503, ''];
            }
            if ($this->removed && in_array($fixture->case, ['bulk-catalog', 'item-detail'], true)) {
                return [200, '[]'];
            }

            return [$fixture->status, $fixture->bodyJson()];
        });
        $factory = new SqliteRunnerFactory();
        $repository = new MediaManagerSatelliteRepository($this->main, $this->logger, $factory, self::createStub(VersionedCache::class), new MediaIdentityRepository($this->main, $this->logger, $factory), resultHandler: new \App\Core\Utils\ResultHandler($this->logger), );
        $contexts = self::createStub(ServarrContextProcessor::class);
        $meta = ServarrTypeMeta::forType($product);
        if ($meta === null) {
            self::fail('The fixture product has no Servarr type.');
        }
        $contexts->method('create')->willReturnCallback(static fn(string $path): ServarrContext => new ServarrContext($meta, $path, 'http://' . $product . '.fixture', 'fixture-token', 1, $product));
        $contexts->method('extractExternalId')->willReturnCallback(fn(): ?string => $this->externalId);
        $contexts->method('coveredLibraryPaths')->willReturn($this->recoveryPaths);
        $merge = self::createStub(MetadataMergeService::class);
        $merge->method('mergeTitles')->willReturn(Result::successWithInt(0));
        $failures = $this->failures = new ServarrFetchFailureTracker();

        $itemClient = new ServarrItemClient($this->logger, $http, $failures);

        return ServarrSyncGraph::service(
            $this->logger,
            $contexts,
            new ServarrBulkClient($this->logger, $http, $failures),
            $itemClient,
            new ServarrLookupClient($this->logger, $http, $failures, $itemClient),
            new ServarrTagClient($this->logger, $http, $failures),
            new SonarrEpisodeClient($this->logger, $http, $failures),
            new LidarrAlbumClient($this->logger, $http, $failures),
            new LidarrTrackClient($this->logger, $http, $failures),
            new LidarrTrackFileClient($this->logger, $http, $failures),
            new ServarrFilesClient($this->logger, $http, $failures),
            $repository,
            new MediaManagerTitleRepository($this->main, $this->logger, $factory, new TitleNameRepository($this->main, $this->logger, $factory)),
            new MediaManagerTitleAbsenceRepository($this->main, $this->logger, $factory),
            new ServarrQualityProfileClient($this->logger, $http, $failures),
            $merge,
            $transaction ?? new MediaWriteTransaction($this->main, $this->logger, $factory),
            new ResultHandler($this->logger),
            $failures,
            self::createStub(LidarrArtistResolver::class),
            self::createStub(ScanExclusionPolicyFactory::class),
            new ServarrCustomFormatClient($http, $this->logger),
            self::createStub(ServarrRootFolderRecorder::class),
            self::createStub(ServarrOwedPathSender::class),
            $this->owedReads($factory),
            self::createConfiguredStub(\App\Library\Identity\AbsoluteEpisodeLinks::class, ['linkTitle' => \App\Core\Models\Result::successWithArray([])]),
            self::createConfiguredStub(\App\MediaManager\SonarrFilePlacer::class, ['place' => \App\Core\Models\Result::successWithArray(['files' => [], 'entries' => []]), 'withAnotherFilesRecord' => \App\Core\Models\Result::successWithArray([])]),
            self::createConfiguredStub(\App\Connections\Servarr\Services\ServarrHistoryLookup::class, ['recentImports' => \App\Connections\Servarr\Models\ServarrHistoryImports::none()]),
            self::createStub(\App\Connections\Servarr\Resolution\ServarrTitlesElsewhere::class),
        );
    }
}
