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
use App\Connections\Servarr\Sync\LidarrSyncAdapter;
use App\Connections\Servarr\Updates\ServarrOwedPathSender;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Progress\ProgressCount;
use App\Core\Progress\WorkProgressListener;
use App\Core\Utils\Cast;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Library\Exclusions\ScanExclusionPolicyFactory;
use App\Library\Files\MediaWriteTransaction;
use App\Library\Identity\AbsoluteEpisodeLinks;
use App\Library\Merge\MetadataMergeService;
use App\MediaManager\MediaManagerOwedReads;
use App\MediaManager\MediaManagerPassTiming;
use App\MediaManager\MediaManagerReadPaces;
use App\MediaManager\Repositories\MediaManagerSatelliteRepository;
use App\MediaManager\Repositories\MediaManagerTitleAbsenceRepository;
use App\MediaManager\Repositories\MediaManagerTitleRepository;
use App\MediaManager\SonarrFilePlacer;
use PHPUnit\Framework\TestCase;
use Tests\Support\Connections\ServarrSyncGraph;
use Tests\Support\Logging\SpyLogger;

/**
 * Lidarr's adapter of the media manager sync: what it asks Lidarr for each of its four
 * operations, and how its walk of the artists answers for the album titles, over doubles of
 * Lidarr and the database that answer from a small library this test describes.
 */
final class LidarrSyncAdapterTest extends TestCase
{
    private const string ARTIST = '/music/M2M';

    private SpyLogger $log;
    private ServarrFetchFailureTracker $failures;
    private ?int $connectionId = 1;

    /** @var list<array{id: int, title_path: string, connection_id?: int, artist_remote_id?: int}> the album titles */
    private array $titles = [];

    /** @var array<int, array<string, mixed>> Lidarr's artists, by ID */
    private array $artists = [];

    /** @var array<int, array<int, array<string, mixed>>> each artist's track files, by track file ID */
    private array $trackFiles = [];

    /** @var array<string, int> the album title of each indexed file, by its path */
    private array $fileTitles = [];

    /** @var array<string, true> the indexed files Tabularr saw leave, by path */
    private array $retired = [];

    private bool $lookupFails = false;
    private bool $trackFileReadFails = false;

    /** @var array{byArtist: array<int, array{artist: array<string, mixed>, titles: list<array<string, mixed>>}>, unresolvedTitleIds: list<int>, unansweredTitleIds: list<int>}|null the resolver's answer, or null for every album under artist 1 */
    private ?array $resolution = null;

    private bool $secondRoundFails = false;
    private bool $holdsRow = false;

    /** @var array<int, string> the tag names Tabularr holds for the connection, by ID */
    private array $heldTagNames = [];

    /** @var list<array<string, mixed>> the tags Lidarr lists */
    private array $tags = [];

    /** @var list<int> the titles recorded as not in Lidarr */
    private array $recordedUnmatched = [];

    /** @var list<int> the titles written */
    private array $written = [];

    private int $titleLookups = 0;
    /** @var list<int> the connections whose pace a walk recorded */
    private array $pacesRecorded = [];
    private bool $tagsMustNotBeRead = false;
    private ?ServarrOwedPathSender $owedPaths = null;

    protected function setUp(): void
    {
        $this->log = new SpyLogger();
        $this->failures = new ServarrFetchFailureTracker();
        $this->artists = [1 => ['id' => 1, 'artistName' => 'M2M', 'path' => self::ARTIST, 'tags' => [], 'statistics' => []]];
    }

    public function testItSyncsLidarrAloneAndWalksItsCatalog(): void
    {
        $adapter = ServarrSyncGraph::partOf($this->service(), LidarrSyncAdapter::class);

        self::assertSame(['lidarr'], $adapter->types());
        self::assertTrue($adapter->walksCatalog());
    }

    /** Its catalog is the artist list, one item is an artist by its ID, and the files are an artist's track files. */
    public function testItsOperationsAskLidarrForArtistsAndTrackFiles(): void
    {
        $this->albumTitles(10);
        $this->trackFiles[1] = [5 => ['id' => 5, 'albumId' => 50, 'path' => self::ARTIST . '/Album 10/01.flac']];
        $adapter = ServarrSyncGraph::partOf($this->service(), LidarrSyncAdapter::class);
        $context = $this->context();

        self::assertSame(['/music/m2m'], array_map(strtolower(...), $adapter->listCatalog($context)->pathKeys()));
        self::assertSame('M2M', $adapter->lookUpItem($context, 1)->getValue()['artistName'] ?? null);
        self::assertSame([5], array_keys($adapter->listFiles($context, 1)));
    }

    /** A Lidarr context without a connection counts each album failed and asks Lidarr nothing. */
    public function testAContextWithNoConnectionCountsEveryAlbumFailedAndAsksNothing(): void
    {
        $this->connectionId = null;
        $this->albumTitles(10, 20);
        $this->tagsMustNotBeRead = true;

        $stats = $this->service()->syncForce();

        self::assertSame(2, $stats->getFailed());
    }

    /** A track file that names no indexed file is said out loud, with the artist and a path. */
    public function testATrackFileThatMatchesNoIndexedFileIsNamedInAWarning(): void
    {
        $this->albumTitles(10);
        $this->trackFiles[1] = [5 => ['id' => 5, 'albumId' => 50, 'path' => '/elsewhere/M2M/Album 10/01.flac']];

        $this->service()->syncForce();

        self::assertContains(
            'None of 1 track file path for artist 1 matches an indexed file. One artist without a match is normal because a nominated candidate can fail to match. If this repeats across many artists, Lidarr\'s paths no longer match the indexed paths, such as "/elsewhere/M2M/Album 10/01.flac".',
            $this->log->messagesAt(LogLevel::Warning),
        );
    }

    /** A track file of a file Tabularr saw leave says nothing about Lidarr's paths, so it warns of nothing. */
    public function testATrackFileOfARetiredFileWarnsOfNothing(): void
    {
        $this->albumTitles(10);
        $this->trackFiles[1] = [5 => ['id' => 5, 'albumId' => 50, 'path' => '/elsewhere/M2M/Album 10/01.flac']];
        $this->retired['/elsewhere/M2M/Album 10/01.flac'] = true;

        $this->service()->syncForce();

        self::assertSame([], $this->warningsNaming('track file path'));
    }

    /** A track file without an album or a path is not looked up and warns of nothing. */
    public function testATrackFileWithoutAnAlbumOrAPathIsNotLookedUp(): void
    {
        $this->albumTitles(10);
        $this->trackFiles[1] = [
            5 => ['id' => 5, 'albumId' => 0, 'path' => self::ARTIST . '/Album 10/01.flac'],
            6 => ['id' => 6, 'albumId' => 50, 'path' => ''],
        ];

        $this->service()->syncForce();

        self::assertSame(0, $this->titleLookups);
        self::assertSame([], $this->warningsNaming('track file path'));
    }

    /** A first fill writes only the albums it was given, even where the artist's track files reach another. */
    public function testAFirstFillWritesOnlyTheAlbumsItWasGiven(): void
    {
        $this->albumTitles(10, 20);
        $this->trackFiles[1] = [
            5 => ['id' => 5, 'albumId' => 50, 'path' => self::ARTIST . '/Album 10/01.flac'],
            6 => ['id' => 6, 'albumId' => 60, 'path' => self::ARTIST . '/Album 20/01.flac'],
        ];
        $this->fileTitles = [self::ARTIST . '/Album 10/01.flac' => 10, self::ARTIST . '/Album 20/01.flac' => 20];

        $this->service()->syncChangedTitles('lidarr', [self::ARTIST . '/Album 10']);

        self::assertSame([10], $this->written);
        self::assertContains('First fill scope: 1 of 2 matched album(s) requested for artist 1.', $this->log->messagesAt(LogLevel::Debug));
    }

    /** A failed lookup of a title in the join leaves the artist's albums unanswered, so none is recorded as not in Lidarr. */
    public function testAFailedTitleLookupInTheJoinRecordsNoAlbumAsMissing(): void
    {
        $this->albumTitles(10);
        $this->trackFiles[1] = [5 => ['id' => 5, 'albumId' => 50, 'path' => self::ARTIST . '/Album 10/01.flac']];
        $this->lookupFails = true;

        $this->service()->syncForce();

        self::assertSame([], $this->recordedUnmatched);
    }

    /** An artist whose tag a person renamed in Lidarr marks its album changed, though the album's row already holds its data. */
    public function testARenamedTagOfTheArtistMarksItsAlbumChanged(): void
    {
        $this->albumTitles(10);
        $this->artists[1]['tags'] = [5];
        $this->tags = [['id' => 5, 'label' => 'new name']];
        $this->heldTagNames = [5 => 'old name'];
        $this->holdsRow = true;
        $this->trackFiles[1] = [5 => ['id' => 5, 'albumId' => 50, 'path' => self::ARTIST . '/Album 10/01.flac']];
        $this->fileTitles = [self::ARTIST . '/Album 10/01.flac' => 10];

        $stats = $this->service()->syncForce();

        self::assertSame([], $this->written);
        self::assertContains(10, $stats->changedRows()->titleIds());
    }

    /** A second round whose fetch fails leaves the albums no walk reached unanswered, so none is recorded as not in Lidarr. */
    public function testASecondRoundThatFailsRecordsNoAlbumAsMissing(): void
    {
        $this->albumTitles(10);
        $this->trackFiles[1] = [];
        $this->secondRoundFails = true;

        $this->service()->syncForce();

        self::assertSame([], $this->recordedUnmatched);
    }

    /** An album the resolver left out of its answer still completes, so the bar reaches its end. */
    public function testEveryAlbumCompletesWhenTheResolverLeavesOneOut(): void
    {
        $this->albumTitles(10, 20);
        $this->resolution = ['byArtist' => [1 => ['artist' => $this->artists[1], 'titles' => [$this->titles[0]]]], 'unresolvedTitleIds' => [], 'unansweredTitleIds' => []];
        $progress = new class implements WorkProgressListener {
            /** @var list<array{int, int}> */
            public array $steps = [];

            public function advance(int $done, int $total, string $detail = ''): void
            {
                $this->steps[] = [$done, $total];
            }

            public function note(string $detail, float $unitFraction = 0.0, ?ProgressCount $count = null): void {}
        };

        $this->service()->syncForce(progress: $progress);

        self::assertContains([2, 2], $progress->steps);
    }

    /** The albums the walk wrote nothing for are counted once for the pass, in one debug line. */
    public function testTheAlbumsAWalkDidNotWriteAreCountedInOneLine(): void
    {
        $this->albumTitles(10);
        $this->trackFiles[1] = [];

        $this->service()->syncForce();

        self::assertContains(
            '1 of 1 album title(s) undecorated this pass (0 could not be placed with any Lidarr artist, 0 of them unanswered; the rest matched an artist but no track file).',
            $this->log->messagesAt(LogLevel::Debug),
        );
    }

    /** Known artists that hold none of several albums leave all of them to the artist list, and the line says so. */
    public function testKnownArtistsThatHoldNoneOfSeveralAlbumsLeaveThemToTheList(): void
    {
        $this->albumTitles(10, 20);
        foreach ($this->titles as $index => $title) {
            $this->titles[$index] += ['connection_id' => 1, 'artist_remote_id' => 1];
        }
        $this->trackFiles[1] = [];

        $this->service()->syncChangedTitles('lidarr', [self::ARTIST . '/Album 10', self::ARTIST . '/Album 20']);

        self::assertContains(
            'The 1 artist known for 2 album titles of Lidarr did not hold them, so the artist list is downloaded for them.',
            $this->log->messagesAt(LogLevel::Verbose),
        );
    }

    /** A walk with no failed fetch keeps its connection's pace for the next scan's bar. */
    public function testACleanWalkKeepsItsPace(): void
    {
        $this->albumTitles(10);
        $this->trackFiles[1] = [];

        $this->service()->syncForce();

        self::assertSame([1], $this->pacesRecorded);
    }

    /** A walk with a failed fetch keeps no pace, because the failure's wait is not the connection's pace. */
    public function testAFailedWalkKeepsNoPace(): void
    {
        $this->albumTitles(10);
        $this->trackFileReadFails = true;

        $this->service()->syncForce();

        self::assertSame([], $this->pacesRecorded);
    }

    /** Lidarr writes no title folder, so a pass sends it no owed folder, and its albums take no lookup route of their own. */
    public function testLidarrIsSentNoOwedFolderAndLogsNoLookupRoutes(): void
    {
        $this->albumTitles(10);
        $this->trackFiles[1] = [];
        $this->owedPaths = $this->createMock(ServarrOwedPathSender::class);
        $this->owedPaths->expects(self::never())->method('sendOwed');

        $this->service()->syncChangedTitles('lidarr', [self::ARTIST . '/Album 10']);

        self::assertSame([], array_values(array_filter($this->log->messagesAt(LogLevel::Verbose), static fn(string $line): bool => str_starts_with($line, 'Lookup routes for'))));
    }

    /** An album no artist was found for and no probe answered is left unrecorded, and one line says how many. */
    public function testAnAlbumWithNoArtistAndNoAnswerIsLeftForALaterPass(): void
    {
        $this->albumTitles(10);
        $this->resolution = ['byArtist' => [], 'unresolvedTitleIds' => [10], 'unansweredTitleIds' => [10]];

        $stats = $this->service()->syncForce();

        self::assertSame([10], $stats->getUnplacedTitleIds());
        self::assertSame([], $this->recordedUnmatched);
        self::assertContains('Left 1 album title(s) with no Lidarr artist and no probe answer unrecorded, so a later pass looks for them again.', $this->log->messagesAt(LogLevel::Verbose));
    }

    private function albumTitles(int ...$ids): void
    {
        foreach ($ids as $id) {
            $this->titles[] = ['id' => $id, 'title_path' => self::ARTIST . '/Album ' . $id];
        }
    }

    /** @return list<string> the warnings whose text holds `$words` */
    private function warningsNaming(string $words): array
    {
        return array_values(array_filter($this->log->messagesAt(LogLevel::Warning), static fn(string $line): bool => str_contains($line, $words)));
    }

    private function context(): ServarrContext
    {
        $meta = ServarrTypeMeta::forType('lidarr');
        self::assertNotNull($meta);

        return new ServarrContext($meta, self::ARTIST, 'http://lidarr.fixture', 'fixture-token', $this->connectionId, 'Lidarr');
    }

    private function service(): ServarrSyncService
    {
        $context = $this->context();
        $contexts = self::createStub(ServarrContextProcessor::class);
        $contexts->method('create')->willReturn($context);
        $contexts->method('coveredLibraryPaths')->willReturn(['/music']);

        $titles = fn(): array => array_map(static fn(array $title): array => $title + ['connection_id' => 0, 'artist_remote_id' => 0, 'remote_id' => 0, 'remote_updated_at' => null], $this->titles);
        $repository = self::createStub(MediaManagerSatelliteRepository::class);
        $repository->method('findAllTitles')->willReturnCallback($titles);
        $repository->method('findTitlesAtPaths')->willReturnCallback(static fn(array $paths): array => array_values(array_filter($titles(), static fn(array $title): bool => in_array($title['title_path'], $paths, true))));
        $repository->method('upsertMediaTags')->willReturn(Result::successWithInt(0));
        $repository->method('mediaTagNames')->willReturnCallback(fn(): array => $this->heldTagNames);
        $repository->method('refreshMediaTagTitleCounts')->willReturn(Result::successWithInt(0));
        $repository->method('liveFilesOfTitles')->willReturn(Result::successWithArray([]));
        $repository->method('trackEntryIdsByRemoteFileId')->willReturn([]);
        $repository->method('holdsRetiredFileAmongPaths')->willReturnCallback(fn(array $paths): Result => Result::successWithBool(isset($this->retired[PathNormalizer::normalize(Cast::toString($paths[0] ?? ''))])));
        $repository->method('findTitleIdAmongFilePaths')->willReturnCallback(function (array $paths): Result {
            $this->titleLookups++;
            if ($this->lookupFails) {
                return Result::databaseFailure('lookup failed')->withCategory('test');
            }

            return Result::successWithInt($this->fileTitles[PathNormalizer::normalize(Cast::toString($paths[0] ?? ''))] ?? 0, '', LogLevel::Debug)->withCategory('test');
        });

        $bulk = self::createStub(ServarrBulkClient::class);
        $bulk->method('getAllItemsByPath')->willReturnCallback(function (): ServarrCatalog {
            $byPath = [];
            foreach ($this->artists as $artist) {
                $byPath[PathNormalizer::servicePathKey(Cast::toString($artist['path'] ?? ''))] = $artist;
            }

            return ServarrCatalog::fromItems($byPath);
        });
        $items = self::createStub(ServarrItemClient::class);
        $items->method('findItem')->willReturnCallback(fn(ServarrContext $context, int $id): Result => isset($this->artists[$id]) ? Result::successWithArray($this->artists[$id], '', LogLevel::Debug) : Result::invalidArgumentFailure('no artist'));
        $trackFiles = self::createStub(LidarrTrackFileClient::class);
        $trackFiles->method('getTrackFiles')->willReturnCallback(function (ServarrContext $context, int $artistId): array {
            if ($this->trackFileReadFails) {
                $this->failures->recordFailure();
                return [];
            }

            return $this->trackFiles[$artistId] ?? [];
        });
        $albums = self::createStub(LidarrAlbumClient::class);
        $albums->method('getAlbumsByIds')->willReturnCallback(static function (ServarrContext $context, array $ids): array {
            $found = [];
            foreach ($ids as $id) {
                $found[Cast::toInt($id)] = ['id' => Cast::toInt($id), 'title' => 'Album ' . Cast::toInt($id)];
            }

            return $found;
        });
        $tracks = self::createStub(LidarrTrackClient::class);
        $tracks->method('getTracks')->willReturn([]);
        $tags = self::createStub(ServarrTagClient::class);
        $tags->method('getAllTags')->willReturnCallback(function (): array {
            if ($this->tagsMustNotBeRead) {
                self::fail('The tag list was read.');
            }

            return $this->tags;
        });
        $files = self::createStub(ServarrFilesClient::class);
        $files->method('hydrateFiles')->willReturn([]);

        $titleRepository = self::createStub(MediaManagerTitleRepository::class);
        $titleRepository->method('holdsTitle')->willReturnCallback(fn(): Result => Result::successWithBool($this->holdsRow));
        $titleRepository->method('upsertTitle')->willReturnCallback(function (int $titleId): Result {
            $this->written[] = $titleId;
            return Result::success('written', LogLevel::Debug)->withCategory('test');
        });
        $titleRepository->method('heldTitleIds')->willReturn(Result::successWithArray([]));
        $titleRepository->method('findHolderAmong')->willReturn(Result::successWithInt(0));
        $titleRepository->method('release')->willReturn(Result::successWithBool(false));
        $titleRepository->method('markTitleSyncIncomplete')->willReturn(Result::success());

        $absences = self::createStub(MediaManagerTitleAbsenceRepository::class);
        $absences->method('forget')->willReturn(Result::success());
        $absences->method('recordUnmatched')->willReturnCallback(function (array $titleIds): Result {
            foreach ($titleIds as $titleId) {
                $this->recordedUnmatched[] = Cast::toInt($titleId);
            }
            return Result::success();
        });

        $resolver = self::createStub(LidarrArtistResolver::class);
        $resolver->method('resolve')->willReturnCallback(fn(ServarrContext $context, ServarrCatalog $artists, array $titles): array => $this->resolution
            ?? ['byArtist' => [1 => ['artist' => $this->artists[1], 'titles' => $titles]], 'unresolvedTitleIds' => [], 'unansweredTitleIds' => []]);
        $resolver->method('placeUnreached')->willReturnCallback(function (): array {
            if ($this->secondRoundFails) {
                $this->failures->recordFailure();
            }
            return [];
        });
        $resolver->method('settleUnanswered')->willReturn([]);
        $resolver->method('answersEveryFolder')->willReturn(true);
        $resolver->method('settleAlbumsOfDeletedArtists')->willReturn(['letGo' => [], 'kept' => []]);

        $owedReads = self::createStub(MediaManagerOwedReads::class);
        $paces = self::createStub(MediaManagerReadPaces::class);
        $paces->method('startPass')->willReturn(new MediaManagerPassTiming(static fn(): float => 0.0));
        $paces->method('record')->willReturnCallback(function (int $connectionId): void {
            $this->pacesRecorded[] = $connectionId;
        });
        $owedReads->method('paces')->willReturn($paces);

        $history = self::createStub(ServarrHistoryLookup::class);
        $history->method('recentImports')->willReturn(ServarrHistoryImports::none());
        $merge = self::createStub(MetadataMergeService::class);
        $merge->method('mergeTitles')->willReturn(Result::success('merged', LogLevel::Debug)->withCategory('test'));
        $transaction = self::createStub(MediaWriteTransaction::class);
        $transaction->method('run')->willReturnCallback(static fn(callable $work): mixed => $work());
        $customFormats = self::createStub(ServarrCustomFormatClient::class);
        $customFormats->method('list')->willReturn(Result::successWithArray([]));

        return ServarrSyncGraph::service(
            $this->log,
            $contexts,
            $bulk,
            $items,
            self::createStub(ServarrLookupClient::class),
            $tags,
            self::createStub(SonarrEpisodeClient::class),
            $albums,
            $tracks,
            $trackFiles,
            $files,
            $repository,
            $titleRepository,
            $absences,
            self::createStub(ServarrQualityProfileClient::class),
            $merge,
            $transaction,
            new ResultHandler($this->log),
            $this->failures,
            $resolver,
            self::createStub(ScanExclusionPolicyFactory::class),
            $customFormats,
            self::createStub(ServarrRootFolderRecorder::class),
            $this->owedPaths ?? self::createStub(ServarrOwedPathSender::class),
            $owedReads,
            self::createStub(AbsoluteEpisodeLinks::class),
            self::createStub(SonarrFilePlacer::class),
            $history,
            self::createStub(ServarrTitlesElsewhere::class),
        );
    }
}
