<?php

declare(strict_types=1);

namespace Tests\Integration\Contracts;

use App\Connections\Jellyfin\Clients\JellyfinFamilyApiClient;
use App\Connections\Jellyfin\Services\JellyfinFamilyIdentityRefresher;
use App\Connections\Jellyfin\Services\JellyfinFamilySyncService;
use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionRegistry;
use App\Connections\Registry\ConnectionRepository;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Progress\WorkProgressListener;
use App\Core\Utils\Cast;
use App\Core\Utils\ResultHandler;
use App\Library\Exclusions\ScanExclusionPolicyFactory;
use App\Library\Files\MediaWriteTransaction;
use App\Library\Libraries\LibraryPathCache;
use App\Library\Merge\DeferredMerge;
use App\Library\Merge\MetadataMergeService;
use App\MediaServer\MediaServerService;
use App\MediaServer\MusicSectionMode;
use App\MediaServer\Repositories\MediaServerEntryRepository;
use App\MediaServer\Repositories\MediaServerFileRepository;
use App\MediaServer\Repositories\MediaServerLibraryRepository;
use App\MediaServer\Repositories\MediaServerSweepRepository;
use App\MediaServer\Repositories\MediaServerTitleRepository;
use App\MediaServer\Repositories\MediaServerVolumeRepository;
use App\MediaServer\Support\MediaServerSyncStats;
use App\MediaServer\Sync\MediaServerAdapters;
use App\MediaServer\Sync\MediaServerSatelliteWriter;
use App\MediaServer\Sync\MediaServerSync;
use App\MediaServer\Sync\MediaServerSyncPipeline;
use App\MediaServer\Sync\MediaServerSyncRequest;
use Tests\Support\Contracts\RecordedSyncDatabaseTest;
use Tests\Support\LargeLibraryTargetRepository;

/** Pins Jellyfin scope, remote removal, and partial-response safety with recorded movies. */
final class JellyfinSyncCoverageTest extends RecordedSyncDatabaseTest
{
    /** @var list<array<array-key, mixed>> */
    private array $movies;
    private string $libraryId;
    private string $scope;
    private string $root;
    private bool $removed = false;
    private bool $targetFails = false;
    private MediaServerSyncPipeline $pipeline;

    /**
     * The stored remote id avoids a library listing when one tracked title changes. The title
     * shows no cast yet, so the pass reads its people by the same id once its item is written.
     */
    public function testAChangedTitleUsesOnlyItsRemoteIdAndPreservesItsNeighbor(): void
    {
        $service = $this->service();
        $this->syncScopedForPaths($service, MediaServerService::from('jellyfin'), [$this->scope], false);
        $queries = $this->itemQueries();

        self::assertSame([Cast::toString($this->movies[0]['Id']), Cast::toString($this->movies[0]['Id'])], array_column($queries, 'Ids'));
        self::assertSame([Cast::toString($this->movies[0]['Name']), 'Neighbor'], [$this->db->querySingle('SELECT title FROM mediaserver_titles WHERE media_title_id = 1'), $this->db->querySingle('SELECT title FROM mediaserver_titles WHERE media_title_id = 2')]);
    }

    /** A full sync rereads both tracked titles through the library's movie grain, and then the people of both in one batch. */
    public function testAForcePassWalksItsLibraryAndRefreshesBothTrackedTitles(): void
    {
        $service = $this->service();
        $sync = new MediaServerSync($this->pipeline, new MediaServerAdapters(['jellyfin' => $service]), $this->logger);
        $stats = $sync->syncAll(MediaServerService::from('jellyfin'));

        self::assertSame([2, Cast::toString($this->movies[1]['Name'])], [$stats['jellyfin']->getTitles(), $this->db->querySingle('SELECT title FROM mediaserver_titles WHERE media_title_id = 2')]);
        self::assertSame([['ParentId' => $this->libraryId, 'IncludeItemTypes' => 'Movie', 'StartIndex' => '0', 'Limit' => '500', 'SortBy' => 'SortName,Name,DateCreated', 'SortOrder' => 'Ascending'], ['Ids' => Cast::toString($this->movies[0]['Id']) . ',' . Cast::toString($this->movies[1]['Id'])]], $this->itemQueries());
    }

    /** A clean empty response permits a title-scoped sweep and preserves the neighbor. */
    public function testARemovedRemoteMovieSweepsOnlyItsSatelliteRows(): void
    {
        $service = $this->service();
        $this->removed = true;
        $stats = $this->syncScopedForPaths($service, MediaServerService::from('jellyfin'), [$this->scope], true);

        self::assertSame([1, '2', 2, 2], [$stats['jellyfin']->getSwept(), $this->db->querySingle('SELECT group_concat(media_title_id) FROM mediaserver_titles'), $this->db->querySingle('SELECT count(*) FROM media_titles'), $this->db->querySingle('SELECT count(*) FROM media_files')]);
    }

    /** A failed targeted fetch cannot authorize deletion of the rows it did not return. */
    public function testAPartialRemoteFailurePreservesTheRowsAndRetriesOnTheNextPass(): void
    {
        $service = $this->service();
        $this->targetFails = true;
        $stats = $this->syncScopedForPaths($service, MediaServerService::from('jellyfin'), [$this->scope], true);

        self::assertSame([1, 0, 2], [$stats['jellyfin']->getPagesFailed(), $stats['jellyfin']->getSwept(), $this->db->querySingle('SELECT count(*) FROM mediaserver_titles')]);
        $this->targetFails = false;
        $stats = $this->syncScopedForPaths($service, MediaServerService::from('jellyfin'), [$this->scope], false);

        self::assertSame([1, Cast::toString($this->movies[0]['Name'])], [$stats['jellyfin']->getTitles(), $this->db->querySingle('SELECT title FROM mediaserver_titles WHERE media_title_id = 1')]);
    }

    /** A short successful batch distinguishes a removed movie from a failed request. */
    public function testAShortSuccessfulBatchRefreshesTheReturnedMovieAndSweepsTheMissingOne(): void
    {
        $service = $this->service();
        $this->removed = true;
        $stats = $this->syncScopedForPaths($service, MediaServerService::from('jellyfin'), [$this->root], true);

        self::assertSame([1, 1, 0, '2', Cast::toString($this->movies[1]['Name'])], [$stats['jellyfin']->getTitles(), $stats['jellyfin']->getSwept(), $stats['jellyfin']->getPagesFailed(), $this->db->querySingle('SELECT group_concat(media_title_id) FROM mediaserver_titles'), $this->db->querySingle('SELECT title FROM mediaserver_titles WHERE media_title_id = 2')]);
    }

    /** An unchanged scan supplies no changed paths even when satellite rows already exist. */
    public function testASecondScanWithAnEmptyChangedTitleLedgerMakesNoRequestOrWrite(): void
    {
        $service = $this->service();
        $this->syncScopedForPaths($service, MediaServerService::from('jellyfin'), [$this->scope], false);
        $this->requests = [];
        $before = $this->writes();
        $stats = $this->syncScopedForPaths($service, MediaServerService::from('jellyfin'), [], false);

        self::assertSame([[], [], 0], [$stats, $this->requests, $this->writes() - $before]);
    }

    /**
     * Returns item requests with the fields that describe their scope.
     * @return list<array<array-key, mixed>>
     */
    private function itemQueries(): array
    {
        $out = [];
        foreach ($this->requests as $url) {
            if (parse_url($url, PHP_URL_PATH) !== '/Items') {
                continue;
            }
            parse_str(Cast::toString(parse_url($url, PHP_URL_QUERY)), $query);
            if (($query['Limit'] ?? null) === '0') {
                continue;
            }
            unset($query['Fields'], $query['Recursive'], $query['UserId']);
            $out[] = $query;
        }

        return $out;
    }

    private function connection(): Connection
    {
        return new Connection('jellyfin', 'Jellyfin', 'jellyfin', true, 'jellyfin.fixture', 8096, false, '', 'fixture-token', '');
    }

    /** Builds a finite remote catalog from recorded movies without editing the recordings. */
    private function service(): JellyfinFamilySyncService
    {
        $this->movies = array_slice(self::recordedRows('jellyfin', 'items-by-ids-movies', 'Items'), 0, 2);
        $this->libraryId = self::fixture('jellyfin', 'items-movies-page-1')->queryValue('ParentId');
        $this->scope = dirname(Cast::toString($this->movies[0]['Path']));
        $this->root = dirname($this->scope);
        foreach ($this->movies as $index => $movie) {
            $id = $index + 1;
            $this->seedTrackedFile($id, Cast::toString($movie['Path']), Cast::toString($movie['Name']));
        }
        $this->execute('INSERT INTO connections (id, config_key, name, type) VALUES (1, \'jellyfin\', \'Jellyfin\', \'jellyfin\')');
        foreach ($this->movies as $index => $movie) {
            $this->execute('INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_id, remote_library_id, library_type, title, created_at, updated_at) VALUES (:id, 1, \'jellyfin\', :remote, :library, \'movie\', :title, \'2000-01-01 00:00:00\', \'2000-01-01 00:00:00\')', [':id' => $index + 1, ':remote' => Cast::toString($movie['Id']), ':library' => $this->libraryId, ':title' => $index === 0 ? 'Outdated' : 'Neighbor']);
        }
        $http = $this->http(function (string $url): array {
            $path = parse_url($url, PHP_URL_PATH);
            if ($path === '/Users') {
                return [200, self::fixture('jellyfin', 'users')->bodyJson()];
            }
            if ($path === '/Library/VirtualFolders') {
                // The Jellyfin listing sample contains no movie library. The shared Emby
                // movie envelope supplies the shape for this finite catalog scenario.
                $library = self::recordedRows('emby', 'libraries')[0];
                $library['ItemId'] = $this->libraryId;
                $library['Locations'] = [$this->root];

                return [200, json_encode([$library], JSON_THROW_ON_ERROR)];
            }
            if ($path !== '/Items') {
                return [503, ''];
            }
            parse_str(Cast::toString(parse_url($url, PHP_URL_QUERY)), $query);
            if (($query['Limit'] ?? null) === '0') {
                return [200, self::fixture('jellyfin', 'items-count-probe')->bodyJson()];
            }
            if (isset($query['Ids']) && $this->targetFails) {
                return [503, ''];
            }
            $items = $this->movies;
            if (isset($query['Ids'])) {
                $ids = explode(',', Cast::toString($query['Ids']));
                $items = array_values(array_filter($items, static fn(array $item): bool => in_array($item['Id'], $ids, true)));
            }
            if ($this->removed) {
                $items = array_values(array_filter($items, fn(array $item): bool => $item['Id'] !== $this->movies[0]['Id']));
            }

            return [200, json_encode(['Items' => $items, 'TotalRecordCount' => count($items)], JSON_THROW_ON_ERROR)];
        });
        $factory = new SqliteRunnerFactory();
        $handler = new ResultHandler($this->logger);
        $titles = new MediaServerTitleRepository($this->main, $factory, $this->logger);
        $libraries = new MediaServerLibraryRepository($this->main, $factory, $this->logger);
        $sweeps = new MediaServerSweepRepository($this->main, $factory, $this->logger);
        $targets = new LargeLibraryTargetRepository($this->main, $factory, $this->logger, self::createStub(ScanExclusionPolicyFactory::class));
        $registry = self::createStub(ConnectionRegistry::class);
        $registry->method('getEnabledConnections')->willReturn([$this->connection()]);
        $registry->method('buildConnectionBaseUrl')->willReturn('http://jellyfin.fixture');
        $paths = self::createStub(LibraryPathCache::class);
        $paths->method('getAll')->willReturn(\App\Core\Models\Result::successWithArray([['path' => $this->root, 'media_type' => 'movie', 'title_depth' => 1, 'media_server_connection_ids' => [1]]]));
        $merge = self::createStub(MetadataMergeService::class);
        $merge->method('mergeTitles')->willReturn(Result::successWithInt(0));

        $this->pipeline = new MediaServerSyncPipeline($registry, new ConnectionRepository($this->main, $factory, $this->logger, $sweeps, new \App\Connections\Registry\ConnectionDataClearRepository($this->main, $this->logger, $factory)), $paths, $libraries, $sweeps, $targets, $merge, $handler, $this->logger, self::unmatchedSyncsStub(), self::owedReadsStub(), self::createStub(\App\Library\Identity\MusicTagIdentityRefiner::class), new \App\MediaServer\Repositories\MediaServerTagRepository($this->main, $factory, $this->logger), self::createStub(\App\MediaServer\MediaServerPause::class));

        return new JellyfinFamilySyncService(
            new JellyfinFamilyApiClient($this->logger, $http),
            new MediaServerSatelliteWriter($titles, new MediaServerVolumeRepository($this->main, $factory, $this->logger), new MediaServerEntryRepository($this->main, $factory, $this->logger), new MediaServerFileRepository($this->main, $factory, $this->logger), $targets, new \App\MediaServer\Repositories\MediaServerAnotherWorkRepository($this->main, $factory, $this->logger, new \App\Library\Identity\PeopleRepository($this->main, $factory, $this->logger), self::createStub(\App\MetadataProvider\MetadataProviderIdChanges::class), new \App\Library\Merge\MediaTitleOwedMergeRepository($this->main, $this->logger, $factory, new \App\Library\Owed\OwedWorkLedger($this->main, $this->logger, $factory))), new MediaWriteTransaction($this->main, $this->logger, $factory), $handler, $this->logger, new \Tests\Support\MediaServer\NoKeptOrderReads(), new \Tests\Support\MediaServer\NoLeftFolders(), sleeper: static function (int $seconds): void {}),
            $titles,
            $libraries,
            $targets,
            self::createStub(JellyfinFamilyIdentityRefresher::class),
            $handler,
            $this->logger,
            self::createStub(\App\MediaServer\FolderWatchStatusStore::class),
            $sweeps,
            new MediaServerEntryRepository($this->main, $factory, $this->logger),
            new \App\Library\Identity\PeopleRepository($this->main, $factory, $this->logger),
            self::createStub(\App\Connections\Registry\ConnectionRegistry::class),
        );
    }

    private static function unmatchedSyncsStub(): \App\MediaServer\Repositories\MediaServerUnmatchedSyncRepository
    {
        $misses = self::createStub(\App\MediaServer\Repositories\MediaServerUnmatchedSyncRepository::class);
        $misses->method('recordMiss')->willReturn(\App\Core\Models\Result::successWithInt(1));
        $misses->method('clear')->willReturn(\App\Core\Models\Result::successWithInt(0));

        return $misses;
    }

    private static function owedReadsStub(): \App\MediaServer\Repositories\MediaServerOwedReadRepository
    {
        $owedReads = self::createStub(\App\MediaServer\Repositories\MediaServerOwedReadRepository::class);
        $owedReads->method('answered')->willReturn(Result::successWithArray([]));
        $owedReads->method('forgetConnection')->willReturn(\App\Core\Models\Result::successWithInt(0));

        return $owedReads;
    }

    /**
     * The scan's scoped pass over `$service`, through {@see MediaServerSync}, with the arguments
     * the adapter's own entry point took before the scan reached it through the port.
     *
     * @param list<string> $scopePaths
     * @return array<string, MediaServerSyncStats>
     */
    private function syncScopedForPaths(
        JellyfinFamilySyncService $service,
        MediaServerService        $server,
        array                     $scopePaths,
        bool                      $sweep,
        bool                      $respectWatermark = false,
        ?WorkProgressListener     $progress = null,
        bool                      $fullWalk = true,
        MusicSectionMode          $musicSections = MusicSectionMode::Include,
        ?DeferredMerge            $deferredMerge = null,
    ): array {
        $sync = new MediaServerSync(
            $this->pipeline,
            new MediaServerAdapters([$server->value => $service]),
            self::createStub(LoggerInterface::class),
        );

        return $sync->syncScopedForPaths($server, $scopePaths, new MediaServerSyncRequest(
            sweep: $sweep,
            respectWatermark: $respectWatermark,
            fullWalk: $fullWalk,
            musicSections: $musicSections,
            progress: $progress,
            deferredMerge: $deferredMerge,
        ));
    }
}
