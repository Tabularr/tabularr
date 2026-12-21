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
use App\Connections\Servarr\Models\ServarrApiFile;
use App\Connections\Servarr\Models\ServarrCatalog;
use App\Connections\Servarr\Models\ServarrContext;
use App\Connections\Servarr\Models\ServarrTypeMeta;
use App\Connections\Servarr\Resolution\ServarrTitlesElsewhere;
use App\Connections\Servarr\Services\ServarrContextProcessor;
use App\Connections\Servarr\Services\ServarrHistoryLookup;
use App\Connections\Servarr\Sync\RadarrSyncAdapter;
use App\Connections\Servarr\Sync\ServarrFileSync;
use App\Connections\Servarr\Sync\ServarrItemMapper;
use App\Connections\Servarr\Sync\ServarrItemReconcile;
use App\Connections\Servarr\Sync\ServarrSyncWrites;
use App\Connections\Servarr\Sync\ServarrTitleVerdicts;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Library\Exclusions\ScanExclusionPolicyFactory;
use App\Library\Files\MediaWriteTransaction;
use App\MediaManager\MediaManagerSyncStats;
use App\MediaManager\Repositories\MediaManagerSatelliteRepository;
use App\MediaManager\Repositories\MediaManagerTitleRepository;
use PHPUnit\Framework\TestCase;

/**
 * Radarr's adapter of the media manager sync: what it asks Radarr for each of its four
 * operations, how it maps a movie, and that it adds nothing below a movie.
 */
final class RadarrSyncAdapterTest extends TestCase
{
    private ServarrBulkClient $bulk;
    private ServarrItemClient $items;
    private ServarrFilesClient $files;
    private MediaManagerSatelliteRepository $repository;

    protected function setUp(): void
    {
        $this->bulk = self::createStub(ServarrBulkClient::class);
        $this->items = self::createStub(ServarrItemClient::class);
        $this->files = self::createStub(ServarrFilesClient::class);
        $this->repository = self::createStub(MediaManagerSatelliteRepository::class);
    }

    public function testItSyncsRadarrAloneAndLooksEachMovieUpAlone(): void
    {
        $adapter = $this->adapter();

        self::assertSame(['radarr'], $adapter->types());
        self::assertFalse($adapter->walksCatalog());
    }

    /** Its catalog is the movie list, one item is a movie by its ID, and the files are the movie's files. */
    public function testItsOperationsAskRadarrForTheMovieAndItsFiles(): void
    {
        $context = self::context();
        $catalog = ServarrCatalog::fromItems(['/movies/zulu (1964)' => ['id' => 7, 'path' => '/movies/Zulu (1964)']]);
        $file = ServarrApiFile::fromApiData(['id' => 3, 'movieId' => 7, 'path' => '/movies/Zulu (1964)/Zulu.mkv'], 'movieId');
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

    /** A movie's community rating is Radarr's Trakt score, because Radarr sends no flat one. */
    public function testAMovieMapsWithRadarrsTraktCommunityRating(): void
    {
        [$mapped, $row] = $this->adapter()->mapItem(self::context(), ['id' => 7, 'title' => 'Zulu', 'tmdbId' => 14433, 'ratings' => ['value' => 9.9, 'trakt' => ['value' => 7.4]]]);

        self::assertSame([7, 'Zulu', 14433], [$mapped['remote_id'], $mapped['title'], $mapped['tmdb_id']]);
        self::assertNotNull($row);
        self::assertSame(7.4, $row['rating_community'] ?? null);
    }

    /** Radarr holds nothing below a movie, so its entries, its file writes, and its listed files change nothing. */
    public function testItAddsNothingBelowAMovie(): void
    {
        $this->repository = $this->createMock(MediaManagerSatelliteRepository::class);
        $this->repository->expects(self::never())->method(self::anything());
        $adapter = $this->adapter();
        $writes = [['id' => 5, 'size' => 1, 'title_id' => 1, 'data' => []]];

        $adapter->syncEntries(self::context(), 1, ['id' => 7], new MediaManagerSyncStats());
        $adapter->placeListedFiles(1, 3, '/movies/Zulu (1964)', ['files' => [5], 'records' => ['9'], 'whole' => true], new MediaManagerSyncStats());

        self::assertSame($writes, $adapter->keepFileWrites(self::context(), $writes));
    }

    private function adapter(): RadarrSyncAdapter
    {
        $logger = self::createStub(LoggerInterface::class);
        $results = new ResultHandler($logger);
        $transaction = self::createStub(MediaWriteTransaction::class);
        $titles = self::createStub(MediaManagerTitleRepository::class);
        $failures = new ServarrFetchFailureTracker();
        $writes = new ServarrSyncWrites($logger, self::createStub(ServarrTagClient::class), $this->repository, $titles, $transaction, $results, $failures, self::createStub(ServarrCustomFormatClient::class));
        $fileSync = new ServarrFileSync($logger, $this->repository, $transaction, $results, $failures, self::createStub(ScanExclusionPolicyFactory::class));
        $verdicts = new ServarrTitleVerdicts($this->repository, $titles, $results, self::createStub(ServarrTitlesElsewhere::class));
        $reconcile = new ServarrItemReconcile($logger, self::createStub(ServarrContextProcessor::class), $this->repository, $titles, $transaction, $results, $failures, self::createStub(ServarrLookupClient::class), self::createStub(ServarrHistoryLookup::class), $writes, $fileSync, $verdicts);

        return new RadarrSyncAdapter($this->bulk, $this->items, $this->files, new ServarrItemMapper($logger, self::createStub(ServarrQualityProfileClient::class)), $reconcile);
    }

    private static function context(): ServarrContext
    {
        $meta = ServarrTypeMeta::forType('radarr');
        self::assertNotNull($meta);

        return new ServarrContext($meta, '/movies/Zulu (1964)', 'http://radarr.fixture', 'fixture-token', 3, 'Movies');
    }
}
