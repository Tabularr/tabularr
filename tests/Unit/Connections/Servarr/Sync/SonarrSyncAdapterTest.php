<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Servarr\Sync;

use App\Connections\Servarr\Clients\ServarrBulkClient;
use App\Connections\Servarr\Clients\ServarrCustomFormatClient;
use App\Connections\Servarr\Clients\ServarrFetchFailureTracker;
use App\Connections\Servarr\Clients\ServarrFilesClient;
use App\Connections\Servarr\Clients\ServarrItemClient;
use App\Connections\Servarr\Clients\ServarrLookupClient;
use App\Connections\Servarr\Clients\ServarrQualityProfileClient;
use App\Connections\Servarr\Clients\ServarrTagClient;
use App\Connections\Servarr\Clients\SonarrEpisodeClient;
use App\Connections\Servarr\Models\ServarrApiFile;
use App\Connections\Servarr\Models\ServarrCatalog;
use App\Connections\Servarr\Models\ServarrContext;
use App\Connections\Servarr\Models\ServarrTypeMeta;
use App\Connections\Servarr\Resolution\ServarrTitlesElsewhere;
use App\Connections\Servarr\Services\ServarrContextProcessor;
use App\Connections\Servarr\Services\ServarrHistoryLookup;
use App\Connections\Servarr\Sync\ServarrFileSync;
use App\Connections\Servarr\Sync\ServarrItemMapper;
use App\Connections\Servarr\Sync\ServarrItemReconcile;
use App\Connections\Servarr\Sync\ServarrSyncWrites;
use App\Connections\Servarr\Sync\ServarrTitleVerdicts;
use App\Connections\Servarr\Sync\SonarrSyncAdapter;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Library\Exclusions\ScanExclusionPolicyFactory;
use App\Library\Files\MediaWriteTransaction;
use App\Library\Identity\AbsoluteEpisodeLinks;
use App\MediaManager\MediaManagerSyncStats;
use App\MediaManager\Repositories\MediaManagerSatelliteRepository;
use App\MediaManager\Repositories\MediaManagerTitleRepository;
use App\MediaManager\SonarrFilePlacer;
use PHPUnit\Framework\TestCase;

/**
 * Sonarr's adapter of the media manager sync: what it asks Sonarr for each of its four
 * operations, how it maps a series, and what it writes below a series and does with its files.
 */
final class SonarrSyncAdapterTest extends TestCase
{
    private ServarrBulkClient $bulk;
    private ServarrItemClient $items;
    private ServarrFilesClient $files;
    private SonarrEpisodeClient $episodes;
    private MediaManagerSatelliteRepository $repository;
    private SonarrFilePlacer $placer;
    private ServarrQualityProfileClient $profiles;

    protected function setUp(): void
    {
        $this->bulk = self::createStub(ServarrBulkClient::class);
        $this->items = self::createStub(ServarrItemClient::class);
        $this->files = self::createStub(ServarrFilesClient::class);
        $this->episodes = self::createStub(SonarrEpisodeClient::class);
        $this->repository = self::createStub(MediaManagerSatelliteRepository::class);
        $this->placer = self::createStub(SonarrFilePlacer::class);
        $this->profiles = self::createStub(ServarrQualityProfileClient::class);
    }

    public function testItSyncsSonarrAloneAndLooksEachSeriesUpAlone(): void
    {
        $adapter = $this->adapter();

        self::assertSame(['sonarr'], $adapter->types());
        self::assertFalse($adapter->walksCatalog());
    }

    /** Its catalog is the series list, one item is a series by its ID, and the files are the series' episode files. */
    public function testItsOperationsAskSonarrForTheSeriesAndItsFiles(): void
    {
        $context = self::context();
        $catalog = ServarrCatalog::fromItems(['/tv/ippo' => ['id' => 7, 'path' => '/tv/Ippo']]);
        $file = ServarrApiFile::fromApiData(['id' => 3, 'seriesId' => 7, 'path' => '/tv/Ippo/Ippo - 001.mkv'], 'seriesId');
        $this->bulk = $this->createMock(ServarrBulkClient::class);
        $this->bulk->expects(self::once())->method('getAllItemsByPath')->with($context)->willReturn($catalog);
        $this->items = $this->createMock(ServarrItemClient::class);
        $this->items->expects(self::once())->method('findItem')->with($context, 7)->willReturn(Result::successWithArray(['id' => 7], '', LogLevel::Debug));
        $this->files = $this->createMock(ServarrFilesClient::class);
        $this->files->expects(self::once())->method('getFiles')->with($context, 7)->willReturn([3 => $file]);
        $adapter = $this->adapter();

        self::assertSame($catalog, $adapter->listCatalog($context));
        self::assertSame(['id' => 7], $adapter->lookUpItem($context, 7)->getValue());
        self::assertSame([3 => $file], $adapter->listFiles($context, 7));
    }

    /** A series maps to the compared fields and the row, whose community rating is Sonarr's one flat value. */
    public function testASeriesMapsWithSonarrsFlatCommunityRating(): void
    {
        [$mapped, $row] = $this->adapter()->mapItem(self::context(), ['id' => 7, 'title' => 'Ippo', 'tvMazeId' => 12, 'ratings' => ['value' => 8.6, 'trakt' => ['value' => 1.0]]]);

        self::assertSame([7, 'Ippo', 12], [$mapped['remote_id'], $mapped['title'], $mapped['tvmaze_id']]);
        self::assertNotNull($row);
        self::assertSame(8.6, $row['rating_community'] ?? null);
    }

    /** A context with no connection gets no row, and its quality profile is not asked for. */
    public function testASeriesOfAContextWithNoConnectionGetsNoRow(): void
    {
        $this->profiles = $this->createMock(ServarrQualityProfileClient::class);
        $this->profiles->expects(self::never())->method('getQualityProfile');

        [$mapped, $row] = $this->adapter()->mapItem(self::context(dbId: null), ['id' => 7, 'qualityProfileId' => 4]);

        self::assertSame(7, $mapped['remote_id']);
        self::assertNull($row);
    }

    /** The series' episodes are read by the series' own ID, then its seasons are written from the series. */
    public function testEntriesAreTheEpisodesAndThenTheSeasons(): void
    {
        $this->episodes = $this->createMock(SonarrEpisodeClient::class);
        $this->episodes->expects(self::once())->method('getEpisodes')->with(self::anything(), 7)->willReturn([['id' => 1, 'seasonNumber' => 1, 'episodeNumber' => 1]]);
        $order = [];
        $this->repository = self::createStub(MediaManagerSatelliteRepository::class);
        $this->repository->method('upsertEpisode')->willReturnCallback(static function () use (&$order): int {
            $order[] = 'episode';
            return 11;
        });
        $this->repository->method('dropFileRecordsExcept')->willReturn(Result::successWithArray([], '', LogLevel::Debug));
        $this->repository->method('findOrCreateVolumeId')->willReturnCallback(static function () use (&$order): int {
            $order[] = 'season';
            return 21;
        });
        $stats = new MediaManagerSyncStats();

        $this->adapter()->syncEntries(self::context(), 1, ['id' => 7, 'seasons' => [['seasonNumber' => 1, 'monitored' => true]]], $stats);

        self::assertSame(['episode', 'season'], $order);
    }

    /** A series answer without Sonarr's own ID asks for no episodes and writes no season. */
    public function testASeriesWithoutItsIdWritesNoEntries(): void
    {
        $this->episodes = $this->createMock(SonarrEpisodeClient::class);
        $this->episodes->expects(self::never())->method('getEpisodes');
        $this->repository = $this->createMock(MediaManagerSatelliteRepository::class);
        $this->repository->expects(self::never())->method('findOrCreateVolumeId');

        $this->adapter()->syncEntries(self::context(), 1, ['seasons' => [['seasonNumber' => 1]]], new MediaManagerSyncStats());
    }

    /** A file whose path Sonarr still lists for the file before a rename outside Sonarr is left out, and a failed answer writes nothing. */
    public function testFileWritesLeaveOutTheFilesOfAnotherFilesRecord(): void
    {
        $writes = [['id' => 5, 'size' => 1, 'title_id' => 1, 'data' => []], ['id' => 6, 'size' => 2, 'title_id' => 1, 'data' => []]];
        $this->placer = $this->createMock(SonarrFilePlacer::class);
        $this->placer->expects(self::exactly(2))->method('withAnotherFilesRecord')->with([5 => 1, 6 => 2])->willReturnOnConsecutiveCalls(
            Result::successWithArray([6], '', LogLevel::Debug),
            Result::databaseFailure('read failed'),
        );
        $adapter = $this->adapter();

        self::assertSame([$writes[0]], $adapter->keepFileWrites(self::context(), $writes));
        self::assertNull($adapter->keepFileWrites(self::context(), $writes));
    }

    /** The files Sonarr listed go on their episodes, and the rows it no longer lists go only after a read of the series whole. */
    public function testListedFilesArePlacedAndOnlyAWholeListDropsRows(): void
    {
        $this->placer = $this->createMock(SonarrFilePlacer::class);
        $this->placer->expects(self::exactly(2))->method('place')->with(1, '/tv/Ippo', [5])->willReturn(Result::successWithArray(['files' => [], 'entries' => []], '', LogLevel::Debug));
        $this->repository = $this->createMock(MediaManagerSatelliteRepository::class);
        $this->repository->expects(self::once())->method('deleteFileRowsOfTitleExcept')->with(1, 3, [5], ['9'])->willReturn(Result::successWithArray([], '', LogLevel::Debug));
        $adapter = $this->adapter();

        $adapter->placeListedFiles(1, 3, '/tv/Ippo', ['files' => [5], 'records' => ['9'], 'whole' => true], new MediaManagerSyncStats());
        $adapter->placeListedFiles(1, 3, '/tv/Ippo', ['files' => [5], 'records' => ['9'], 'whole' => false], new MediaManagerSyncStats());
    }

    private function adapter(): SonarrSyncAdapter
    {
        $logger = self::createStub(LoggerInterface::class);
        $results = new ResultHandler($logger);
        $transaction = self::createStub(MediaWriteTransaction::class);
        $transaction->method('run')->willReturnCallback(static fn(callable $work): mixed => $work());
        $titles = self::createStub(MediaManagerTitleRepository::class);
        $failures = new ServarrFetchFailureTracker();
        $writes = new ServarrSyncWrites($logger, self::createStub(ServarrTagClient::class), $this->repository, $titles, $transaction, $results, $failures, self::createStub(ServarrCustomFormatClient::class));
        $fileSync = new ServarrFileSync($logger, $this->repository, $transaction, $results, $failures, self::createStub(ScanExclusionPolicyFactory::class));
        $verdicts = new ServarrTitleVerdicts($this->repository, $titles, $results, self::createStub(ServarrTitlesElsewhere::class));
        $reconcile = new ServarrItemReconcile($logger, self::createStub(ServarrContextProcessor::class), $this->repository, $titles, $transaction, $results, $failures, self::createStub(ServarrLookupClient::class), self::createStub(ServarrHistoryLookup::class), $writes, $fileSync, $verdicts);
        $links = self::createStub(AbsoluteEpisodeLinks::class);
        $links->method('linkTitle')->willReturn(Result::successWithArray([], '', LogLevel::Debug));

        return new SonarrSyncAdapter($logger, $this->bulk, $this->items, $this->files, $this->episodes, $this->repository, $transaction, $results, $links, $this->placer, new ServarrItemMapper($logger, $this->profiles), $reconcile);
    }

    private static function context(?int $dbId = 3): ServarrContext
    {
        $meta = ServarrTypeMeta::forType('sonarr');
        self::assertNotNull($meta);

        return new ServarrContext($meta, '/tv/Ippo', 'http://sonarr.fixture', 'fixture-token', $dbId, 'Shows');
    }
}
