<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Config\AppDataRoot;
use App\Config\Model\LibraryPath;
use App\Config\Registry\ProviderAvailability;
use App\Connections\Registry\ConnectionDataClearRepository;
use App\Connections\Registry\ConnectionRepository;
use App\Connections\Registry\ConnectionTypeChangePurge;
use App\Core\Database\Schema\RuntimeSchema;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Library\EpisodeGuard\HeldEpisodeRepository;
use App\Library\Scanner\FilesGoneFromDisk;
use App\MediaServer\EpisodeOrders\EpisodeOrderPlanner;
use App\MediaServer\EpisodeOrders\EpisodeOrderRunner;
use App\MediaServer\EpisodeOrders\KeptOrderRepository;
use App\MediaServer\EpisodeOrders\MediaServerShowOrdersRegistry;
use App\MediaServer\EpisodeOrders\OrderChangeRepository;
use App\MediaServer\EpisodeOrders\OrderFollowUpRepository;
use App\MediaServer\EpisodeOrders\OrderServerFactory;
use App\MediaServer\EpisodeOrders\OrderTargetRepository;
use App\MediaServer\EpisodeOrders\SameShowAnswerRepository;
use App\MediaServer\EpisodeOrders\SameShowCheck;
use App\MediaServer\EpisodeOrders\ServerEpisode;
use App\MediaServer\Notify\MediaServerNotifier;
use App\MediaServer\Plexmatch\PlexmatchDisk;
use App\MediaServer\Plexmatch\PlexmatchOrderChange;
use App\MediaServer\Plexmatch\PlexmatchReaders;
use App\MediaServer\Plexmatch\PlexmatchRepository;
use App\MediaServer\Repositories\MediaServerTitleRepository;
use App\MediaServer\SeriesWriters\SeriesTwins;
use App\MediaServer\SeriesWriters\SeriesWriters;
use App\MediaServer\Sync\MediaServerSync;
use App\MediaServer\Sync\MediaServerSyncRequest;
use App\MediaServer\WatchHistory\PutBack\WatchPutBackLedgers;
use App\MediaServer\WatchHistory\PutBack\WatchPutBackService;
use App\MediaServer\WatchHistory\WatchHistoryStore;
use App\MetadataProvider\EpisodeOrders\EpisodeOrderFetch;
use App\MetadataProvider\EpisodeOrders\EpisodeOrderRepository;
use App\MetadataProvider\MetadataProviderTitlesRegistry;
use App\Web\Services\EpisodeOrderReview;
use App\Web\Services\SetEpisodeOrderPreview;
use Tests\Support\Clock\SettableMonotonicClock;
use Tests\Support\Config\FixedLibraryRegistry;
use Tests\Support\Files\ProbeGuardFactory;

/** The series of {@see WatchHistoryDatabaseTest} on a media server with episode orders. */
abstract class EpisodeOrderDatabaseTest extends WatchHistoryDatabaseTest
{
    protected FakeShowOrders $orders;

    /** @var list<list<string>> the folders read again after each change */
    protected array $readAgain = [];

    /** Whether the series' TMDB episodes are read as TMDB's, which {@see knowsEnoughEpisodes()} asks for. */
    private bool $readsTmdb = false;

    protected function setUp(): void
    {
        parent::setUp();
        self::assertTrue($this->db->exec("ATTACH DATABASE ':memory:' AS runtime"));
        (new RuntimeSchema())->ensure($this->db);
        $this->orders = new FakeShowOrders();
        $this->exec("INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_id, guid, created_at, updated_at) VALUES (1, 2, 'plex', '900', '" . $this->orders->guid . "', '" . self::NOW . "', '" . self::NOW . "')");
        $this->orders->shown['900'] = [
            $this->shows('5101', 1, 1, 'plex://a', 'S01E01.mkv'), $this->shows('5102', 1, 2, 'plex://b', 'S01E02.mkv'),
            $this->shows('5201', 2, 1, 'plex://c', 'S02E01.mkv'), $this->shows('5202', 2, 2, 'local://5202', 'S02E02.mkv'),
        ];
        $this->orders->lists = [
            'tmdbAiring' => ['S01E01' => 'plex://a', 'S01E02' => 'plex://b', 'S02E01' => 'plex://c'],
            // S01E02 takes the episode S02E01 still holds, so its marks go there.
            'tvdbDvd'    => ['S01E01' => 'plex://a', 'S01E02' => 'plex://c', 'S02E01' => 'plex://d', 'S02E02' => 'plex://e'],
            'tvdbAiring' => ['S01E01' => 'plex://a', 'S01E02' => 'plex://b', 'S02E01' => 'plex://c', 'S02E02' => 'plex://e'],
        ];
        foreach ([101 => 'One', 102 => 'Two', 201 => 'Three', 202 => 'Four'] as $id => $name) {
            $this->exec("INSERT INTO mediamanager_entries (media_entry_id, connection_id, service, remote_id, title, created_at, updated_at) VALUES ({$id}0, 2, 'sonarr', '{$id}', '{$name}', '" . self::NOW . "', '" . self::NOW . "')");
            // Sonarr manages the file of each of these episodes, as a sync from Sonarr records it.
            $this->exec("INSERT INTO mediamanager_files (media_file_id, connection_id, service, remote_file_id, created_at, updated_at) VALUES ({$id}, 2, 'sonarr', 'f{$id}', '" . self::NOW . "', '" . self::NOW . "')");
        }
    }

    protected function shows(string $remoteId, int $season, int $number, string $guid, string $name): ServerEpisode
    {
        return new ServerEpisode($remoteId, $season, $number, $guid, 'Title of ' . $guid, paths: ['/data/Some Show/' . $name]);
    }

    protected function orderServers(): OrderServerFactory
    {
        return new OrderServerFactory(new MediaServerShowOrdersRegistry(['plex' => $this->orders]), StubConnectionRegistry::of([$this->connection()]));
    }

    protected ?SettableMonotonicClock $monotonic = null;

    /** The fetch of a provider's orders a plan for the dialog's read or for a run makes, which by default has nothing to fetch. */
    protected ?EpisodeOrderFetch $providerOrders = null;

    /** @var list<string> Tabularr's library folders, none by default, so only a file's own folder says whether it is gone. */
    protected array $libraryFolders = [];

    protected function filesGone(): FilesGoneFromDisk
    {
        return new FilesGoneFromDisk(
            ProbeGuardFactory::probesEverything(),
            FixedLibraryRegistry::withPaths(array_map(static fn(string $path): LibraryPath => new LibraryPath($path, 'series', 1, null, false), $this->libraryFolders)),
        );
    }

    protected function planner(): EpisodeOrderPlanner
    {
        if ($this->providerOrders === null) {
            $fetch = self::createStub(EpisodeOrderFetch::class);
            $fetch->method('fetch')->willReturn(Result::invalidArgumentFailure('Neither TMDB nor TVDB has orders of this series to fetch.'));
            $this->providerOrders = $fetch;
        }

        return new EpisodeOrderPlanner(new HeldEpisodeRepository($this->main, $this->logger, $this->factory, $this->providerTitles()), $this->targets(), new ResultHandler($this->logger), $this->providerOrders, $this->sameShowAnswers(), $this->filesGone());
    }

    protected function targets(): OrderTargetRepository
    {
        return new OrderTargetRepository($this->main, $this->logger, $this->factory, new EpisodeOrderRepository($this->main, $this->logger, $this->factory), $this->providerTitles(), $this->providerAvailability());
    }

    protected function changes(): OrderChangeRepository
    {
        return new OrderChangeRepository($this->main, $this->logger, $this->factory);
    }

    protected function followUps(): OrderFollowUpRepository
    {
        return new OrderFollowUpRepository($this->main, $this->logger, $this->factory);
    }

    protected function kept(): KeptOrderRepository
    {
        return new KeptOrderRepository($this->main, $this->logger, $this->factory);
    }

    /** The dialog's reading of series, with the TMDB orders of Metadata Matches given. */
    protected function preview(EpisodeOrderReview $review): SetEpisodeOrderPreview
    {
        return new SetEpisodeOrderPreview($this->orderServers(), $this->targets(), $this->changes(), $this->planner(), $this->connectionRows(), $review, $this->kept(), new ResultHandler($this->logger), $this->monotonic ??= new SettableMonotonicClock(), $this->logger, new \App\MediaServer\EpisodeOrders\ShowRefresh($this->orderServers(), $this->targets(), $this->planner(), $this->connectionRows(), $this->kept()), $this->sameShow(), $this->owedReads(), reach: $this->reach());
    }

    protected function owedReads(): \App\MediaServer\Repositories\MediaServerOwedReadRepository
    {
        return new \App\MediaServer\Repositories\MediaServerOwedReadRepository($this->main, $this->factory, $this->logger, new \App\Library\Owed\OwedWorkLedger($this->main, $this->logger, $this->factory));
    }

    /** The check of a new GUID Plex gave a series, as a sync and the dialog's read make it. */
    protected function sameShow(?ResultHandler $handler = null): SameShowCheck
    {
        return new SameShowCheck(
            new MediaServerShowOrdersRegistry(['plex' => $this->orders]),
            new HeldEpisodeRepository($this->main, $this->logger, $this->factory, $this->providerTitles()),
            new MediaServerTitleRepository($this->main, $this->factory, $this->logger),
            $this->changes(),
            $this->followUps(),
            $handler ?? new ResultHandler($this->logger),
            $this->sameShowAnswers(),
        );
    }

    /** Gives the series three episodes at TMDB, as many as a sync needs to check whether a new GUID names the same show. */
    protected function knowsEnoughEpisodes(): void
    {
        $this->readsTmdb = true;
        foreach ([1, 2, 3] as $number) {
            $this->exec("INSERT INTO metadataprovider_entries (media_title_id, connection_id, service, season_number, episode_number, provider_id, name, fetched_at, created_at, updated_at)
                VALUES (1, 0, 'themoviedb', 1, {$number}, 'T{$number}', 'Episode T{$number}', '" . self::NOW . "', '" . self::NOW . "', '" . self::NOW . "')");
        }
    }

    protected function sameShowAnswers(): SameShowAnswerRepository
    {
        return new SameShowAnswerRepository($this->main, $this->logger, $this->factory);
    }

    protected function connectionRows(): ConnectionRepository
    {
        return new ConnectionRepository($this->main, $this->factory, $this->logger, self::createStub(ConnectionTypeChangePurge::class), self::createStub(ConnectionDataClearRepository::class));
    }

    protected function runner(): EpisodeOrderRunner
    {
        $sync = self::createStub(MediaServerSync::class);
        $sync->method('syncScopedForPaths')->willReturnCallback(function (mixed $service, array $paths, MediaServerSyncRequest $request): array {
            $this->readAgain[] = $request->pendingTitlePaths['plex-1'] ?? [];

            return [];
        });

        return new EpisodeOrderRunner(
            $this->orderServers(),
            $this->planner(),
            $this->targets(),
            $this->changes(),
            $this->followUps(),
            $this->saver(),
            $this->restorer(),
            $this->connectionRows(),
            $sync,
            $this->putBackService(),
            $this->writers(),
            $this->kept(),
            new ResultHandler($this->logger),
            new PlexmatchOrderChange(
                new PlexmatchReaders($this->plexmatch === null ? [] : ['plex' => $this->plexmatch]),
                $this->plexmatchRecords(),
                new PlexmatchDisk(FileTransferFactory::sameDevice()),
                new ResultHandler($this->logger),
            ),
        );
    }

    /** The Plex that reads the series' `.plexmatch`, or null for a test that writes none. */
    protected ?FakePlexmatchReader $plexmatch = null;

    protected function plexmatchRecords(): PlexmatchRepository
    {
        return new PlexmatchRepository($this->main, $this->logger, $this->factory);
    }

    protected function writers(): SeriesWriters
    {
        return new SeriesWriters(AppDataRoot::runtimeDir() . '/series-writers', new SeriesTwins($this->main, $this->logger, $this->factory), $this->putBackService());
    }

    protected function ledgers(): WatchPutBackLedgers
    {
        return new WatchPutBackLedgers(AppDataRoot::runtimeDir() . '/watch-history-owed', $this->logger);
    }

    protected function putBackService(): WatchPutBackService
    {
        return new WatchPutBackService(
            $this->ledgers(),
            $this->servers(),
            $this->histories(),
            StubConnectionRegistry::of([$this->connection()]),
            $this->saver(),
            new WatchHistoryStore($this->logger),
            $this->restorer(),
            self::createStub(MediaServerNotifier::class),
            $this->monotonic ??= new SettableMonotonicClock(),
            $this->logger,
            new ResultHandler($this->logger),
            new \Tests\Support\StubMediaServerPause(),
            \Tests\Support\Connections\ConnectionReaches::with(self::createStub(\App\Connections\Registry\ConnectionHealthLedger::class), self::createStub(\App\Config\Config::class)),
            $this->folderReadWait(),
        );
    }

    protected function providerTitles(): MetadataProviderTitlesRegistry
    {
        if (!$this->readsTmdb) {
            return new MetadataProviderTitlesRegistry([]);
        }
        $tmdb = self::createStub(\App\MetadataProvider\MetadataProviderTitles::class);
        $tmdb->method('idScheme')->willReturn(\App\MetadataProvider\Models\ExternalIdScheme::Tmdb);

        return new MetadataProviderTitlesRegistry(['themoviedb' => $tmdb]);
    }

    /** Which provider connections can be used: none, unless a test says otherwise. */
    protected function providerAvailability(): ProviderAvailability
    {
        return StubConnectionRegistry::empty()->providers();
    }
}
