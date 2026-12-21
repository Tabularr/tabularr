<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Servarr\Sync;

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
use App\Connections\Servarr\Models\ServarrApiFile;
use App\Connections\Servarr\Models\ServarrCatalog;
use App\Connections\Servarr\Models\ServarrContext;
use App\Connections\Servarr\Models\ServarrHistoryImports;
use App\Connections\Servarr\Models\ServarrTypeMeta;
use App\Connections\Servarr\Resolution\LidarrArtistResolver;
use App\Connections\Servarr\Resolution\ServarrTitlesElsewhere;
use App\Connections\Servarr\Services\ServarrContextProcessor;
use App\Connections\Servarr\Services\ServarrHistoryLookup;
use App\Connections\Servarr\Services\ServarrRootFolderRecorder;
use App\Connections\Servarr\Services\ServarrSyncService;
use App\Connections\Servarr\Updates\ServarrOwedPathSender;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Library\Exclusions\ScanExclusionPolicy;
use App\Library\Exclusions\ScanExclusionPolicyFactory;
use App\Library\Files\MediaWriteTransaction;
use App\Library\Identity\AbsoluteEpisodeLinks;
use App\Library\Merge\MetadataMergeService;
use App\MediaManager\MediaManagerOwedReads;
use App\MediaManager\MediaManagerScanCoverage;
use App\MediaManager\Repositories\MediaManagerSatelliteRepository;
use App\MediaManager\Repositories\MediaManagerTitleAbsenceRepository;
use App\MediaManager\Repositories\MediaManagerTitleRepository;
use App\MediaManager\SonarrFilePlacer;
use PHPUnit\Framework\TestCase;
use Tests\Support\Connections\ServarrSyncGraph;
use Tests\Support\Logging\SpyLogger;

/**
 * The shared reconcile and the title-by-title reconcile of Sonarr and Radarr, for the branches
 * of the loop the other sync tests do not reach, over doubles of the app and the database that
 * answer from a small library this test describes.
 */
final class ServarrItemReconcileTest extends TestCase
{
    private const string LIBRARY = '/tv';

    private SpyLogger $log;
    private ServarrFetchFailureTracker $failures;
    private string $type = 'sonarr';
    private int $connectionId = 1;

    /** @var list<array<string, mixed>> the title rows the database answers */
    private array $titles = [];

    /** @var array<int, array<string, mixed>> the items the app holds, by ID */
    private array $items = [];

    /** @var list<string> the title paths no connection covers */
    private array $uncovered = [];

    private bool $episodesFail = false;
    /** @var Result<bool>|null */
    private ?Result $holdsAmongPaths = null;
    private int $spellingChecks = 0;

    /** @var array<int, string> the tag names Tabularr holds, by ID */
    private array $heldTagNames = [];

    /** @var list<array<string, mixed>> the tags the app lists */
    private array $tags = [];

    /** @var list<string> the requests the app received, by what was asked */
    private array $asked = [];

    /** @var list<int> the titles written */
    private array $written = [];

    private int $placed = 0;
    private bool $holdsRow = false;
    private int $tagWrites = 0;

    protected function setUp(): void
    {
        $this->log = new SpyLogger();
        $this->failures = new ServarrFetchFailureTracker();
    }

    /** A title row without an ID is discounted, and a pass that discounted its whole scope says so in a warning. */
    public function testATitleWithoutAnIdIsDiscounted(): void
    {
        $this->titles = [['id' => 0, 'title_path' => self::LIBRARY . '/Ippo']];

        $this->service()->syncForce();

        self::assertContains(MediaManagerScanCoverage::unassignedWarning(1), $this->log->messagesAt(LogLevel::Warning));
        self::assertSame([], $this->asked);
    }

    /** A pass that read some titles and discounted others says how many it discounted, at verbose. */
    public function testAPassThatReadSomeTitlesCountsTheDiscountedOnes(): void
    {
        $this->series(1, 'Ippo');
        $this->titles[] = ['id' => 2, 'title_path' => '/elsewhere/Bluey'];
        $this->uncovered = ['/elsewhere/Bluey'];

        $this->service()->syncForce();

        self::assertContains('Discounted 1 title(s) outside a usable Sonarr, Radarr, or Lidarr connection.', $this->log->messagesAt(LogLevel::Verbose));
        self::assertSame([], array_filter($this->log->messagesAt(LogLevel::Warning), static fn(string $line): bool => $line === MediaManagerScanCoverage::unassignedWarning(1)));
    }

    /** A pass that deferred its only covered title and discounted another reads nothing, and says so without the unassigned warning. */
    public function testAPassOfDeferredAndDiscountedTitlesGivesNoUnassignedWarning(): void
    {
        $this->series(1, 'Ippo');
        $this->titles[] = ['id' => 2, 'title_path' => '/elsewhere/Bluey'];
        $this->uncovered = ['/elsewhere/Bluey'];

        $this->service()->syncForce(skipTitleIds: [1]);

        self::assertNotContains(MediaManagerScanCoverage::unassignedWarning(1), $this->log->messagesAt(LogLevel::Warning));
        self::assertContains('Deferred 1 title(s) to wave 2 — their media info is still being read this scan.', $this->log->messagesAt(LogLevel::Verbose));
    }

    /** A context without a connection reads the tag list but writes no tag catalog, and a title it matches cannot be saved. */
    public function testAContextWithoutAConnectionWritesNothing(): void
    {
        $this->connectionId = 0;
        $this->series(1, 'Ippo');
        $this->tags = [['id' => 5, 'label' => 'anime']];

        $stats = $this->service()->syncForce(preferBulkPathLookup: true);

        self::assertSame(0, $this->tagWrites);
        self::assertSame([], $this->written);
        self::assertContains('Source title write failed; canonical merge skipped: media_title_id=1 path="/tv/Ippo"', $this->log->messagesAt(LogLevel::Error));
        self::assertSame(1, $stats->getFailed());
    }

    /** A remote ID another connection stored names an item on that server, so the title is looked for in the catalog. */
    public function testARemoteIdAnotherConnectionStoredIsNotRead(): void
    {
        $this->series(1, 'Ippo', ['connection_id' => 2, 'remote_id' => 7]);

        $this->service()->syncChangedTitles('sonarr', [self::LIBRARY . '/Ippo']);

        self::assertNotContains('item 7', $this->asked);
        self::assertContains('catalog', $this->asked);
        self::assertSame([1], $this->written);
    }

    /** An item read by its stored ID with no path is believed, so the catalog is not downloaded. */
    public function testAnItemReadByItsStoredIdWithNoPathIsBelieved(): void
    {
        $this->series(1, 'Ippo', ['connection_id' => 1, 'remote_id' => 7]);
        $this->items[7]['path'] = '';

        $this->service()->syncChangedTitles('sonarr', [self::LIBRARY . '/Ippo']);

        self::assertNotContains('catalog', $this->asked);
        self::assertSame([1], $this->written);
    }

    /** An item read by the title's stored ID keeps it, though the app spells its folder in another Unicode form another title stands at. */
    public function testAnItemReadByItsStoredIdDoesNotYieldToAnotherSpelling(): void
    {
        $decomposed = self::LIBRARY . "/Cafe\u{301}";
        $this->titles[] = ['id' => 1, 'title_path' => $decomposed, 'connection_id' => 1, 'remote_id' => 7, 'remote_updated_at' => null];
        $this->items[7] = ['id' => 7, 'title' => 'Café', 'path' => self::LIBRARY . '/Café'];
        $this->holdsAmongPaths = Result::successWithBool(true);

        $this->service()->syncChangedTitles('sonarr', [$decomposed]);

        self::assertSame(0, $this->spellingChecks);
        self::assertSame([1], $this->written);
    }

    /** A title in another spelling keeps the item when the database cannot say whether a title stands at the app's spelling. */
    public function testAFailedSpellingCheckLeavesTheItemToTheTitle(): void
    {
        $decomposed = self::LIBRARY . "/Cafe\u{301}";
        $this->titles[] = ['id' => 1, 'title_path' => $decomposed, 'connection_id' => 0, 'remote_id' => 0, 'remote_updated_at' => null];
        $this->items[7] = ['id' => 7, 'title' => 'Café', 'path' => self::LIBRARY . '/Café'];
        $this->holdsAmongPaths = Result::databaseFailure('read failed');

        $this->service()->syncForce(preferBulkPathLookup: true);

        self::assertSame(1, $this->spellingChecks);
        self::assertSame([1], $this->written);
    }

    /** A series whose tag a person renamed in Sonarr marks its title changed, though its row already holds its data. */
    public function testARenamedTagMarksTheTitleChanged(): void
    {
        $this->series(1, 'Ippo', ['connection_id' => 1, 'remote_id' => 7, 'title' => 'Ippo', 'tags' => '[5]', 'remote_updated_at' => '2026-12-01 00:00:00']);
        $this->holdsRow = true;
        $this->items[7]['tags'] = [5];
        $this->tags = [['id' => 5, 'label' => 'new name']];
        $this->heldTagNames = [5 => 'old name'];

        $stats = $this->service()->syncForce(preferBulkPathLookup: true);

        self::assertContains(1, $stats->changedRows()->titleIds());
    }

    /** An item without the app's own ID reads no files, because no request can name it. */
    public function testAnItemWithoutItsIdReadsNoFiles(): void
    {
        $this->series(1, 'Ippo', ['connection_id' => 1, 'remote_id' => 7]);
        unset($this->items[7]['id']);

        $this->service()->syncChangedTitles('sonarr', [self::LIBRARY . '/Ippo']);

        self::assertSame([1], $this->written);
        self::assertSame([], array_values(array_filter($this->asked, static fn(string $asked): bool => str_starts_with($asked, 'files'))));
    }

    /** Files Sonarr listed are placed on their episodes only when the episodes were read too. */
    public function testFilesArePlacedOnlyWhenTheEpisodesWereRead(): void
    {
        $this->series(1, 'Ippo');

        $this->service()->syncForce(preferBulkPathLookup: true);
        $this->episodesFail = true;
        $this->service()->syncForce(preferBulkPathLookup: true);

        self::assertSame(1, $this->placed);
    }

    /** A title the app has no item for is recorded, and the pass closes with its summary and, for a failure, the type's line. */
    public function testThePassClosesWithItsSummaryAndTheFailureLineOfItsType(): void
    {
        $this->series(1, 'Ippo');
        $this->titles[] = ['id' => 2, 'title_path' => self::LIBRARY . '/Bluey', 'connection_id' => 0, 'remote_id' => 0, 'remote_updated_at' => null];

        $this->service()->syncForce(preferBulkPathLookup: true, onlyType: 'sonarr');

        self::assertContains('Recorded 1 title(s) as probed with no Servarr match.', $this->log->messagesAt(LogLevel::Verbose));
        self::assertContains('Done. Total=2 Updated=1 Unchanged=0 Skipped=0 Failed=0 NotListed=1 Files=0/1 matched', $this->log->messagesAt(LogLevel::Verbose));

        $this->log = new SpyLogger();
        $this->connectionId = 0;
        $this->service()->syncForce(preferBulkPathLookup: true, onlyType: 'sonarr');
        $this->log = new SpyLogger();
        $this->service()->syncForce(preferBulkPathLookup: true);

        self::assertContains('The media managers could not read 1 title in this pass: "Ippo", because Tabularr could not save what it read, which the line above names.', $this->log->messagesAt(LogLevel::Info));
    }

    /** A pass limited to Sonarr names Sonarr in its failure line. */
    public function testThePassOfOneTypeNamesTheTypeInItsFailureLine(): void
    {
        $this->connectionId = 0;
        $this->series(1, 'Ippo');

        $this->service()->syncForce(preferBulkPathLookup: true, onlyType: 'sonarr');

        self::assertContains('Sonarr could not read 1 title in this pass: "Ippo", because Tabularr could not save what it read, which the line above names.', $this->log->messagesAt(LogLevel::Info));
    }

    /**
     * @param array<string, mixed> $row
     */
    private function series(int $id, string $folder, array $row = []): void
    {
        $this->titles[] = $row + ['id' => $id, 'title_path' => self::LIBRARY . '/' . $folder, 'connection_id' => 0, 'remote_id' => 0, 'remote_updated_at' => null];
        $this->items[6 + $id] = ['id' => 6 + $id, 'title' => $folder, 'path' => self::LIBRARY . '/' . $folder, 'seasons' => []];
    }

    private function service(): ServarrSyncService
    {
        $meta = ServarrTypeMeta::forType($this->type);
        self::assertNotNull($meta);
        $contexts = self::createStub(ServarrContextProcessor::class);
        $contexts->method('create')->willReturnCallback(fn(string $path): ?ServarrContext => in_array($path, $this->uncovered, true)
            ? null
            : new ServarrContext($meta, $path, 'http://' . $this->type . '.fixture', 'fixture-token', $this->connectionId, ''));
        $contexts->method('coveredLibraryPaths')->willReturn([self::LIBRARY]);
        $contexts->method('extractExternalId')->willReturn(null);

        $repository = self::createStub(MediaManagerSatelliteRepository::class);
        $repository->method('findAllTitles')->willReturnCallback(fn(): array => $this->titles);
        $repository->method('findTitlesAtPaths')->willReturnCallback(fn(array $paths): array => array_values(array_filter($this->titles, static fn(array $title): bool => in_array($title['title_path'], $paths, true))));
        $repository->method('upsertMediaTags')->willReturnCallback(function (): Result {
            $this->tagWrites++;
            return Result::successWithInt(0);
        });
        $repository->method('mediaTagNames')->willReturnCallback(fn(): array => $this->heldTagNames);
        $repository->method('refreshMediaTagTitleCounts')->willReturn(Result::successWithInt(0));
        $repository->method('customFormatNames')->willReturn([]);
        $repository->method('holdsTitleAmongPaths')->willReturnCallback(function (): Result {
            $this->spellingChecks++;
            return $this->holdsAmongPaths ?? Result::successWithBool(false);
        });
        $repository->method('liveFilesOfTitles')->willReturn(Result::successWithArray([]));
        $repository->method('findMediaFileIdAmongPaths')->willReturn(Result::successWithInt(0));
        $repository->method('holdsRetiredFileAmongPaths')->willReturn(Result::successWithBool(false));
        $repository->method('dropFileRecordsExcept')->willReturn(Result::successWithArray([]));
        $repository->method('deleteFileRowsOfTitleExcept')->willReturn(Result::successWithArray([]));
        $repository->method('titlePathsWithFilesUnder')->willReturn(Result::successWithArray([]));

        $bulk = self::createStub(ServarrBulkClient::class);
        $bulk->method('getAllItemsByPath')->willReturnCallback(function (): ServarrCatalog {
            $this->asked[] = 'catalog';
            $byPath = [];
            foreach ($this->items as $item) {
                $byPath[PathNormalizer::servicePathKey(Cast::toString($item['path'] ?? ''))] = $item;
            }
            return ServarrCatalog::fromItems($byPath);
        });
        $items = self::createStub(ServarrItemClient::class);
        $items->method('findItem')->willReturnCallback(function (ServarrContext $context, int $id): Result {
            $this->asked[] = 'item ' . $id;
            return isset($this->items[$id]) ? Result::successWithArray($this->items[$id], '', LogLevel::Debug) : Result::invalidArgumentFailure('no item');
        });
        $files = self::createStub(ServarrFilesClient::class);
        $files->method('getFiles')->willReturnCallback(function (ServarrContext $context, int $id): array {
            $this->asked[] = 'files ' . $id;
            return [1 => ServarrApiFile::fromApiData(['id' => 1, 'seriesId' => $id, 'path' => self::LIBRARY . '/Ippo/Ippo - 001.mkv'], 'seriesId')];
        });
        $episodes = self::createStub(SonarrEpisodeClient::class);
        $episodes->method('getEpisodes')->willReturnCallback(function (): array {
            if ($this->episodesFail) {
                $this->failures->recordFailure();
                return [];
            }
            return [];
        });
        $tags = self::createStub(ServarrTagClient::class);
        $tags->method('getAllTags')->willReturnCallback(fn(): array => $this->tags);
        $customFormats = self::createStub(ServarrCustomFormatClient::class);
        $customFormats->method('list')->willReturn(Result::successWithArray([]));

        $titleRepository = self::createStub(MediaManagerTitleRepository::class);
        $titleRepository->method('holdsTitle')->willReturnCallback(fn(): Result => Result::successWithBool($this->holdsRow));
        $titleRepository->method('upsertTitle')->willReturnCallback(function (int $titleId): Result {
            $this->written[] = $titleId;
            return Result::success('written', LogLevel::Debug)->withCategory('test');
        });
        $titleRepository->method('heldTitleIds')->willReturn(Result::successWithArray([]));
        $titleRepository->method('release')->willReturn(Result::successWithBool(false));
        $titleRepository->method('markTitleSyncIncomplete')->willReturn(Result::success());
        $absences = self::createStub(MediaManagerTitleAbsenceRepository::class);
        $absences->method('forget')->willReturn(Result::success());
        $absences->method('recordUnmatched')->willReturn(Result::success());

        $placer = self::createStub(SonarrFilePlacer::class);
        $placer->method('withAnotherFilesRecord')->willReturn(Result::successWithArray([]));
        $placer->method('place')->willReturnCallback(function (): Result {
            $this->placed++;
            return Result::successWithArray(['files' => [], 'entries' => []]);
        });
        $links = self::createStub(AbsoluteEpisodeLinks::class);
        $links->method('linkTitle')->willReturn(Result::successWithArray([]));
        $history = self::createStub(ServarrHistoryLookup::class);
        $history->method('recentImports')->willReturn(ServarrHistoryImports::none());
        $merge = self::createStub(MetadataMergeService::class);
        $merge->method('mergeTitles')->willReturn(Result::success('merged', LogLevel::Debug)->withCategory('test'));
        $transaction = self::createStub(MediaWriteTransaction::class);
        $transaction->method('run')->willReturnCallback(static fn(callable $work): mixed => $work());
        $policy = self::createStub(ScanExclusionPolicyFactory::class);
        $policy->method('current')->willReturn(ScanExclusionPolicy::fromLists([], [], [], []));

        return ServarrSyncGraph::service(
            $this->log,
            $contexts,
            $bulk,
            $items,
            self::createStub(ServarrLookupClient::class),
            $tags,
            $episodes,
            self::createStub(LidarrAlbumClient::class),
            self::createStub(LidarrTrackClient::class),
            self::createStub(LidarrTrackFileClient::class),
            $files,
            $repository,
            $titleRepository,
            $absences,
            self::createStub(ServarrQualityProfileClient::class),
            $merge,
            $transaction,
            new ResultHandler($this->log),
            $this->failures,
            self::createStub(LidarrArtistResolver::class),
            $policy,
            $customFormats,
            self::createStub(ServarrRootFolderRecorder::class),
            self::createStub(ServarrOwedPathSender::class),
            self::createStub(MediaManagerOwedReads::class),
            $links,
            $placer,
            $history,
            self::createStub(ServarrTitlesElsewhere::class),
        );
    }
}
