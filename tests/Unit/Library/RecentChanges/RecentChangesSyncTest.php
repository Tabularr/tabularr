<?php

declare(strict_types=1);

namespace Tests\Unit\Library\RecentChanges;

use App\Config\Config;
use App\Config\Model\Library;
use App\Config\Model\LibraryPath;
use App\Config\Registry\LibraryRegistry;
use App\Config\SettingsRegistry;
use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionFailure;
use App\Connections\Registry\ConnectionHealthLedger;
use App\Connections\Registry\ConnectionOutage;
use App\Connections\Registry\ConnectionRegistry;
use App\Core\Database\MainDatabase;
use App\Core\Database\Schema\RuntimeSchema;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Http\TransferFailure;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Progress\WorkProgressListener;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\RowCast;
use App\Library\Paths\TitlePathResolver;
use App\Library\RecentChanges\ChangeScanQueue;
use App\Library\RecentChanges\ConnectionChange;
use App\Library\RecentChanges\ConnectionChangeCursor;
use App\Library\RecentChanges\ConnectionChangeCursorRepository;
use App\Library\RecentChanges\ConnectionChangeFeed;
use App\Library\RecentChanges\ConnectionChangeFeeds;
use App\Library\RecentChanges\ConnectionChangePage;
use App\Library\RecentChanges\ConnectionChangeQuery;
use App\Library\RecentChanges\FeedConnections;
use App\Library\RecentChanges\RecentChangesOutcome;
use App\Library\RecentChanges\RecentChangesSync;
use App\Library\RecentChanges\RecentChangeTargetRepository;
use App\Library\RecentChanges\SavedLibraries;
use App\Library\Scanner\ScanFence;
use App\MediaManager\MediaManagerOwedReads;
use App\MediaManager\MediaManagerScanSync;
use App\MediaManager\MediaManagerScanSyncs;
use App\MediaManager\MediaManagerSyncStats;
use App\MediaServer\MediaServerService;
use App\MediaServer\Support\MediaServerSyncStats;
use App\MediaServer\Sync\MediaServerSync;
use App\MediaServer\Sync\MediaServerSyncRequest;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Tests\Support\Clock\SettableMonotonicClock;
use Tests\Support\Clock\UnbrokenTimes;
use Tests\Support\Connections\ConnectionReaches;

/**
 * Get Recent Changes from Managers and Servers reads each connection from its cursor, reads the titles the library holds
 * again, queues a scan of the folders it has not walked, and writes nothing when nothing changed.
 */
#[AllowMockObjectsWithoutExpectations]
final class RecentChangesSyncTest extends TestCase
{
    use \Tests\Support\Temp\CreatesTemporaryDirectories;

    private const int NOW = 1_795_245_518;

    private SqliteConnection $db;
    /** @var list<ConnectionChangeQuery> the queries the feed received */
    private array $queries = [];
    /** @var list<Result<ConnectionChangePage>> the answers the feed gives, in order */
    private array $answers = [];
    /** @var ?\Closure(ConnectionChangeQuery): void runs as the feed takes each query, before it answers */
    private ?\Closure $onQuery = null;

    /** Called after each read of a stored cursor, before what read it acts on it. */
    private ?\Closure $onCursorRead = null;

    /** The files of a test that runs a second connection beside the sync's own. */
    private ?string $files = null;
    private SettableMonotonicClock $clock;

    /** @var array<string, string> why each connection, by config key, is paused */
    private array $paused = [];

    /** @var array<string, ConnectionOutage> the connections the connection monitor holds unavailable, by id */
    private array $outages = [];

    /** The scan's run watch the sync reports to, or null outside a scan. */
    private ?\App\Connections\Registry\ConnectionRunWatch $runWatch = null;
    private MediaManagerScanSync&MockObject $sonarr;
    private MediaManagerOwedReads&MockObject $owedReads;
    private MediaServerSync&MockObject $mediaServers;
    private \App\MediaServer\Sync\MediaServerOwedReadRunner&MockObject $serverWaits;
    private ChangeScanQueue&MockObject $scanQueue;
    /** @var list<Connection> */
    private array $connections;
    /** @var list<string> the library paths Tabularr reads */
    private array $libraryPaths = [];
    /** @var list<string> the verbose lines the sync logged */
    private array $verbose = [];

    protected function setUp(): void
    {
        $this->db = new SqliteConnection(':memory:');
        $this->clock = new SettableMonotonicClock(0.0);
        $this->db->exec("ATTACH DATABASE ':memory:' AS runtime");
        $this->createTables();

        $this->sonarr = $this->createMock(MediaManagerScanSync::class);
        $this->owedReads = $this->createMock(MediaManagerOwedReads::class);
        $this->owedReads->method('due')->willReturn([]);
        $this->mediaServers = $this->createMock(MediaServerSync::class);
        $this->serverWaits = $this->createMock(\App\MediaServer\Sync\MediaServerOwedReadRunner::class);
        $this->scanQueue = $this->createMock(ChangeScanQueue::class);
        $this->scanQueue->method('foldersToScan')->willReturnArgument(0);
        $this->connections = [self::connection('sonarr_main', 'sonarr')];
    }

    private function createTables(): void
    {
        foreach ([...RuntimeSchema::connectionChangeCursorStatements(), ...\App\Core\Database\Schema\CurrentSchema::owedWorkStatements()] as $statement) {
            $this->db->exec($statement);
        }
        $this->db->exec('CREATE TABLE media_titles (id INTEGER PRIMARY KEY, title_path TEXT NOT NULL)');
        $this->db->exec('CREATE TABLE media_files (id INTEGER PRIMARY KEY, file_path TEXT NOT NULL, deleted_at TEXT)');
        $this->db->exec("INSERT INTO media_titles VALUES (1, '/lib/Held Show')");
        $this->db->exec("INSERT INTO media_files VALUES (1, '/lib/Held Show/S01E01.mkv', NULL), (2, '/lib/Held Show/S01E02.mkv', NULL),
            (3, '/lib/Held Show/Old.mkv', '2026-11-20 00:00:00')");
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    /** A connection with a feed and no key is told apart from one that is off or has no feed. */
    public function testTheKeylessConnectionsWithAFeedAreListedApart(): void
    {
        $keyless = new Connection('jellyfin_main', 'Jellyfin', 'jellyfin', true, '127.0.0.1', 8096, false, '', '', '');
        $noFeed = new Connection('bazarr_main', 'Bazarr', 'bazarr', true, '127.0.0.1', 6767, false, '', '', '');
        $this->connections = [self::connection('plex_main', 'plex'), $keyless, $noFeed];
        $registry = self::createStub(ConnectionRegistry::class);
        $registry->method('getEnabledConnections')->willReturn($this->connections);
        $feed = self::createStub(ConnectionChangeFeed::class);
        $feeds = new FeedConnections($registry, new ConnectionChangeFeeds(['sonarr' => $feed, 'plex' => $feed, 'jellyfin' => $feed]));

        self::assertSame([$this->connections[0]], $feeds->usable());
        self::assertSame([$keyless], $feeds->keyless());
    }

    /**
     * A first read asks nothing and starts the cursor an hour before this machine's clock, so
     * the next read reaches a change a server whose clock runs up to an hour behind stamped.
     */
    public function testAFirstReadStartsTheCursorAnHourBackAndAsksNothing(): void
    {
        $this->connections = [self::connection('plex_main', 'plex')];
        $outcome = $this->sync()->run(self::NOW);

        self::assertCount(0, $this->queries);
        self::assertSame(1, $outcome->connections);
        self::assertSame([['plex_main', self::NOW - 3600, '[]']], $this->cursorRows());
        self::assertFalse($outcome->didWork());

        $behind = self::NOW - 1800;
        $this->answers[] = Result::successWithObject(new ConnectionChangePage([new ConnectionChange('9:' . $behind, $behind, ['/lib/Held Show/S01E01.mkv'])]));
        $this->sync()->run(self::NOW + 60);

        self::assertSame(self::NOW - 3600 - SettingsRegistry::RECENT_CHANGES_OVERLAP_SECONDS, $this->queries[0]->since);
        self::assertSame($behind, $this->cursorRows()[0][1], 'the change the server stamped half an hour behind the app is taken in');
    }

    public function testAQuietConnectionIsAskedOnceFromItsCursorAndWritesNothing(): void
    {
        $this->storeCursor(self::NOW - 900, ['41']);
        $this->answers[] = Result::successWithObject(new ConnectionChangePage([new ConnectionChange('41', self::NOW - 950, ['/lib/Held Show/S01E01.mkv'])]));
        $this->sonarr->expects(self::never())->method('syncChangedTitles');
        $this->scanQueue->expects(self::never())->method('queue');

        $outcome = $this->sync()->run(self::NOW);

        self::assertCount(1, $this->queries);
        self::assertSame(self::NOW - 900 - SettingsRegistry::RECENT_CHANGES_OVERLAP_SECONDS, $this->queries[0]->since);
        self::assertSame([['sonarr_main', self::NOW - 900, '["41"]']], $this->cursorRows());
        self::assertSame('2026-11-20 00:00:00', $this->db->querySingle('SELECT read_at FROM runtime.connection_change_cursors'), 'the row is not rewritten');
        self::assertSame('', $outcome->sentence());
        self::assertSame('1 connection checked; no changes needed.', \App\Tasks\System\RecentChangesSyncSystemTask::countOf($outcome)?->sentence());
    }

    public function testAnImportOfAFileTheLibraryHasNotWalkedQueuesAScanOfItsTitleFolder(): void
    {
        $this->storeCursor(self::NOW - 900, []);
        $this->answers[] = Result::successWithObject(new ConnectionChangePage([
            new ConnectionChange('42', self::NOW - 60, ['/lib/New Show/S01E01.mkv']),
            new ConnectionChange('43', self::NOW - 30, ['/lib/Held Show/S01E03.mkv']),
            new ConnectionChange('44', self::NOW - 20),
        ]));
        $this->scanQueue->expects(self::once())->method('queue')->with(['/lib/New Show', '/lib/Held Show'])->willReturn(Result::successWithInt(77));
        $this->sonarr->expects(self::never())->method('syncChangedTitles');

        $outcome = $this->sync()->run(self::NOW);

        self::assertSame(2, $outcome->scannedFolders);
        self::assertSame(77, $outcome->scanJobId);
        self::assertSame([['sonarr_main', self::NOW - 20, '["42","43","44"]']], $this->cursorRows());
        self::assertSame('Found 3 changes, so Tabularr looked again at 0 titles and queued 2 folders for a scan.', $outcome->sentence());
        self::assertSame('1 connection checked.', \App\Tasks\System\RecentChangesSyncSystemTask::countOf($outcome)?->sentence());
    }

    /** A change to a file the library holds reads its title again, owing it one more read first. */
    public function testAChangeToAHeldFileReadsItsTitleAgainFromTheMediaManager(): void
    {
        $this->storeCursor(self::NOW - 900, []);
        $this->answers[] = Result::successWithObject(new ConnectionChangePage([new ConnectionChange('50', self::NOW - 60, ['/lib/Held Show/S01E02.mkv'], ['/lib/Held Show/Old.mkv'])]));
        $this->owedReads->expects(self::once())->method('reopen')->with(['/lib/Held Show']);
        $this->sonarr->expects(self::once())->method('syncChangedTitles')->with('sonarr', ['/lib/Held Show'])->willReturn(new MediaManagerSyncStats());
        $this->scanQueue->expects(self::never())->method('queue');

        $outcome = $this->sync()->run(self::NOW);

        self::assertSame(1, $outcome->titlesRead);
        self::assertSame(self::NOW - 60, $this->cursorRows()[0][1]);
    }

    /**
     * A folder of a library whose first scan has not started is left for that scan, so it is
     * not queued and not counted, and the connection's cursor moves on past it.
     */
    public function testAFolderOfALibraryWhoseFirstScanHasNotStartedIsNotQueued(): void
    {
        $this->storeCursor(self::NOW - 900, []);
        $this->answers[] = Result::successWithObject(new ConnectionChangePage([
            new ConnectionChange('42', self::NOW - 60, ['/lib/New Show/S01E01.mkv']),
            new ConnectionChange('43', self::NOW - 30, ['/lib/Held Show/S01E03.mkv']),
        ]));
        $this->scanQueue = $this->createMock(ChangeScanQueue::class);
        $this->scanQueue->method('foldersToScan')->willReturnCallback(
            static fn(array $folders): array => array_values(array_filter($folders, static fn(mixed $folder): bool => $folder !== '/lib/New Show')),
        );
        $this->scanQueue->expects(self::once())->method('queue')->with(['/lib/Held Show'])->willReturn(Result::successWithInt(79));

        $outcome = $this->sync()->run(self::NOW);

        self::assertSame(1, $outcome->scannedFolders);
        self::assertSame([['sonarr_main', self::NOW - 30, '["42","43"]']], $this->cursorRows());

        $this->answers[] = Result::successWithObject(new ConnectionChangePage([new ConnectionChange('44', self::NOW - 10, ['/lib/New Show/S01E02.mkv'])]));
        $this->scanQueue = $this->createMock(ChangeScanQueue::class);
        $this->scanQueue->method('foldersToScan')->willReturn([]);
        $this->scanQueue->expects(self::never())->method('queue');

        self::assertSame(0, $this->sync()->run(self::NOW + 60)->scannedFolders);
    }

    public function testADeletedFileTheLibraryStillHoldsQueuesAScan(): void
    {
        $this->storeCursor(self::NOW - 900, []);
        $this->answers[] = Result::successWithObject(new ConnectionChangePage([new ConnectionChange('51', self::NOW - 60, [], ['/lib/Held Show/S01E01.mkv'])]));
        $this->scanQueue->expects(self::once())->method('queue')->with(['/lib/Held Show'])->willReturn(Result::successWithInt(78));

        self::assertSame(1, $this->sync()->run(self::NOW)->scannedFolders);
    }

    public function testAMediaServerChangeReadsTheTitleFromThatConnectionAlone(): void
    {
        $this->connections = [self::connection('plex_main', 'plex')];
        $this->storeCursor(self::NOW - 900, [], 'plex_main');
        $this->answers[] = Result::successWithObject(new ConnectionChangePage([new ConnectionChange('9:' . (self::NOW - 60), self::NOW - 60, ['/lib/Held Show/S01E01.mkv'])], null, ['section:2' => '1:2']));
        $this->mediaServers->expects(self::once())->method('syncScopedForPaths')->with(
            MediaServerService::from('plex'),
            [],
            self::callback(static fn(MediaServerSyncRequest $request): bool => $request->pendingTitlePaths === ['plex_main' => ['/lib/Held Show']]
                && !$request->sweep && !$request->respectWatermark && !$request->fullWalk),
        )->willReturn([]);

        $this->sync()->run(self::NOW);

        self::assertSame('{"section:2":"1:2"}', $this->db->querySingle('SELECT state_json FROM runtime.connection_change_cursors'));
    }

    /**
     * Jellyfin and Emby stamp a library with its newest item, which an edit of an item that is
     * already there leaves as it was, so a read that heeded that stamp would pass over the very
     * titles the server just reported changed. Guest 602 measured it on Emby 4.9.5: 51 changed
     * overviews were read as one probe of the library and nothing more.
     */
    public function testAChangedTitleIsReadEvenWhenItsLibrarysNewestItemIsUnchanged(): void
    {
        $this->connections = [self::connection('jf_main', 'jellyfin')];
        $this->storeCursor(self::NOW - 900, [], 'jf_main');
        $this->answers[] = Result::successWithObject(new ConnectionChangePage([new ConnectionChange('a1:etag2', null, ['/lib/Held Show/S01E01.mkv'])], self::NOW - 30, []));
        $requests = [];
        $this->mediaServers->expects(self::once())->method('syncScopedForPaths')->willReturnCallback(static function (MediaServerService $service, array $paths, MediaServerSyncRequest $request) use (&$requests): array {
            $requests[] = $request;

            return [];
        });

        $this->sync()->run(self::NOW);

        self::assertCount(1, $requests);
        self::assertSame(['jf_main' => ['/lib/Held Show']], $requests[0]->pendingTitlePaths);
        self::assertFalse($requests[0]->respectWatermark, 'the library stamp keeps the newest item, which an edit does not move, so heeding it skips the changed title');
    }

    /**
     * The task's read of the titles a server's changes name carries the id each change gave, as a
     * scan's read does, so a title the server names otherwise than its folder, which a search by
     * name cannot find, is fetched by that id. Lab guest 633 showed it on 2026-11-30: a new movie
     * that Jellyfin, Emby, and Plex each named otherwise kept no row on any of them after the run
     * one minute after the scan, which searched for it by name and found nothing.
     */
    public function testAMediaServerChangeHandsItsTitlesIdToTheRead(): void
    {
        $this->connections = [self::connection('jf_main', 'jellyfin')];
        $this->storeCursor(self::NOW - 900, [], 'jf_main');
        $this->answers[] = Result::successWithObject(new ConnectionChangePage([
            new ConnectionChange('a1:etag2', null, ['/lib/Held Show/S01E01.mkv'], titleItemId: 'series-9'),
        ], self::NOW - 30, []));
        $requests = [];
        $this->mediaServers->expects(self::once())->method('syncScopedForPaths')->willReturnCallback(static function (MediaServerService $service, array $paths, MediaServerSyncRequest $request) use (&$requests): array {
            $requests[] = $request;

            return [];
        });

        $this->sync()->run(self::NOW);

        self::assertSame(['jf_main'], array_keys($requests[0]->feedTitles), 'the change gave an id, so the read carries it');
        self::assertSame(['/lib/Held Show'], $requests[0]->feedTitles['jf_main']->titlePaths);
        self::assertSame(['/lib/Held Show' => ['series-9']], $requests[0]->feedTitles['jf_main']->itemIds);
        self::assertSame(['jf_main' => ['/lib/Held Show']], $requests[0]->pendingTitlePaths, 'the titles still join the scope as they did');
    }

    /**
     * A media server's read of titles carries a cover only for a part that took every change up
     * to the present, which leaves out of the walk's checks a new file whose title the feed did
     * not name. A part that stopped short, as a part that named its limit of titles does, carries
     * none, so the checks stay whole.
     */
    public function testOnlyAPartReadUpToThePresentHandsTheWalkACover(): void
    {
        $this->connections = [self::connection('jf_main', 'jellyfin')];
        $this->storeCursor(self::NOW - 900, [], 'jf_main');
        $part = ['user' => 'u', 'server' => 's', 'resume_start' => '500', 'resume_through' => (string) (self::NOW - 30)];
        $this->answers[] = Result::successWithObject(new ConnectionChangePage([new ConnectionChange('a:e', null, ['/lib/Held Show/S01E01.mkv'])], null, $part, false));
        $this->answers[] = Result::successWithObject(new ConnectionChangePage([new ConnectionChange('b:e', self::NOW - 60, ['/lib/Held Show/S01E02.mkv'])], self::NOW - 30, []));
        $covers = [];
        $this->mediaServers->expects(self::exactly(2))->method('syncScopedForPaths')->willReturnCallback(static function (MediaServerService $service, array $paths, MediaServerSyncRequest $request) use (&$covers): array {
            $covers[] = $request->walkCovers;

            return [];
        });

        $this->sync()->run(self::NOW);

        self::assertSame([], $covers[0], 'The first part stopped short of the present.');
        self::assertSame(['jf_main'], array_keys($covers[1]));
        self::assertTrue($covers[1]['jf_main']->counts('/lib/Held Show/S01E03.mkv'), 'The feed named the title.');
        self::assertFalse($covers[1]['jf_main']->counts('/lib/New Show/S01E01.mkv'), 'The feed did not name the title.');
    }

    /** Another server at the address stamps its changes by its own clock, and its keys are its own. */
    public function testACursorOfAnotherServerAtTheAddressStartsOverAnHourBack(): void
    {
        $this->connections = [self::connection('plex_main', 'plex')];
        $this->storeCursor(self::NOW + 86_400, ['9:1'], 'plex_main');
        $this->db->exec("UPDATE runtime.connection_change_cursors SET state_json = '{\"server\":\"first\",\"section:2\":\"1:2\"}'");
        $this->answers[] = Result::successWithObject(new ConnectionChangePage([new ConnectionChange('9:1', self::NOW + 86_000, ['/lib/Held Show/S01E01.mkv'])], null, ['server' => 'second', 'section:2' => '1:2']));
        $this->mediaServers->expects(self::never())->method('syncScopedForPaths');

        $this->sync()->run(self::NOW);

        self::assertSame([['plex_main', self::NOW - SettingsRegistry::RECENT_CHANGES_FIRST_READ_LOOKBACK_SECONDS, '[]']], $this->cursorRows());
        self::assertSame('{"server":"second"}', $this->db->querySingle('SELECT state_json FROM runtime.connection_change_cursors'));
    }

    /**
     * A media server that answers as another server than its data came from is not read, its
     * cursor stays, and the closing sentence names it as paused. A media manager beside it reads.
     */
    public function testAPausedMediaServerIsNotReadAndKeepsItsCursor(): void
    {
        $this->connections = [self::connection('plex_main', 'plex')];
        $this->storeCursor(self::NOW - 900, [], 'plex_main');
        $this->paused = ['plex_main' => 'paused'];
        $this->answers[] = Result::successWithObject(new ConnectionChangePage([new ConnectionChange('9:1', self::NOW - 60, ['/lib/Held Show/S01E01.mkv'])]));
        $this->mediaServers->expects(self::never())->method('syncScopedForPaths');

        $outcome = $this->sync()->run(self::NOW);

        self::assertCount(1, $this->answers);
        self::assertSame(['plex_main'], array_column($this->cursorRows(), 0));
        self::assertSame(self::NOW - 900, $this->cursorRows()[0][1]);
        self::assertSame(['Plex'], $outcome->paused);
        self::assertStringContainsString('Paused until you clear or keep', $outcome->sentence());
    }

    /** A media server read that fails a page owes nothing, so the change is read again next run. */
    public function testAMediaServerReadThatFailedAPageKeepsTheCursor(): void
    {
        $this->connections = [self::connection('plex_main', 'plex'), self::connection('jellyfin_main', 'jellyfin')];
        $this->storeCursor(self::NOW - 900, [], 'plex_main');
        $this->storeCursor(self::NOW - 900, [], 'jellyfin_main');
        $change = new ConnectionChangePage([new ConnectionChange('9:' . (self::NOW - 60), self::NOW - 60, ['/lib/Held Show/S01E01.mkv'])]);
        $this->answers[] = Result::successWithObject($change);
        $this->answers[] = Result::successWithObject($change);
        $failed = new MediaServerSyncStats();
        $failed->incrementPagesFailed();
        $this->mediaServers->method('syncScopedForPaths')->willReturnCallback(
            static fn(MediaServerService $service): array => $service->value === 'plex' ? ['plex_main' => $failed] : ['jellyfin_main' => new MediaServerSyncStats()],
        );

        $outcome = $this->sync()->run(self::NOW);

        self::assertSame([['jellyfin_main', self::NOW - 60, '["9:' . (self::NOW - 60) . '"]'], ['plex_main', self::NOW - 900, '[]']], $this->cursorRows());
        self::assertSame(['Plex'], array_keys($outcome->failed));
        self::assertSame(1, $outcome->titlesRead, 'only the read that finished counts');
        self::assertStringContainsString('Plex did not answer 1 of the requests for the 1 title its recent changes name, so the next run reads those changes again.', $outcome->sentence());
    }

    /**
     * A run whose read of the changed titles fails a page keeps the cursor, but the first run that
     * reads the changes queues a scan of the folder they name at once and records the changes in
     * the cursor, so the runs after it, which read the same changes again, queue nothing, and the
     * run that reads the titles moves the cursor past them.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('mediaServerTypes')]
    public function testRunsWhoseTitleReadFailsQueueTheFolderOnceAtTheFirstRun(string $type): void
    {
        $key = $type . '_main';
        $this->connections = [self::connection($key, $type)];
        $this->storeCursor(self::NOW - 900, [], $key);
        $changes = [
            new ConnectionChange('a:e', self::NOW - 60, ['/lib/Held Show/S01E01.mkv']),
            new ConnectionChange('b:e', self::NOW - 40, ['/lib/New Film/Film.mkv']),
        ];
        $queued = [];
        $this->scanQueue->method('queue')->willReturnCallback(static function (array $folders) use (&$queued): Result {
            $queued[] = $folders;

            return Result::successWithInt(70);
        });
        $answers = 0;
        $this->mediaServers->method('syncScopedForPaths')->willReturnCallback(static function () use (&$answers, $key): array {
            $stats = new MediaServerSyncStats();
            if (++$answers <= 2) {
                $stats->incrementPagesFailed();
            }

            return [$key => $stats];
        });

        for ($run = 0; $run < 4; $run++) {
            $this->answers[] = Result::successWithObject(new ConnectionChangePage($changes, self::NOW - 40, ['user' => 'u']));
            $this->sync()->run(self::NOW);
            self::assertSame([['/lib/New Film']], $queued, sprintf('run %d: the first run queues the folder, and the runs after it read its change as queued', $run + 1));
        }

        self::assertSame([[$key, self::NOW - 40, '["a:e","b:e"]']], $this->cursorRows());
    }

    public function testACursorWaitsWhenTheScanItAskedForCouldNotBeQueued(): void
    {
        $this->storeCursor(self::NOW - 900, []);
        $this->answers[] = Result::successWithObject(new ConnectionChangePage([new ConnectionChange('42', self::NOW - 60, ['/lib/New Show/S01E01.mkv'])]));
        $this->scanQueue->method('queue')->willReturn(Result::databaseFailure('locked'));

        $this->sync()->run(self::NOW);

        self::assertSame([['sonarr_main', self::NOW - 900, '[]']], $this->cursorRows());
    }

    public function testAConnectionThatDoesNotAnswerKeepsItsCursorAndIsNamed(): void
    {
        $this->storeCursor(self::NOW - 900, []);
        $this->answers[] = Result::commandFailure('Could not read the history of Sonarr.');

        $outcome = $this->sync()->run(self::NOW);

        self::assertSame(['Sonarr'], $outcome->notRead->names());
        self::assertSame([['sonarr_main', self::NOW - 900, '[]']], $this->cursorRows());
        self::assertSame(
            'Sonarr could not be read, so the next run asks it again. The request to Sonarr at 127.0.0.1:8989 failed. No connection was read.',
            $outcome->sentence(),
        );
        self::assertSame([], $this->owedChangeReads(), 'A failure of no known kind is not taken for a connection that does not answer.');
        self::assertTrue($outcome->hasErrors());
    }

    /**
     * Two connections that do not answer are named together first, with why, and once, rather
     * than one paragraph each that the Tasks row cuts before it names the second.
     */
    public function testConnectionsThatDoNotAnswerAreNamedTogetherFirst(): void
    {
        $this->connections = [
            new Connection('sonarr_main', 'Sonarr', 'sonarr', true, '127.0.0.1', 8989, false, '', 'key-for-a-test', ''),
            new Connection('jellyfin_main', 'Jellyfin', 'jellyfin', true, '127.0.0.1', 8096, false, '', 'key-for-a-test', ''),
        ];
        $this->storeCursor(self::NOW - 900, []);
        $this->storeCursor(self::NOW - 900, [], 'jellyfin_main');
        $this->answers[] = Result::commandFailure('Could not read the history of Sonarr.')->withFailureReason(ConnectionFailure::Refused);
        $this->answers[] = Result::runtimeFailure('Empty response from http://127.0.0.1:8096/Items.')->withFailureReason(ConnectionFailure::Refused);

        $outcome = $this->sync()->run(self::NOW);

        self::assertSame(
            'Sonarr and Jellyfin did not answer, so Tabularr reads them again once they answer. '
            . 'Nothing is accepting connections at 127.0.0.1:8989 or 127.0.0.1:8096. No connection was read.',
            $outcome->sentence(),
        );
        self::assertTrue($outcome->hasErrors());
    }

    /** A connection the connection monitor holds unavailable is not asked, and the sentence says since when and why. */
    public function testAConnectionTheMonitorHoldsUnavailableIsNotAsked(): void
    {
        $this->storeCursor(self::NOW - 900, []);
        $this->outages = ['sonarr_main' => new ConnectionOutage('2026-12-09 15:14:00', 'Sonarr did not answer at 127.0.0.1:8989; nothing is accepting connections there.')];

        $outcome = $this->sync()->run(self::NOW);

        self::assertCount(0, $this->queries, 'no request is sent to a connection held unavailable');
        self::assertSame(['sonarr_main'], $this->owedChangeReads(), 'A run reads it once the monitor sees it answer again.');
        self::assertSame(
            UnbrokenTimes::in('Sonarr was left out, so Tabularr reads it again once it answers, because it has been unavailable since 2026-12-09 15:14:00. ')
            . 'Sonarr did not answer at 127.0.0.1:8989; nothing is accepting connections there. No connection was read.',
            $outcome->sentence(),
        );
        self::assertTrue($outcome->hasErrors());
    }

    /**
     * A media manager answers only everything since a moment, so a history that took longer than
     * its limit to arrive takes as long on every later run. The first such read keeps the cursor,
     * and the second in a row moves it to an hour before the run, as a first read places it, and
     * the closing line says the earlier changes are left to the next library scan.
     */
    public function testAHistoryThatRunsOutOfTimeTwiceInARowMovesTheCursorAndSaysSo(): void
    {
        $this->storeCursor(self::NOW - 900, ['41']);
        $this->answers[] = self::timedOut();
        $this->answers[] = self::timedOut();

        $first = $this->sync()->run(self::NOW);

        self::assertSame(['Sonarr'], array_keys($first->failed));
        self::assertSame([['sonarr_main', self::NOW - 900, '["41"]']], $this->cursorRows());
        self::assertStringContainsString('The recent changes of Sonarr took longer than 10 minutes to arrive, so the next run asks for them again', $first->sentence());

        $second = $this->sync()->run(self::NOW + 3600);

        self::assertSame(self::NOW - 900 - SettingsRegistry::RECENT_CHANGES_OVERLAP_SECONDS, $this->queries[1]->since, 'the second run asked again from the same place');
        self::assertSame([], $this->queries[1]->state, 'the count of timed-out reads is never handed to the adapter');
        self::assertSame([['sonarr_main', self::NOW, '[]']], $this->cursorRows());
        self::assertSame('{}', $this->cursorState());
        self::assertSame(
            'No connection was read. The recent changes of Sonarr took longer than 10 minutes to arrive in 2 runs in a row, so Tabularr now reads its changes from an hour ago on, and the earlier changes are left to the next library scan.',
            $second->sentence(),
        );

        $this->answers[] = Result::successWithObject(new ConnectionChangePage([]));
        $this->sync()->run(self::NOW + 3700);

        self::assertSame(self::NOW - SettingsRegistry::RECENT_CHANGES_OVERLAP_SECONDS, $this->queries[2]->since, 'the third run reads from an hour before the second');
    }

    /** A read that arrives in time, or that fails another way, between two that ran out of time ends the row. */
    public function testAReadBetweenTwoTimedOutReadsEndsTheRow(): void
    {
        foreach ([Result::successWithObject(new ConnectionChangePage([])), Result::commandFailure('Could not read the history of Sonarr.')] as $between) {
            $this->db->exec('DELETE FROM runtime.connection_change_cursors');
            $this->storeCursor(self::NOW - 900, []);
            $this->answers = [self::timedOut(), $between, self::timedOut()];

            $this->sync()->run(self::NOW);
            self::assertSame('{"tabularr_timed_out_reads":"1"}', $this->cursorState());
            $this->sync()->run(self::NOW + 600);
            self::assertSame('{}', $this->cursorState(), 'the read between takes the count out');
            $outcome = $this->sync()->run(self::NOW + 1200);

            self::assertSame([['sonarr_main', self::NOW - 900, '[]']], $this->cursorRows(), 'the cursor stays, because the two reads that ran out of time were not in a row');
            self::assertStringContainsString('so the next run asks for them again', $outcome->sentence());
        }
    }

    /** @return Result<ConnectionChangePage> */
    private static function timedOut(): Result
    {
        /** @var Result<ConnectionChangePage> $failure */
        $failure = Result::commandFailure('Could not read the history of Sonarr.')->withFailureReason(TransferFailure::TimeLimit);

        return $failure;
    }

    private function cursorState(string $key = 'sonarr_main'): string
    {
        $statement = $this->db->prepare('SELECT state_json FROM runtime.connection_change_cursors WHERE connection_config_key = :key');
        self::assertNotFalse($statement);
        $statement->bindValue(':key', $key, SQLITE3_TEXT);
        $result = $statement->execute();
        self::assertNotFalse($result);
        $row = $result->fetchArray(SQLITE3_NUM);
        $state = is_array($row) ? $row[0] : null;

        return is_string($state) ? $state : '';
    }

    /** The reads an owed title is due run beside the changes, once per usable media manager type. */
    public function testOwedReadsThatAreDueAreRead(): void
    {
        $this->storeCursor(self::NOW - 900, []);
        $this->answers[] = Result::successWithObject(new ConnectionChangePage([]));
        $owedReads = $this->createMock(MediaManagerOwedReads::class);
        $owedReads->method('due')->willReturnOnConsecutiveCalls(['/lib/Held Show'], []);
        $this->owedReads = $owedReads;
        $this->sonarr->expects(self::once())->method('syncOwedTitles')->with('sonarr')->willReturn(new MediaManagerSyncStats());

        $outcome = $this->sync()->run(self::NOW);

        self::assertSame(1, $outcome->owedReads);
        self::assertTrue($outcome->didWork());
    }

    /**
     * On 2026-12-01 a run on a copy of a library whose Sonarr, Radarr, and Lidarr all refused the
     * connection said "Read 9 titles owed a media manager read", although no media manager had
     * answered for one of them. A title whose read is still due after the passes was not read,
     * so it is not counted, and the closing sentence says nothing of it.
     */
    public function testOwedReadsNoMediaManagerAnsweredForAreNotCounted(): void
    {
        $this->storeCursor(self::NOW - 900, []);
        $this->answers[] = Result::successWithObject(new ConnectionChangePage([]));
        $owedReads = $this->createMock(MediaManagerOwedReads::class);
        $owedReads->method('due')->willReturn(['/lib/Held Show', '/lib/Other Show']);
        $this->owedReads = $owedReads;
        $this->sonarr->expects(self::once())->method('syncOwedTitles')->with('sonarr')->willReturn(new MediaManagerSyncStats());

        $outcome = $this->sync()->run(self::NOW);

        self::assertSame(0, $outcome->owedReads);
        self::assertStringNotContainsString('owed', $outcome->sentence());
    }

    /** Of two owed titles, the one a media manager answered for is counted and the other is not. */
    public function testOnlyTheOwedReadsAMediaManagerAnsweredForAreCounted(): void
    {
        $this->storeCursor(self::NOW - 900, []);
        $this->answers[] = Result::successWithObject(new ConnectionChangePage([]));
        $owedReads = $this->createMock(MediaManagerOwedReads::class);
        $owedReads->method('due')->willReturnOnConsecutiveCalls(['/lib/Held Show', '/lib/Other Show'], ['/lib/Other Show']);
        $this->owedReads = $owedReads;
        $this->sonarr->method('syncOwedTitles')->willReturn(new MediaManagerSyncStats());

        $outcome = $this->sync()->run(self::NOW);

        self::assertSame(1, $outcome->owedReads);
        self::assertStringContainsString('Read 1 title owed a media manager read.', $outcome->sentence());
    }

    /**
     * A run reads the titles whose files wait on a library scan of a media server that has scanned
     * that library since, as a Library Scan does, so the server's scans count between two Library
     * Scans, and its closing sentence says how many it read.
     */
    public function testARunReadsTheTitlesWaitingOnAServersLibraryScan(): void
    {
        $this->storeCursor(self::NOW - 900, []);
        $this->answers[] = Result::successWithObject(new ConnectionChangePage([]));
        $this->serverWaits->expects(self::once())->method('runLibraryWaits')->willReturn(2);

        $outcome = $this->sync()->run(self::NOW);

        self::assertSame(2, $outcome->serverWaitsRead);
        self::assertTrue($outcome->didWork());
        self::assertStringContainsString('Read 2 titles again, because a media server that had not listed their files has scanned the library that holds them.', $outcome->sentence());
    }

    /**
     * While a run reads the titles whose files wait on a server's library scan, and the titles
     * whose media manager read is due, its line says so and how far it has come, where it kept
     * the last connection's line, such as "Reading the recent changes of Plex Music, connection 7
     * of 7: 500 changed items read.", for the whole read.
     */
    public function testARunSaysWhichTitlesItReadsAfterTheChanges(): void
    {
        $this->storeCursor(self::NOW - 900, []);
        $this->answers[] = Result::successWithObject(new ConnectionChangePage([]));
        $owedReads = $this->createMock(MediaManagerOwedReads::class);
        $owedReads->method('due')->willReturn(['/lib/Held Show', '/lib/Other Show']);
        $this->owedReads = $owedReads;
        $this->serverWaits->expects(self::once())->method('runLibraryWaits')->willReturnCallback(static function (mixed $changes, ?\Closure $listenerFor): int {
            $listener = $listenerFor?->__invoke('Jellyfin and Emby', 355);
            self::assertInstanceOf(WorkProgressListener::class, $listener);
            $listener->advance(12, 355, 'titles');

            return 355;
        });
        $said = [];

        $this->sync()->run(self::NOW, static fn(): bool => true, static function (string $line) use (&$said): void {
            $said[] = $line;
        });

        self::assertSame([
            'Reading the recent changes of Sonarr, connection 1 of 1.',
            'Reading 2 titles again from Sonarr.',
            'Reading 355 titles again from Jellyfin and Emby.',
            'Reading titles again from Jellyfin and Emby: 12 of 355.',
        ], $said);
    }

    /**
     * A media server that did not answer some of the requests for the titles the run read by
     * themselves after the last connection, such as a 5xx twice, a timeout, or a server that
     * stopped during the reads, makes the run end with errors, and its closing sentence names the
     * server, how many requests it did not answer, and that the next run reads those titles again.
     */
    public function testARunWhoseTitleReadsWereNotAnsweredEndsWithErrors(): void
    {
        $this->storeCursor(self::NOW - 900, []);
        $this->answers[] = Result::successWithObject(new ConnectionChangePage([]));
        $this->serverWaits->expects(self::once())->method('runLibraryWaits')->willReturnCallback(static function (mixed $changes, ?\Closure $listenerFor, ?\Closure $unanswered): int {
            self::assertNotNull($unanswered);
            $unanswered('lab_jellyfin', 'Lab Jellyfin', 10);

            return 0;
        });

        $outcome = $this->sync()->run(self::NOW);

        self::assertTrue($outcome->hasErrors());
        self::assertStringContainsString('Lab Jellyfin did not answer 10 of the requests for the titles it read by themselves, so the next run reads those titles again.', $outcome->sentence());
        self::assertStringNotContainsString('Read 0 titles again', $outcome->sentence());
    }

    /** A run stopped before its end leaves the waiting titles for the next run. */
    public function testAStoppedRunReadsNoTitleWaitingOnALibraryScan(): void
    {
        $this->storeCursor(self::NOW - 900, []);
        $this->serverWaits->expects(self::never())->method('runLibraryWaits');

        $outcome = $this->sync()->run(self::NOW, static fn(): bool => false);

        self::assertTrue($outcome->stopped);
    }

    /**
     * On 2026-11-28 every run on a lab data root with only a Jellyfin connection said "Read
     * 110,000 titles owed a media manager read", although no media manager could read them. With
     * no usable media manager nothing is read, and the closing sentence says nothing of it.
     */
    public function testOwedReadsWithNoMediaManagerToReadThemAreNotCounted(): void
    {
        $this->connections = [self::connection('jellyfin_main', 'jellyfin')];
        $this->storeCursor(self::NOW - 900, [], 'jellyfin_main');
        $this->answers[] = Result::successWithObject(new ConnectionChangePage([]));
        $owedReads = $this->createMock(MediaManagerOwedReads::class);
        $owedReads->method('due')->willReturn(['/lib/Held Show']);
        $this->owedReads = $owedReads;
        $this->sonarr->expects(self::never())->method('syncOwedTitles');

        $outcome = $this->sync()->run(self::NOW);

        self::assertSame(0, $outcome->owedReads);
        self::assertStringNotContainsString('owed', $outcome->sentence());
    }

    /**
     * On 2026-11-27 three runs over seven connections each stood for 14 to 34 minutes on
     * "Worker started" with nothing on the row, until a person or a server stop ended them. A run
     * now says which connection it reads, and it asks whether to go on before each connection
     * and before it reads titles again, so its time limit or Stop ends it between two steps.
     * A connection whose changes were read but not acted on keeps its cursor.
     */
    public function testARunSaysWhatItReadsAndStopsBetweenConnectionsWhenAsked(): void
    {
        $this->connections = [self::connection('sonarr_main', 'sonarr'), self::connection('sonarr_4k', 'sonarr')];
        $this->storeCursor(self::NOW - 900, [], 'sonarr_main');
        $this->storeCursor(self::NOW - 900, [], 'sonarr_4k');
        $this->answers[] = Result::successWithObject(new ConnectionChangePage([new ConnectionChange('7', self::NOW - 60, ['/lib/Held Show/S01E01.mkv'])]));
        $this->sonarr->expects(self::never())->method('syncChangedTitles');
        $said = [];
        $asks = 0;

        $outcome = $this->sync()->run(
            self::NOW,
            static function () use (&$asks): bool {
                return ++$asks < 2;
            },
            static function (string $line) use (&$said): void {
                $said[] = $line;
            },
        );

        self::assertCount(1, $this->queries, 'the second connection is not read');
        self::assertTrue($outcome->stopped);
        self::assertSame(['Reading the recent changes of Sonarr, connection 1 of 2.'], $said);
        self::assertSame([['sonarr_4k', self::NOW - 900, '[]'], ['sonarr_main', self::NOW - 900, '[]']], $this->cursorRows(), 'a change that was read but not acted on is read again');
        self::assertStringEndsWith('It stopped before it finished, so the next run reads again what this one did not finish.', $outcome->sentence());
    }

    /** A run that goes on to the end says each step and stops for nothing. */
    public function testARunThatMayGoOnReadsEveryConnectionAndTheirTitles(): void
    {
        $this->storeCursor(self::NOW - 900, []);
        $this->answers[] = Result::successWithObject(new ConnectionChangePage([new ConnectionChange('7', self::NOW - 60, ['/lib/Held Show/S01E01.mkv'])]));
        $this->sonarr->expects(self::once())->method('syncChangedTitles')->willReturn(new MediaManagerSyncStats());
        $said = [];

        $outcome = $this->sync()->run(self::NOW, static fn(): bool => true, static function (string $line) use (&$said): void {
            $said[] = $line;
        });

        self::assertFalse($outcome->stopped);
        self::assertSame(['Reading the recent changes of Sonarr, connection 1 of 1.', 'Reading 1 title again from Sonarr.'], $said);
    }

    /**
     * On 2026-11-27 a Jellyfin that saved its whole library again held every run until it was
     * stopped. A connection whose read passes its limit keeps the part it read, the run says so
     * and goes on to the next connection, and the next run reads it on from where it stopped.
     */
    public function testAConnectionPastItsReadLimitKeepsItsPartAndTheRunGoesOn(): void
    {
        $this->connections = [self::connection('jellyfin_main', 'jellyfin'), self::connection('sonarr_main', 'sonarr')];
        $this->storeCursor(self::NOW - 900, [], 'jellyfin_main');
        $this->storeCursor(self::NOW - 900, []);
        $part = ['user' => 'u', 'server' => 's', 'resume_start' => '5000', 'resume_through' => (string) (self::NOW - 30)];
        $this->answers[] = Result::successWithObject(new ConnectionChangePage([new ConnectionChange('a:e', null, ['/lib/Held Show/S01E01.mkv'])], null, $part, false));
        $this->answers[] = Result::successWithObject(new ConnectionChangePage([new ConnectionChange('7', self::NOW - 60, ['/lib/Held Show/S01E02.mkv'])]));
        $this->onQuery = function (ConnectionChangeQuery $query): void {
            self::assertSame(SettingsRegistry::RECENT_CHANGES_READ_PART_CHANGES, $query->most);
            if (count($this->queries) === 1) {
                self::assertTrue($query->mayReadMore(0), 'the read may go on inside its limit');
                $this->clock->advance(SettingsRegistry::RECENT_CHANGES_CONNECTION_READ_LIMIT_SECONDS + 1.0);
                self::assertFalse($query->mayReadMore(0), 'the read stops once its limit passed');
            }
        };
        $this->mediaServers->expects(self::once())->method('syncScopedForPaths')->willReturn([]);
        $this->sonarr->expects(self::once())->method('syncChangedTitles')->willReturn(new MediaManagerSyncStats());
        $said = [];

        $outcome = $this->sync()->run(self::NOW, static fn(): bool => true, static function (string $line) use (&$said): void {
            $said[] = $line;
        });

        self::assertCount(2, $this->queries, 'the second connection is read after the first passed its limit');
        self::assertSame(['Jellyfin'], array_keys($outcome->partial));
        self::assertSame([['jellyfin_main', self::NOW - 900, '[]'], ['sonarr_main', self::NOW - 60, '["7"]']], $this->cursorRows(), 'a part keeps the moment');
        self::assertSame(self::storedPart($part), $this->db->querySingle("SELECT state_json FROM runtime.connection_change_cursors WHERE connection_config_key = 'jellyfin_main'"), 'and saves the place');
        self::assertContains('Stopped reading Jellyfin after 10 minutes 1 second, past its limit of 10 minutes, and the next run goes on from there.', $said);
        self::assertContains('Reading the recent changes of Sonarr, connection 2 of 2.', $said);
        self::assertStringContainsString('Tabularr read Jellyfin for 10 minutes 1 second, past its limit of 10 minutes for one run, so it went on to the next connection, and the next run goes on from where this one stopped.', $outcome->sentence());
    }

    /**
     * On 2026-11-28 a part of 5,000 Jellyfin changes named about 4,100 series, more than the
     * 2,000 titles a media server reads by id, so the titles were read by walking four whole
     * libraries for 38 minutes. A media server's part ends once its changes name 1,000 titles,
     * counted through the libraries as the run sorts them, while a media manager's part counts
     * only its changes.
     */
    public function testAMediaServerPartEndsOnceItsChangesNameAThousandTitles(): void
    {
        $this->connections = [self::connection('jellyfin_main', 'jellyfin'), self::connection('sonarr_main', 'sonarr')];
        $this->storeCursor(self::NOW - 900, [], 'jellyfin_main');
        $this->storeCursor(self::NOW - 900, []);
        $named = static function (int $from, int $to): array {
            $changes = [];
            for ($i = $from; $i < $to; $i++) {
                $changes[] = new ConnectionChange('e' . $i, null, ['/lib/Show ' . $i . '/S01E01.mkv', '/lib/Show ' . $i . '/S01E02.mkv']);
            }

            return $changes;
        };
        $limits = [];
        $this->onQuery = static function (ConnectionChangeQuery $query) use (&$limits, $named): void {
            if ($query->titles === null) {
                $limits[] = 'none';

                return;
            }
            $query->took($named(0, 999));
            $query->took([new ConnectionChange('outside', null, ['/elsewhere/Movie/Movie.mkv'])]);
            $before = $query->mayReadMore(999);
            $query->took($named(999, 1000));
            $limits[] = [$query->titles->most, $before, $query->mayReadMore(1000)];
        };

        $this->sync()->run(self::NOW);

        self::assertSame([[SettingsRegistry::RECENT_CHANGES_READ_PART_TITLES, true, false], 'none'], $limits);
        self::assertSame(1000, SettingsRegistry::RECENT_CHANGES_READ_PART_TITLES);
        self::assertLessThan(SettingsRegistry::MEDIASERVER_MAX_TARGETED_ITEMS, SettingsRegistry::RECENT_CHANGES_READ_PART_TITLES + SettingsRegistry::RECENT_CHANGES_PAGE_SIZE, 'a part that stops one page late still reads its titles by id');
    }

    /**
     * A part names up to about 1,500 titles, which a slow server takes longer than the limit of
     * 10 minutes for one connection to read again, and a part whose titles a limit stops is read
     * again from its first title by the next run, so the same part would never finish. The read
     * of titles of a run's first part therefore asks only the run's own limit and Stop, so it
     * finishes, its cursor is saved, and the connection's limit ends the read after it, so the
     * run goes on to the next connection and the next run goes on from the second part.
     */
    public function testTheFirstPartOfARunReadsItsTitlesPastTheConnectionsLimit(): void
    {
        $this->connections = [self::connection('jellyfin_main', 'jellyfin'), self::connection('sonarr_main', 'sonarr')];
        $this->storeCursor(self::NOW - 900, [], 'jellyfin_main');
        $this->storeCursor(self::NOW - 900, []);
        $part = ['user' => 'u', 'server' => 's', 'resume_start' => '500', 'resume_through' => (string) (self::NOW - 30)];
        $this->answers[] = Result::successWithObject(new ConnectionChangePage([new ConnectionChange('a:e', null, ['/lib/Held Show/S01E01.mkv'])], null, $part, false));
        $this->answers[] = Result::successWithObject(new ConnectionChangePage([new ConnectionChange('7', self::NOW - 60, ['/lib/Held Show/S01E02.mkv'])]));
        $asked = [];
        $this->mediaServers->expects(self::once())->method('syncScopedForPaths')->willReturnCallback(function (MediaServerService $service, array $paths, MediaServerSyncRequest $request) use (&$asked): array {
            self::assertNotNull($request->mayGoOn, 'the read of titles is handed the run\'s own limit');
            $asked[] = ($request->mayGoOn)();
            $this->clock->advance(SettingsRegistry::RECENT_CHANGES_CONNECTION_READ_LIMIT_SECONDS + 125.0);
            $asked[] = ($request->mayGoOn)();

            return ['jellyfin_main' => new MediaServerSyncStats()];
        });
        $this->sonarr->expects(self::once())->method('syncChangedTitles')->willReturn(new MediaManagerSyncStats());

        $outcome = $this->sync()->run(self::NOW, static fn(): bool => true);

        self::assertSame([true, true], $asked, 'the connection\'s limit does not stop the first part\'s read of titles');
        self::assertSame([['jellyfin_main', self::NOW - 900, '[]'], ['sonarr_main', self::NOW - 60, '["7"]']], $this->cursorRows(), 'the part keeps the moment and the next connection is read');
        self::assertSame(self::storedPart($part), $this->db->querySingle("SELECT state_json FROM runtime.connection_change_cursors WHERE connection_config_key = 'jellyfin_main'"), 'the place after the first part is saved');
        self::assertSame(['Jellyfin'], array_keys($outcome->partial));
        self::assertSame(2, $outcome->changes, 'the first part counts, because its titles were read, and so does the change of Sonarr');
        self::assertFalse($outcome->stopped, 'the run itself was not stopped');
        self::assertStringContainsString('Tabularr read Jellyfin for 12 minutes 5 seconds, past its limit of 10 minutes for one run, so it went on to the next connection, and the next run goes on from where this one stopped.', $outcome->sentence());
    }

    /**
     * On 2026-11-28 the limit of 10 minutes for one connection was asked only after a part's
     * titles were read, so a read of 38 minutes said "for 10 minutes". From the second part of a
     * run on, the read of titles asks the connection's limit itself between its libraries and
     * batches, a part it did not finish keeps its cursor, the run goes on to the next connection,
     * and the sentence names the time the read took.
     */
    public function testASecondPartsReadOfTitlesStopsAtTheLimitAndKeepsItsPartUnsaved(): void
    {
        $this->connections = [self::connection('jellyfin_main', 'jellyfin'), self::connection('sonarr_main', 'sonarr')];
        $this->storeCursor(self::NOW - 900, [], 'jellyfin_main');
        $this->storeCursor(self::NOW - 900, []);
        $first = ['user' => 'u', 'server' => 's', 'resume_start' => '500', 'resume_through' => (string) (self::NOW - 30)];
        $second = ['user' => 'u', 'server' => 's', 'resume_start' => '1000', 'resume_through' => (string) (self::NOW - 30)];
        $this->answers[] = Result::successWithObject(new ConnectionChangePage([new ConnectionChange('a:e', null, ['/lib/Held Show/S01E01.mkv'])], null, $first, false));
        $this->answers[] = Result::successWithObject(new ConnectionChangePage([new ConnectionChange('b:e', null, ['/lib/Held Show/S01E02.mkv'])], null, $second, false));
        $this->answers[] = Result::successWithObject(new ConnectionChangePage([new ConnectionChange('7', self::NOW - 60, ['/lib/Held Show/S01E02.mkv'])]));
        $asked = [];
        $this->mediaServers->expects(self::exactly(2))->method('syncScopedForPaths')->willReturnCallback(function (MediaServerService $service, array $paths, MediaServerSyncRequest $request) use (&$asked): array {
            self::assertNotNull($request->mayGoOn, 'the read of titles is handed the limit');
            if ($asked === []) {
                $asked[] = ($request->mayGoOn)();

                return ['jellyfin_main' => new MediaServerSyncStats()];
            }
            $asked[] = ($request->mayGoOn)();
            $this->clock->advance(SettingsRegistry::RECENT_CHANGES_CONNECTION_READ_LIMIT_SECONDS + 125.0);
            $asked[] = ($request->mayGoOn)();
            $stats = new MediaServerSyncStats();
            $stats->stopEarly();

            return ['jellyfin_main' => $stats];
        });
        $this->sonarr->expects(self::once())->method('syncChangedTitles')->willReturn(new MediaManagerSyncStats());

        $outcome = $this->sync()->run(self::NOW, static fn(): bool => true);

        self::assertSame([true, true, false], $asked);
        self::assertSame([['jellyfin_main', self::NOW - 900, '[]'], ['sonarr_main', self::NOW - 60, '["7"]']], $this->cursorRows(), 'the stopped part keeps its cursor and the next connection is read');
        self::assertSame(self::storedPart($first), $this->db->querySingle("SELECT state_json FROM runtime.connection_change_cursors WHERE connection_config_key = 'jellyfin_main'"), 'the place of the stopped second part is not saved, and the first part\'s is');
        self::assertSame(['Jellyfin'], array_keys($outcome->partial));
        self::assertSame(2, $outcome->changes, 'the first part and the change of Sonarr count, and the change of the part the next run reads again does not, as its titles are not');
        self::assertFalse($outcome->stopped, 'the run itself was not stopped');
        self::assertStringContainsString('Tabularr read Jellyfin for 12 minutes 5 seconds, past its limit of 10 minutes for one run, and stopped while it read again the titles of the last part of its changes, so the next run reads that part again.', $outcome->sentence());
    }

    /** A run whose own limit or Stop ends a media server's read of titles stops there, and the part stays unsaved. */
    public function testARunStoppedDuringAMediaServerReadOfTitlesKeepsThePartUnsaved(): void
    {
        $this->connections = [self::connection('jellyfin_main', 'jellyfin'), self::connection('sonarr_main', 'sonarr')];
        $this->storeCursor(self::NOW - 900, [], 'jellyfin_main');
        $this->answers[] = Result::successWithObject(new ConnectionChangePage([new ConnectionChange('a:e', null, ['/lib/Held Show/S01E01.mkv'])], self::NOW - 30, ['user' => 'u']));
        $goOn = true;
        $this->mediaServers->method('syncScopedForPaths')->willReturnCallback(static function () use (&$goOn): array {
            $goOn = false;
            $stats = new MediaServerSyncStats();
            $stats->stopEarly();

            return ['jellyfin_main' => $stats];
        });
        $this->sonarr->expects(self::never())->method('syncChangedTitles');

        $outcome = $this->sync()->run(self::NOW, static function () use (&$goOn): bool {
            return $goOn;
        });

        self::assertTrue($outcome->stopped);
        self::assertSame([], $outcome->partial);
        self::assertSame([['jellyfin_main', self::NOW - 900, '[]']], $this->cursorRows());
    }

    /**
     * On 2026-11-28 a Jellyfin that saved its whole library again was read change by change for
     * 20 to 40 minutes in every run. When the feed says the server saved most of what it holds,
     * the run reads once each of those libraries Tabularr holds, moves the cursor to the moment
     * the feed names, and says so in its closing sentence.
     */
    public function testAServerThatSavedMostOfWhatItHoldsHasItsLibrariesReadOnce(): void
    {
        $this->connections = [self::connection('jellyfin_main', 'jellyfin')];
        $this->libraryPaths = ['/lib', '/movies'];
        $this->storeCursor(self::NOW - 900, ['a:e'], 'jellyfin_main');
        $state = ['user' => 'u', 'server' => 's', 'order' => 'series'];
        $saved = new SavedLibraries(1800, 2200, ['TV Shows' => ['/lib'], 'Movies' => ['/movies'], 'Kids' => ['/elsewhere/Kids']]);
        $this->answers[] = Result::successWithObject(new ConnectionChangePage([], self::NOW - 20, $state, true, $saved));
        $requests = [];
        $this->mediaServers->expects(self::once())->method('syncScopedForPaths')->willReturnCallback(static function (MediaServerService $service, array $paths, MediaServerSyncRequest $request) use (&$requests): array {
            $requests[] = [$service, $paths, $request];

            return ['jellyfin_main' => new MediaServerSyncStats()];
        });

        $outcome = $this->sync()->run(self::NOW, static fn(): bool => true);

        [$service, $paths, $request] = $requests[0];
        self::assertSame('jellyfin', $service->value);
        self::assertSame([], $paths, 'no other connection is scoped');
        self::assertSame(['jellyfin_main' => ['/lib', '/movies']], $request->pendingTitlePaths, 'a server library Tabularr does not hold is not read');
        self::assertFalse($request->sweep);
        self::assertFalse($request->respectWatermark, 'a library saved again keeps its count and newest item, which the watermark would take for unchanged');
        self::assertFalse($request->fullWalk);
        self::assertTrue($request->sweepsAfterCountCheck);
        self::assertNotNull($request->mayGoOn, 'the read of the libraries is handed the limit');
        self::assertSame([['jellyfin_main', self::NOW - 20, '[]']], $this->cursorRows(), 'the next run asks only for what was saved after the first page');
        self::assertSame(
            'Jellyfin had saved 1,800 of the 2,200 items it holds again, so Tabularr read its libraries TV Shows and Movies once rather than each change, and the next run reads only what it saves after that.',
            $outcome->sentence(),
        );
        self::assertTrue($outcome->didWork());
    }

    /**
     * A server saves most of what it holds again only when a read starts afresh, so its libraries
     * are always the run's first part, and on a slow server reading them takes longer than the
     * limit of 10 minutes for one connection. A read that limit stopped would keep the cursor, and
     * every run would find the same libraries and stop in them again, so the read asks only the
     * run's own limit and Stop, finishes, and saves the cursor, as the first part's read of titles
     * does.
     */
    public function testAReadOfLibrariesGoesOnPastTheConnectionsLimit(): void
    {
        $this->connections = [self::connection('jellyfin_main', 'jellyfin')];
        $this->libraryPaths = ['/lib'];
        $this->storeCursor(self::NOW - 900, [], 'jellyfin_main');
        $this->answers[] = Result::successWithObject(new ConnectionChangePage([], self::NOW - 20, ['user' => 'u'], true, new SavedLibraries(1800, 2200, ['TV Shows' => ['/lib']])));
        $asked = [];
        $this->mediaServers->expects(self::once())->method('syncScopedForPaths')->willReturnCallback(function (MediaServerService $service, array $paths, MediaServerSyncRequest $request) use (&$asked): array {
            self::assertNotNull($request->mayGoOn, 'the read of the libraries is handed the limit of the run itself');
            $this->clock->advance(SettingsRegistry::RECENT_CHANGES_CONNECTION_READ_LIMIT_SECONDS + 14.0);
            $asked[] = ($request->mayGoOn)();

            return ['jellyfin_main' => new MediaServerSyncStats()];
        });

        $outcome = $this->sync()->run(self::NOW, static fn(): bool => true);

        self::assertSame([true], $asked, 'the limit of one connection does not stop the read of the libraries');
        self::assertSame([['jellyfin_main', self::NOW - 20, '[]']], $this->cursorRows(), 'the cursor moves to the moment of the first page');
        self::assertFalse($outcome->stopped);
        self::assertSame(
            'Jellyfin had saved 1,800 of the 2,200 items it holds again, so Tabularr read its library TV Shows once rather than each change, and the next run reads only what it saves after that.',
            $outcome->sentence(),
        );
    }

    /** The run's own Stop still ends the read of the libraries, which then keeps the cursor. */
    public function testAReadOfLibrariesThatTheRunStopsKeepsTheCursor(): void
    {
        $this->connections = [self::connection('jellyfin_main', 'jellyfin')];
        $this->libraryPaths = ['/lib'];
        $this->storeCursor(self::NOW - 900, [], 'jellyfin_main');
        $this->answers[] = Result::successWithObject(new ConnectionChangePage([], self::NOW - 20, ['user' => 'u'], true, new SavedLibraries(1800, 2200, ['TV Shows' => ['/lib']])));
        $goOn = true;
        $this->mediaServers->method('syncScopedForPaths')->willReturnCallback(static function (MediaServerService $service, array $paths, MediaServerSyncRequest $request) use (&$goOn): array {
            $goOn = false;
            $stats = new MediaServerSyncStats();
            if ($request->mayGoOn !== null && !($request->mayGoOn)()) {
                $stats->stopEarly();
            }

            return ['jellyfin_main' => $stats];
        });

        $outcome = $this->sync()->run(self::NOW, static function () use (&$goOn): bool {
            return $goOn;
        });

        self::assertSame([['jellyfin_main', self::NOW - 900, '[]']], $this->cursorRows());
        self::assertTrue($outcome->stopped);
    }

    /** A read of the libraries that failed a page keeps the cursor and says so. */
    public function testAReadOfLibrariesThatFailedAPageKeepsTheCursor(): void
    {
        $this->connections = [self::connection('jellyfin_main', 'jellyfin')];
        $this->libraryPaths = ['/lib'];
        $this->storeCursor(self::NOW - 900, [], 'jellyfin_main');
        $this->answers[] = Result::successWithObject(new ConnectionChangePage([], self::NOW - 20, ['user' => 'u'], true, new SavedLibraries(1800, 2200, ['TV Shows' => ['/lib']])));
        $this->mediaServers->method('syncScopedForPaths')->willReturnCallback(static function (): array {
            $stats = new MediaServerSyncStats();
            $stats->incrementPagesFailed();

            return ['jellyfin_main' => $stats];
        });

        $outcome = $this->sync()->run(self::NOW);

        self::assertSame([['jellyfin_main', self::NOW - 900, '[]']], $this->cursorRows());
        self::assertSame(
            'Jellyfin had saved 1,800 of the 2,200 items it holds again, and reading its library TV Shows once failed on 1 page, so the next run reads them again.',
            $outcome->failed['Jellyfin'],
        );
    }

    /** A server that saved only libraries Tabularr does not hold moves its cursor and reads nothing. */
    public function testSavedLibrariesTabularrDoesNotHoldAreNotRead(): void
    {
        $this->connections = [self::connection('jellyfin_main', 'jellyfin')];
        $this->libraryPaths = ['/lib'];
        $this->storeCursor(self::NOW - 900, [], 'jellyfin_main');
        $this->answers[] = Result::successWithObject(new ConnectionChangePage([], self::NOW - 20, ['user' => 'u'], true, new SavedLibraries(1800, 2200, ['Kids' => ['/elsewhere/Kids']])));
        $this->mediaServers->expects(self::never())->method('syncScopedForPaths');

        $outcome = $this->sync()->run(self::NOW);

        self::assertSame([['jellyfin_main', self::NOW - 20, '[]']], $this->cursorRows());
        self::assertSame('Jellyfin had saved 1,800 of the 2,200 items it holds again, none of them in a library Tabularr reads, so the next run reads only what it saves after that.', $outcome->sentence());
    }

    /** Each way a connection is not read says why in the closing sentence, and what the next run does. */
    public function testAConnectionWhoseCursorCannotBeReadSaysSo(): void
    {
        $this->db->exec('DROP TABLE runtime.connection_change_cursors');

        $outcome = $this->sync()->run(self::NOW);

        self::assertSame(
            'No connection was read. Tabularr could not read from its database where the last read of Sonarr stopped, so the next run tries again.',
            $outcome->sentence(),
        );
    }

    public function testAConnectionWhoseFilesCannotBeLookedUpSaysSo(): void
    {
        $this->storeCursor(self::NOW - 900, []);
        $this->answers[] = Result::successWithObject(new ConnectionChangePage([new ConnectionChange('42', self::NOW - 60, ['/lib/Held Show/S01E01.mkv'])]));
        $this->db->exec('DROP TABLE media_files');

        $outcome = $this->sync()->run(self::NOW);

        self::assertSame(['Sonarr'], array_keys($outcome->failed));
        self::assertSame(
            'No connection was read. Tabularr could not look up in its database the files that the recent changes of Sonarr name, so the next run reads these changes again.',
            $outcome->sentence(),
        );
    }

    /**
     * Each part is acted on and the connection's cursor saved before the next part is read, so a
     * run that dies after a part never reads that part again.
     */
    public function testEachPartIsActedOnAndSavedBeforeTheNextPartIsRead(): void
    {
        $this->connections = [self::connection('jellyfin_main', 'jellyfin')];
        $this->storeCursor(self::NOW - 900, [], 'jellyfin_main');
        $part = ['user' => 'u', 'server' => 's', 'resume_start' => '5000', 'resume_through' => (string) (self::NOW - 30)];
        $this->answers[] = Result::successWithObject(new ConnectionChangePage([new ConnectionChange('a:e', null, ['/lib/Held Show/S01E01.mkv'])], null, $part, false));
        $this->answers[] = Result::successWithObject(new ConnectionChangePage([new ConnectionChange('b:e', null, ['/lib/Held Show/S01E02.mkv'])], self::NOW - 30, ['user' => 'u', 'server' => 's']));
        $states = [];
        $this->onQuery = function (ConnectionChangeQuery $query) use (&$states): void {
            $states[] = $query->state;
            $states[] = $this->db->querySingle('SELECT state_json FROM runtime.connection_change_cursors');
        };
        $this->mediaServers->expects(self::exactly(2))->method('syncScopedForPaths')->willReturn([]);
        $heard = [];

        $outcome = $this->sync()->run(self::NOW, static fn(): bool => true, static function (string $line) use (&$heard): void {
            $heard[] = $line;
        });

        self::assertCount(2, $this->queries);
        self::assertSame(self::storedPart($part), $states[3], 'the first part was saved before the second was asked for');
        self::assertSame($part, $states[2], 'and the second read goes on from its place');
        self::assertSame([['jellyfin_main', self::NOW - 30, '["a:e","b:e"]']], $this->cursorRows(), 'the finished read moves the cursor to the moment its first part answered, and counts the changes of both parts as seen');
        self::assertSame('{"user":"u","server":"s"}', $this->db->querySingle('SELECT state_json FROM runtime.connection_change_cursors'), 'and keeps no place');
        self::assertSame([], $outcome->partial);
        self::assertSame(2, $outcome->changes);
        self::assertSame(['Reading the recent changes of Jellyfin, connection 1 of 1.', 'Reading 1 title again from Jellyfin.', 'Reading 1 title again from Jellyfin.'], $heard);
    }

    /**
     * A read in parts moves the cursor to the newest change any of its parts took in, not only
     * its last part. On lab guest 650 on 2026-12-01 Plex had added 20,000 episodes within ten
     * minutes, more than one part holds, and a new episode came first in the read, in Plex's
     * list of the items it updated, so a cursor built from the last part alone stayed at the
     * bulk add for ten hours and every read asked for all 20,000 again.
     */
    public function testAReadInPartsMovesTheCursorToTheNewestChangeOfAnyPart(): void
    {
        $this->connections = [self::connection('plex_main', 'plex')];
        $bulk = self::NOW - 36_000;
        $this->storeCursor($bulk, ['6:' . $bulk], 'plex_main');
        $new = self::NOW - 60;
        $this->answers[] = Result::successWithObject(new ConnectionChangePage([
            new ConnectionChange('9:' . $new, $new, ['/lib/Held Show/S01E01.mkv']),
            new ConnectionChange('4:' . ($bulk - 400), $bulk - 400, ['/lib/Held Show/S01E02.mkv']),
        ], null, ['resume_section' => '21', 'resume_start' => '5000', 'resume_field' => 'addedAt'], false));
        $this->answers[] = Result::successWithObject(new ConnectionChangePage([
            new ConnectionChange('5:' . ($bulk - 200), $bulk - 200, ['/lib/Held Show/S01E02.mkv']),
            new ConnectionChange('6:' . $bulk, $bulk, ['/lib/Held Show/S01E02.mkv']),
        ], null, ['section:21' => '1:2']));
        $this->mediaServers->method('syncScopedForPaths')->willReturn([]);

        $this->sync()->run(self::NOW);

        self::assertCount(2, $this->queries, 'probe: the read took two parts');
        self::assertSame([['plex_main', $new, '["9:' . $new . '"]']], $this->cursorRows(), 'The cursor moves past the bulk add to the new episode, which the first part held.');
        self::assertSame('{"section:21":"1:2"}', $this->db->querySingle('SELECT state_json FROM runtime.connection_change_cursors'), 'The finished read keeps nothing of its parts.');

        $this->sync()->run(self::NOW + 900);

        self::assertSame($new - SettingsRegistry::RECENT_CHANGES_OVERLAP_SECONDS, $this->queries[2]->since, 'The next read asks only for what came after the new episode.');
    }

    /**
     * Every change a read in parts took in within the overlap before its newest change counts as
     * seen, not only those of its last part, so a bulk add that Plex lists again names nothing
     * new. On lab guest 650 the cursor held the 3,983 keys of the last part of 20,000, and every
     * read named the same 316 shows of the earlier parts as changed.
     */
    public function testABulkAddLargerThanOnePartIsSeenWholeAndNamesNothingWhenListedAgain(): void
    {
        $this->connections = [self::connection('plex_main', 'plex')];
        $bulk = self::NOW - 36_000;
        $this->storeCursor($bulk - 900, [], 'plex_main');
        $parts = static fn(): array => [
            Result::successWithObject(new ConnectionChangePage([
                new ConnectionChange('4:' . ($bulk - 500), $bulk - 500, ['/lib/Held Show/S01E01.mkv']),
            ], null, ['resume_section' => '21', 'resume_start' => '5000', 'resume_field' => 'addedAt'], false)),
            Result::successWithObject(new ConnectionChangePage([
                new ConnectionChange('6:' . $bulk, $bulk, ['/lib/Held Show/S01E02.mkv']),
            ], null, ['section:21' => '1:2'])),
        ];
        $this->answers = $parts();
        $this->mediaServers->expects(self::exactly(2))->method('syncScopedForPaths')->willReturn([]);

        $this->sync()->run(self::NOW);

        self::assertSame([['plex_main', $bulk, '["4:' . ($bulk - 500) . '","6:' . $bulk . '"]']], $this->cursorRows(), 'Both parts\' keys are seen.');

        // Plex's section moved again, and the read lists the same bulk add in the same two parts.
        $this->answers = $parts();
        $outcome = $this->sync()->run(self::NOW + 900);

        self::assertSame(0, $outcome->changes, 'The bulk add Plex lists again names no change.');
    }

    /**
     * A run walks a library at most once. On a production server on 2026-12-07 Plex saved the
     * 21,560 movies of one library again after the library was switched to another metadata
     * agent, and every run read the changes in parts of 1,000 titles and walked the whole library
     * for each part, about 65 seconds, 9 times in one run and 8 in the next, until its 10 minutes
     * ran out and the cursor stayed where the flood began. One walk answers every change of the
     * library up to the moment it began, so the later parts read only the titles they name in
     * other libraries, and the cursor moves past the whole flood.
     */
    public function testAFloodOfChangesInOneLibraryIsWalkedOnceAndTheCursorMovesPastIt(): void
    {
        $this->connections = [self::connection('plex_main', 'plex')];
        $this->libraryPaths = ['/lib', '/tv'];
        $began = self::NOW - 4_000;
        $this->storeCursor($began, [], 'plex_main');
        $this->holdMovies(9_000);
        $this->db->exec("INSERT INTO media_titles VALUES (99999, '/tv/Show')");
        $this->db->exec("INSERT INTO media_files VALUES (99999, '/tv/Show/S01E01.mkv', NULL)");
        // Plex lists the changed movies by title, so the stamps of each part spread over the
        // flood, and the first part holds its newest change, the moment the walk began after.
        $walkFrom = self::NOW - 100;
        $this->answers = self::floodParts(9, $began, $walkFrom, [4 => [new ConnectionChange('show:' . ($walkFrom - 50), $walkFrom - 50, ['/tv/Show/S01E01.mkv'])]]);
        $passes = $this->walkingServer();

        $outcome = $this->sync()->run(self::NOW, static fn(): bool => true);

        self::assertCount(9, $this->queries, 'probe: the run read all nine parts');
        self::assertSame(1, self::walksOf($passes, '/lib'), 'The library is walked once, by the first part, and not once per part.');
        self::assertSame([['/lib/Movie 0', '...'], ['/tv/Show']], array_map(static fn(array $titles): array => count($titles) > 1 ? [$titles[0], '...'] : $titles, $passes->getArrayCopy()), 'The later parts read only the title they name in the other library.');
        self::assertSame([['plex_main', $walkFrom, $this->cursorRows()[0][2]]], $this->cursorRows(), 'The cursor moves past the whole flood, so the next run asks only for what Plex saves after it.');
        self::assertSame(9_001, $outcome->changes);
        self::assertSame(9_001, $outcome->titlesRead);
        self::assertSame([], $outcome->partial);
        self::assertStringContainsString('Plex named 8,000 more titles in a library that Tabularr had already walked in this run, so that walk answered them and Tabularr did not walk the library again.', $outcome->sentence());
    }

    /**
     * A movie of the walked library that Plex saved again after the walk began is not answered by
     * the walk, so it is left to the next read rather than walked a second time: the cursor moves
     * no further than the walk's moment and does not count the movie's change as seen, and the
     * next run lists it again and reads it.
     */
    public function testAChangeAfterTheWalkBeganIsLeftToTheNextRunWithTheCursorAtTheWalk(): void
    {
        $this->connections = [self::connection('plex_main', 'plex')];
        $this->libraryPaths = ['/lib'];
        $began = self::NOW - 4_000;
        $this->storeCursor($began, [], 'plex_main');
        $this->holdMovies(3_000);
        $walkFrom = self::NOW - 100;
        $late = new ConnectionChange('late:' . ($walkFrom + 40), $walkFrom + 40, ['/lib/Movie 2500/Movie 2500.mkv']);
        $this->answers = self::floodParts(3, $began, $walkFrom, [2 => [$late]]);
        $passes = $this->walkingServer();

        $outcome = $this->sync()->run(self::NOW, static fn(): bool => true);

        self::assertSame(1, self::walksOf($passes, '/lib'), 'The library is walked once.');
        self::assertCount(1, $passes, 'The movie saved after the walk began is not read in this run.');
        $row = $this->cursorRows()[0];
        self::assertSame($walkFrom, $row[1], 'The cursor moves no further than the moment the walk began after.');
        self::assertStringNotContainsString('late:', $row[2], 'The movie\'s later change is not counted as seen.');
        self::assertStringContainsString('the next run reads the 1 that Plex changed after the walk began', $outcome->sentence());

        $this->answers = [Result::successWithObject(new ConnectionChangePage([$late], null, ['section:8' => '2:2']))];
        $this->sync()->run(self::NOW + 900, static fn(): bool => true);

        self::assertSame($walkFrom - SettingsRegistry::RECENT_CHANGES_OVERLAP_SECONDS, $this->queries[3]->since, 'The next run asks again from the walk\'s moment.');
        self::assertSame(['/lib/Movie 2500'], $passes[1], 'and reads the movie.');
        self::assertSame($walkFrom + 40, $this->cursorRows()[0][1]);
    }

    /**
     * A change stamped in the same second as the walk's moment may have been saved after the walk
     * began and after it passed that movie's page, because a stamp counts whole seconds, so the walk
     * does not answer it and the next run reads it.
     */
    public function testAChangeInTheSameSecondAsTheWalksMomentIsLeftToTheNextRun(): void
    {
        $this->connections = [self::connection('plex_main', 'plex')];
        $this->libraryPaths = ['/lib'];
        $began = self::NOW - 4_000;
        $this->storeCursor($began, [], 'plex_main');
        $this->holdMovies(3_000);
        $walkFrom = self::NOW - 100;
        $same = new ConnectionChange('same:' . $walkFrom, $walkFrom, ['/lib/Movie 2500/Movie 2500.mkv']);
        $this->answers = self::floodParts(3, $began, $walkFrom, [2 => [$same]]);
        $passes = $this->walkingServer();

        $outcome = $this->sync()->run(self::NOW, static fn(): bool => true);

        self::assertSame(1, self::walksOf($passes, '/lib'), 'The library is walked once.');
        $row = $this->cursorRows()[0];
        self::assertStringNotContainsString('same:', $row[2], 'The change in the walk\'s own second is not counted as seen.');
        self::assertStringContainsString('the next run reads the 1 that Plex changed after the walk began', $outcome->sentence());

        $this->answers = [Result::successWithObject(new ConnectionChangePage([$same], null, ['section:8' => '2:2']))];
        $this->sync()->run(self::NOW + 900, static fn(): bool => true);

        self::assertSame(['/lib/Movie 2500'], $passes[1], 'The next run reads the movie.');
    }

    /**
     * A run that its limit stops after the walk keeps the walk's moment in the cursor's state, so
     * the run that finishes the read does not move the cursor past a change the walk left.
     */
    public function testTheWalksMomentOutlivesARunThatStopsBeforeTheReadFinishes(): void
    {
        $this->connections = [self::connection('plex_main', 'plex')];
        $this->libraryPaths = ['/lib'];
        $began = self::NOW - 4_000;
        $this->storeCursor($began, [], 'plex_main');
        $this->holdMovies(3_000);
        $walkFrom = self::NOW - 100;
        $late = new ConnectionChange('late:' . ($walkFrom + 40), $walkFrom + 40, ['/lib/Movie 1500/Movie 1500.mkv']);
        $parts = self::floodParts(3, $began, $walkFrom, [1 => [$late]]);
        $this->answers = [$parts[0], $parts[1]];
        $passes = $this->walkingServer();

        // The run stops once it has read the second part, which it still acts on and saves.
        $outcome = $this->sync()->run(self::NOW, fn(): bool => count($this->queries) < 2);

        self::assertTrue($outcome->stopped, 'probe: the run stopped after its second part');
        $state = json_decode(RowCast::string($this->db->querySingle('SELECT state_json FROM runtime.connection_change_cursors')), true);
        self::assertIsArray($state);
        self::assertSame((string) $walkFrom, $state[ConnectionChangeCursor::WALKED_THROUGH] ?? null, 'The walk moment is kept with the part.');

        $this->answers = [$parts[2]];
        $this->sync()->run(self::NOW + 900, static fn(): bool => true);

        self::assertSame($walkFrom, $this->cursorRows()[0][1], 'The run that finishes the read moves the cursor no further than the walk\'s moment.');
        self::assertSame(2, self::walksOf($passes, '/lib'), 'Each run walks the library once.');
    }

    /**
     * Jellyfin and Emby give a change no stamp, so a later part cannot tell a movie the walk read
     * from one the server saved again after the walk passed it, and Jellyfin's key of a change
     * holds the item's etag, which a save changes. The walk answers the movie for this run, and the
     * change is not counted as seen, so the next read, which asks from the server's clock at this
     * read's first page, lists it again and reads it. Counted as seen, it was passed over by every
     * later read until the server saved the movie once more.
     */
    public function testAChangeWithNoStampThatAWalkAnsweredIsReadByTheNextRun(): void
    {
        $this->connections = [self::connection('jellyfin_main', 'jellyfin')];
        $this->libraryPaths = ['/lib'];
        $this->storeCursor(self::NOW - 4_000, [], 'jellyfin_main');
        $this->holdMovies(2_000);
        $firstPage = self::NOW - 200;
        $parts = [];
        for ($part = 0; $part < 2; $part++) {
            $changes = [];
            for ($i = $part * 1000; $i < ($part + 1) * 1000; $i++) {
                $changes[] = new ConnectionChange($i . ':etag-' . $i, null, [sprintf('/lib/Movie %d/Movie %d.mkv', $i, $i)], titleItemId: (string) $i);
            }
            $parts[] = Result::successWithObject($part === 0
                ? new ConnectionChangePage($changes, null, ['resume_start' => '1000'], false)
                : new ConnectionChangePage($changes, $firstPage, ['order' => 'series']));
        }
        $this->answers = $parts;
        $passes = $this->walkingServer('jellyfin_main');

        $this->sync()->run(self::NOW, static fn(): bool => true);

        self::assertSame(1, self::walksOf($passes, '/lib'), 'The library is walked once, by the first part.');
        self::assertCount(1, $passes, 'probe: the second part read nothing');

        // The server saved Movie 1500 after the walk passed it, so the next read lists it again.
        $this->answers = [Result::successWithObject(new ConnectionChangePage([
            new ConnectionChange('1500:etag-1500', null, ['/lib/Movie 1500/Movie 1500.mkv'], titleItemId: '1500'),
        ], self::NOW + 700, ['order' => 'series']))];
        $this->sync()->run(self::NOW + 900, static fn(): bool => true);

        self::assertSame($firstPage - SettingsRegistry::RECENT_CHANGES_OVERLAP_SECONDS, $this->queries[2]->since, 'probe: the next read asks from the first page of this one');
        self::assertSame(['/lib/Movie 1500'], $passes[1] ?? null, 'The next run reads the movie.');
    }

    /**
     * A walk that kept the key of each item it read tells a change it read from a save the server
     * made after it passed the item, because Jellyfin and Emby key a change by the item's etag,
     * which every save changes. A later part's change whose key the walk read counts as seen, so
     * the next run, whose read lists it again, does not read it, and a change the server saved
     * after the walk passed the item carries an etag the walk did not read, so the next run reads it.
     */
    public function testAChangeWithNoStampIsSeenWhenTheWalkReadItsEtag(): void
    {
        $this->connections = [self::connection('jellyfin_main', 'jellyfin')];
        $this->libraryPaths = ['/lib'];
        $this->storeCursor(self::NOW - 4_000, [], 'jellyfin_main');
        $this->holdMovies(2_000);
        $firstPage = self::NOW - 200;
        $parts = [];
        for ($part = 0; $part < 2; $part++) {
            $changes = [];
            for ($i = $part * 1000; $i < ($part + 1) * 1000; $i++) {
                $changes[] = new ConnectionChange($i . ':etag-' . $i, null, [sprintf('/lib/Movie %d/Movie %d.mkv', $i, $i)], titleItemId: (string) $i);
            }
            $parts[] = Result::successWithObject($part === 0
                ? new ConnectionChangePage($changes, null, ['resume_start' => '1000'], false)
                : new ConnectionChangePage($changes, $firstPage, ['order' => 'series']));
        }
        $this->answers = $parts;
        /** @var \ArrayObject<int, list<string>> $passes */
        $passes = new \ArrayObject();
        /** @var \ArrayObject<int, bool> $kept */
        $kept = new \ArrayObject();
        $this->mediaServers->method('syncScopedForPaths')->willReturnCallback(static function (MediaServerService $service, array $paths, MediaServerSyncRequest $request) use ($passes, $kept): array {
            $titles = $request->pendingTitlePaths['jellyfin_main'] ?? [];
            $passes[] = $titles;
            $kept[] = $request->keepsReadKeys;
            $stats = new MediaServerSyncStats();
            if ($request->keepsReadKeys) {
                $stats->keepReadKeys();
            }
            if (count($titles) > 100) {
                $stats->noteWalkedFolders(['/lib']);
                // The walk read every movie as the feed lists it, but Movie 1500 before the
                // server saved it once more.
                for ($i = 0; $i < 2_000; $i++) {
                    $stats->noteReadKey($i === 1500 ? '1500:etag-before' : $i . ':etag-' . $i);
                }
            }

            return ['jellyfin_main' => $stats];
        });

        $this->sync()->run(self::NOW, static fn(): bool => true);

        self::assertSame(1, self::walksOf($passes, '/lib'), 'probe: the first part walked the library');
        self::assertSame([true], $kept->getArrayCopy(), 'The read asks the walk to keep the keys it read.');

        // The next read lists Movie 1200 again as the walk read it, and Movie 1500, which the
        // server saved after the walk passed it.
        $this->answers = [Result::successWithObject(new ConnectionChangePage([
            new ConnectionChange('1200:etag-1200', null, ['/lib/Movie 1200/Movie 1200.mkv'], titleItemId: '1200'),
            new ConnectionChange('1500:etag-1500', null, ['/lib/Movie 1500/Movie 1500.mkv'], titleItemId: '1500'),
        ], self::NOW + 700, ['order' => 'series']))];
        $this->sync()->run(self::NOW + 900, static fn(): bool => true);

        self::assertSame(['/lib/Movie 1500'], $passes[1] ?? null, 'The next run reads only the movie the server saved after the walk.');
    }

    /**
     * Holds `$count` movies, `/lib/Movie 0` on, each with one live file.
     */
    private function holdMovies(int $count): void
    {
        $this->db->exec('BEGIN');
        for ($i = 0; $i < $count; $i++) {
            $this->db->exec(sprintf("INSERT INTO media_titles VALUES (%d, '/lib/Movie %d')", 1000 + $i, $i));
            $this->db->exec(sprintf("INSERT INTO media_files VALUES (%d, '/lib/Movie %d/Movie %d.mkv', NULL)", 1000 + $i, $i, $i));
        }
        $this->db->exec('COMMIT');
    }

    /**
     * The answers of a Plex read of a flood in `$parts` parts of 1,000 changed movies each, every
     * one stamped between `$began` and `$newest`, with the first part holding the change stamped
     * `$newest`, and `$extra` adding changes to the part of its index.
     *
     * @param array<int, list<ConnectionChange>> $extra
     * @return list<Result<ConnectionChangePage>>
     */
    private static function floodParts(int $parts, int $began, int $newest, array $extra = []): array
    {
        $answers = [];
        for ($part = 0; $part < $parts; $part++) {
            $changes = [];
            for ($i = $part * 1000; $i < ($part + 1) * 1000; $i++) {
                $stamp = $i === 0 ? $newest : $began + 1 + ($i * 7) % ($newest - $began - 1);
                $changes[] = new ConnectionChange($i . ':' . $stamp, $stamp, [sprintf('/lib/Movie %d/Movie %d.mkv', $i, $i)], titleItemId: (string) $i);
            }
            array_push($changes, ...($extra[$part] ?? []));
            $last = $part === $parts - 1;
            $answers[] = Result::successWithObject(new ConnectionChangePage(
                $changes,
                null,
                $last ? ['section:8' => '1:2'] : ['resume_section' => '8', 'resume_start' => (string) (($part + 1) * 1000)],
                $last,
            ));
        }

        return $answers;
    }

    /**
     * A Plex whose scoped pass walks the library `/lib` for more than 100 of its titles, as the
     * cost model does for 1,000 changed titles of a library of 21,560, and fetches fewer by id,
     * and the titles each pass was given.
     *
     * @return \ArrayObject<int, list<string>>
     */
    private function walkingServer(string $connection = 'plex_main'): \ArrayObject
    {
        /** @var \ArrayObject<int, list<string>> $passes */
        $passes = new \ArrayObject();
        $this->mediaServers->method('syncScopedForPaths')->willReturnCallback(static function (MediaServerService $service, array $paths, MediaServerSyncRequest $request) use ($passes, $connection): array {
            $titles = $request->pendingTitlePaths[$connection] ?? [];
            $passes[] = $titles;
            $stats = new MediaServerSyncStats();
            if (count(array_filter($titles, static fn(string $title): bool => str_starts_with($title, '/lib/'))) > 100) {
                $stats->noteWalkedFolders(['/lib']);
            }

            return [$connection => $stats];
        });

        return $passes;
    }

    /**
     * How many of the passes walked the library at `$folder`, which {@see walkingServer()} does
     * for a pass given more than 100 of its titles.
     *
     * @param \ArrayObject<int, list<string>> $passes
     */
    private static function walksOf(\ArrayObject $passes, string $folder): int
    {
        $walks = 0;
        foreach ($passes as $titles) {
            if (count(array_filter($titles, static fn(string $title): bool => str_starts_with($title, $folder . '/'))) > 100) {
                $walks++;
            }
        }

        return $walks;
    }

    /** The task's line says how far the read of a connection has come. */
    public function testTheLineSaysHowFarTheReadHasCome(): void
    {
        $this->connections = [self::connection('jellyfin_main', 'jellyfin')];
        $this->storeCursor(self::NOW - 900, [], 'jellyfin_main');
        $this->onQuery = static function (ConnectionChangeQuery $query): void {
            $query->tell(12_500, 98_000);
            $query->tell(98_000, 98_000);
        };
        $heard = [];

        $this->sync()->run(self::NOW, static fn(): bool => true, static function (string $line) use (&$heard): void {
            $heard[] = $line;
        });

        self::assertSame([
            'Reading the recent changes of Jellyfin, connection 1 of 1.',
            'Reading the recent changes of Jellyfin, connection 1 of 1: 12,500 of 98,000 changed items read.',
            'Reading the recent changes of Jellyfin, connection 1 of 1: 98,000 changed items read.',
        ], $heard);
    }

    /**
     * On the live server on 2026-11-28 the line stayed on "Reading 3,494 titles again from
     * Jellyfin." for many minutes while the worker read them, and a person took the run for
     * hung. The line counts up with each batch a media server answers, keeps the count while a
     * pass notes what it does, and adds a second pass of the same read onto the first.
     */
    public function testTheLineCountsUpAsAMediaServerReadsTheTitlesAgain(): void
    {
        $this->connections = [self::connection('jellyfin_main', 'jellyfin')];
        $this->storeCursor(self::NOW - 900, [], 'jellyfin_main');
        $this->answers[] = Result::successWithObject(new ConnectionChangePage([new ConnectionChange('a:e', self::NOW - 60, ['/lib/Held Show/S01E01.mkv'])]));
        $this->mediaServers->expects(self::once())->method('syncScopedForPaths')->willReturnCallback(
            static function (MediaServerService $service, array $scope, MediaServerSyncRequest $request): array {
                self::assertNotNull($request->progress, 'the read hears how far it has come');
                $request->progress->advance(0, 3_000, 'titles');
                $request->progress->advance(1_500, 3_000, 'titles');
                $request->progress->advance(3_000, 3_000, 'titles');
                $request->progress->note('merging metadata');
                $request->progress->note('');
                // The titles the first pass found no item for are located and fetched in a second pass.
                $request->progress->advance(0, 494, 'titles');
                $request->progress->advance(494, 494, 'titles');
                $request->progress->advance(494, 494, 'finishing up');

                return [];
            },
        );
        $heard = [];

        $this->sync()->run(self::NOW, static fn(): bool => true, static function (string $line) use (&$heard): void {
            $heard[] = $line;
        });

        self::assertSame([
            'Reading the recent changes of Jellyfin, connection 1 of 1.',
            'Reading 1 title again from Jellyfin.',
            'Reading titles again from Jellyfin: 0 of 3,000.',
            'Reading titles again from Jellyfin: 1,500 of 3,000.',
            'Reading titles again from Jellyfin: 3,000 of 3,000.',
            'Reading titles again from Jellyfin: 3,000 of 3,000 (merging metadata).',
            'Reading titles again from Jellyfin: 3,000 of 3,494.',
            'Reading titles again from Jellyfin: 3,494 of 3,494.',
        ], $heard);
    }

    /** A media manager's pass counts each title it has read, whatever it names on the way. */
    public function testTheLineCountsUpAsAMediaManagerReadsTheTitlesAgain(): void
    {
        $this->storeCursor(self::NOW - 900, []);
        $this->answers[] = Result::successWithObject(new ConnectionChangePage([new ConnectionChange('7', self::NOW - 60, ['/lib/Held Show/S01E01.mkv'])]));
        $this->sonarr->expects(self::once())->method('syncChangedTitles')->willReturnCallback(
            static function (string $type, array $paths, ?\App\Core\Progress\WorkProgressListener $progress): MediaManagerSyncStats {
                self::assertNotNull($progress, 'the pass hears how far it has come');
                $progress->advance(0, 2);
                $progress->advance(1, 2, 'Held Show');
                $progress->note('loading Lidarr artists');
                $progress->advance(2, 2, 'Lidarr artists synced: 1 of 1');

                return new MediaManagerSyncStats();
            },
        );
        $heard = [];

        $this->sync()->run(self::NOW, static fn(): bool => true, static function (string $line) use (&$heard): void {
            $heard[] = $line;
        });

        self::assertSame([
            'Reading the recent changes of Sonarr, connection 1 of 1.',
            'Reading 1 title again from Sonarr.',
            'Reading titles again from Sonarr: 0 of 2.',
            'Reading titles again from Sonarr: 1 of 2.',
            'Reading titles again from Sonarr: 1 of 2 (loading Lidarr artists).',
            'Reading titles again from Sonarr: 2 of 2.',
        ], $heard);
    }

    /**
     * A media server that walks a library counts the library's items rather than the titles, so
     * the line keeps how many titles it reads and adds each page the walk notes.
     */
    public function testTheLineFollowsTheWalkOfALibraryPageByPage(): void
    {
        $this->connections = [self::connection('jellyfin_main', 'jellyfin')];
        $this->storeCursor(self::NOW - 900, [], 'jellyfin_main');
        $this->answers[] = Result::successWithObject(new ConnectionChangePage([new ConnectionChange('a:e', self::NOW - 60, ['/lib/Held Show/S01E01.mkv'])]));
        $this->mediaServers->expects(self::once())->method('syncScopedForPaths')->willReturnCallback(
            static function (MediaServerService $service, array $scope, MediaServerSyncRequest $request): array {
                self::assertNotNull($request->progress);
                $request->progress->advance(0, 1);
                $request->progress->advance(0, 1, 'Movies');
                $request->progress->note('Movies: counting items on the server');
                $request->progress->note('Movies: 500 of 34,000 movies');
                $request->progress->note('Movies: 1,000 of 34,000 movies');
                $request->progress->advance(1, 1, 'finishing up');

                return [];
            },
        );
        $heard = [];

        $this->sync()->run(self::NOW, static fn(): bool => true, static function (string $line) use (&$heard): void {
            $heard[] = $line;
        });

        self::assertSame([
            'Reading the recent changes of Jellyfin, connection 1 of 1.',
            'Reading 1 title again from Jellyfin.',
            'Reading 1 title again from Jellyfin (Movies).',
            'Reading 1 title again from Jellyfin (Movies: counting items on the server).',
            'Reading 1 title again from Jellyfin (Movies: 500 of 34,000 movies).',
            'Reading 1 title again from Jellyfin (Movies: 1,000 of 34,000 movies).',
        ], $heard);
    }

    /**
     * A scan reads one part of a server's changes and hands its titles to its own pass, and the
     * cursor moves only once that pass read them, so a scan that stops in the middle leaves the
     * part for the next reader.
     */
    public function testAScanReadsOnePartAndSavesTheCursorOnlyOnceItsTitlesWereRead(): void
    {
        $this->connections = [self::connection('jellyfin_main', 'jellyfin')];
        $this->storeCursor(self::NOW - 900, [], 'jellyfin_main');
        $part = ['user' => 'u', 'server' => 's', 'resume_start' => '500', 'resume_through' => (string) (self::NOW - 30)];
        $this->answers[] = Result::successWithObject(new ConnectionChangePage([new ConnectionChange('a:e', null, ['/lib/Held Show/S01E01.mkv'], titleItemId: 'series-9')], null, $part, false));
        $this->answers[] = Result::successWithObject(new ConnectionChangePage([new ConnectionChange('b:e', null, ['/lib/Held Show/S01E02.mkv'])], self::NOW - 30, ['user' => 'u', 'server' => 's']));
        $this->mediaServers->expects(self::never())->method('syncScopedForPaths');
        $sync = $this->sync();

        $read = $sync->readForScan($this->connections[0], ScanFence::everyLibrary(), self::NOW);

        self::assertCount(1, $this->queries, 'a scan reads one part');
        self::assertSame(['/lib/Held Show'], $read->titlePaths);
        self::assertSame(['/lib/Held Show' => ['series-9']], $read->titleItemIds);
        self::assertFalse($read->upToPresent, 'a part is not the present');
        self::assertSame([['jellyfin_main', self::NOW - 900, '[]']], $this->cursorRows());
        self::assertSame('{}', $this->db->querySingle("SELECT state_json FROM runtime.connection_change_cursors WHERE connection_config_key = 'jellyfin_main'"), 'nothing is saved before the pass read the titles');

        $sync->finishScanRead($read, false);
        self::assertSame('{}', $this->db->querySingle("SELECT state_json FROM runtime.connection_change_cursors WHERE connection_config_key = 'jellyfin_main'"), 'a pass that did not read the titles keeps the cursor');

        $sync->finishScanRead($read, true);
        self::assertSame(self::storedPart($part), $this->db->querySingle("SELECT state_json FROM runtime.connection_change_cursors WHERE connection_config_key = 'jellyfin_main'"), 'a pass that read them saves the part');
    }

    /**
     * Two items the changes name in one title folder, as Jellyfin and Emby list two release files
     * of one movie, give the folder both ids, and the same id given twice counts once.
     */
    public function testEveryIdTheChangesGiveOneTitleFolderIsKept(): void
    {
        $this->connections = [self::connection('jellyfin_main', 'jellyfin')];
        $this->storeCursor(self::NOW - 900, [], 'jellyfin_main');
        $this->answers[] = Result::successWithObject(new ConnectionChangePage([
            new ConnectionChange('a:e', null, ['/lib/Held Show/S01E01.mkv'], titleItemId: 'movie-a'),
            new ConnectionChange('b:e', null, ['/lib/Held Show/S01E02.mkv'], titleItemId: 'movie-b'),
            new ConnectionChange('c:e', null, ['/lib/Held Show/S01E01.mkv'], titleItemId: 'movie-a'),
        ], self::NOW - 30, ['user' => 'u', 'server' => 's']));

        $read = $this->sync()->readForScan($this->connections[0], ScanFence::everyLibrary(), self::NOW);

        self::assertSame(['/lib/Held Show' => ['movie-a', 'movie-b']], $read->titleItemIds);
    }

    /**
     * Inside a scan, a server the connection monitor holds is asked nothing for its changes, and the
     * scan's closing line names it with since when and why.
     */
    public function testAScanAsksAHeldServerNothingForItsChangesAndNamesIt(): void
    {
        $this->connections = [self::connection('jellyfin_main', 'jellyfin')];
        $this->outages = ['jellyfin_main' => new \App\Connections\Registry\ConnectionOutage('2026-12-10 19:58:00', 'Jellyfin did not answer at 127.0.0.1:8989; nothing is accepting connections there.')];
        $this->runWatch = $watch = $this->scanWatch();

        $this->sync()->readForScan($this->connections[0], ScanFence::everyLibrary(), self::NOW);

        self::assertSame([], $this->queries);
        self::assertStringStartsWith('Jellyfin was left out, so nothing was read from it, because it has been unavailable since', $watch->sentences('nothing was read from it', 'nothing was read from them'));
    }

    /**
     * On guest 1134 on 2026-12-10 a run that left a held Radarr out still asked it for its custom
     * formats, a lookup, its history, and its movies while reading the titles owed a read, and
     * wrote four error rows. The run opens the connections' run watch over its own list of the
     * connections it could not read, so the reads of owed and changed titles ask a held or failed
     * media manager nothing.
     */
    public function testTheOwedReadsOfARunAskAHeldMediaManagerNothing(): void
    {
        $this->outages = ['sonarr_main' => new \App\Connections\Registry\ConnectionOutage('2026-12-10 20:03:36', 'Sonarr did not answer at 127.0.0.1:8989; nothing is accepting connections there.')];
        $owedReads = $this->createMock(MediaManagerOwedReads::class);
        $owedReads->method('due')->willReturn(['/lib/Held Show']);
        $this->owedReads = $owedReads;
        $this->runWatch = $watch = $this->scanWatch();
        $watch->end();
        $asked = null;
        $this->sonarr->method('syncOwedTitles')->willReturnCallback(static function () use ($watch, &$asked): MediaManagerSyncStats {
            $asked = $watch->mayAsk('sonarr_main');

            return new MediaManagerSyncStats();
        });

        $outcome = $this->sync()->run(self::NOW);

        self::assertFalse($asked, 'the owed reads run inside the run\'s watch, which holds Sonarr out');
        self::assertNull($watch->notRead(), 'the run closes the watch it opened');
        self::assertStringStartsWith('Sonarr was left out, so ', $outcome->sentence());
        self::assertStringContainsString(UnbrokenTimes::in('because it has been unavailable since 2026-12-10 20:03:36.'), $outcome->sentence());
    }

    /** A media manager whose recent changes did not answer is asked nothing more by the run's owed reads. */
    public function testTheOwedReadsOfARunAskAMediaManagerThatDidNotAnswerNothing(): void
    {
        $this->storeCursor(self::NOW - 900, []);
        $this->answers[] = Result::runtimeFailure('Failed to connect')->withFailureReason(\App\Connections\Registry\ConnectionFailure::Refused);
        $owedReads = $this->createMock(MediaManagerOwedReads::class);
        $owedReads->method('due')->willReturn(['/lib/Held Show']);
        $this->owedReads = $owedReads;
        $this->runWatch = $watch = $this->scanWatch();
        $watch->end();
        $asked = null;
        $this->sonarr->method('syncOwedTitles')->willReturnCallback(static function () use ($watch, &$asked): MediaManagerSyncStats {
            $asked = $watch->mayAsk('sonarr_main');

            return new MediaManagerSyncStats();
        });

        $this->sync()->run(self::NOW);

        self::assertFalse($asked);
    }

    /** Inside a scan, a server that did not answer for its changes is named in the scan's closing line. */
    public function testAScanNamesAServerThatDidNotAnswerForItsChanges(): void
    {
        $this->connections = [self::connection('jellyfin_main', 'jellyfin')];
        $this->storeCursor(self::NOW - 900, [], 'jellyfin_main');
        $this->answers[] = Result::runtimeFailure('Failed to connect')->withFailureReason(\App\Connections\Registry\ConnectionFailure::Refused);
        $this->runWatch = $watch = $this->scanWatch();

        $this->sync()->readForScan($this->connections[0], ScanFence::everyLibrary(), self::NOW);

        self::assertSame(
            'Jellyfin did not answer, so nothing was read from it. Nothing is accepting connections at 127.0.0.1:8989.',
            $watch->sentences('nothing was read from it', 'nothing was read from them'),
        );
    }

    /**
     * A scan over selected paths hands its pass only the titles inside them. A title the changes
     * name elsewhere joins no pass, and the cursor is not saved even once the pass read its own
     * titles, so Get Recent Changes from Managers and Servers reads those changes again.
     */
    public function testAScanOverSelectedPathsReadsOnlyItsOwnTitlesAndKeepsTheCursor(): void
    {
        $this->connections = [self::connection('jellyfin_main', 'jellyfin')];
        $this->db->exec("INSERT INTO media_titles VALUES (2, '/lib/Other Show')");
        $this->db->exec("INSERT INTO media_files VALUES (4, '/lib/Other Show/S01E01.mkv', NULL)");
        $this->scanQueue->expects(self::never())->method('queue');
        $this->storeCursor(self::NOW - 900, [], 'jellyfin_main');
        $this->answers[] = Result::successWithObject(new ConnectionChangePage([
            new ConnectionChange('a:e', null, ['/lib/Held Show/S01E01.mkv'], titleItemId: 'series-9'),
            new ConnectionChange('b:e', null, ['/lib/Other Show/S01E01.mkv'], titleItemId: 'series-4'),
        ], self::NOW - 30, ['user' => 'u']));
        $sync = $this->sync();

        $read = $sync->readForScan($this->connections[0], ScanFence::selected(['/lib/Held Show']), self::NOW);
        $sync->finishScanRead($read, true);

        self::assertSame(['/lib/Held Show'], $read->titlePaths);
        self::assertSame(['/lib/Held Show' => ['series-9']], $read->titleItemIds);
        self::assertSame([['jellyfin_main', self::NOW - 900, '[]']], $this->cursorRows(), 'the cursor waits for the run that reads Other Show');

        $this->answers[] = Result::successWithObject(new ConnectionChangePage([
            new ConnectionChange('a:e', null, ['/lib/Held Show/S01E01.mkv'], titleItemId: 'series-9'),
            new ConnectionChange('b:e', null, ['/lib/Other Show/S01E01.mkv'], titleItemId: 'series-4'),
        ], self::NOW - 30, ['user' => 'u']));
        $whole = $sync->readForScan($this->connections[0], ScanFence::everyLibrary(), self::NOW);
        $sync->finishScanRead($whole, true);

        self::assertSame(['/lib/Held Show', '/lib/Other Show'], $whole->titlePaths, 'a scan of every library reads the title the first scan left out');
        self::assertSame([['jellyfin_main', self::NOW - 30, '["a:e","b:e"]']], $this->cursorRows());
    }

    /** A complete answer reads the feed up to the present, and so does a quiet one. */
    public function testAScanReadThatTakesEveryChangeIsUpToThePresent(): void
    {
        $this->connections = [self::connection('jellyfin_main', 'jellyfin')];
        $this->storeCursor(self::NOW - 900, [], 'jellyfin_main');
        $this->answers[] = Result::successWithObject(new ConnectionChangePage([new ConnectionChange('a:e', null, ['/lib/Held Show/S01E01.mkv'])], self::NOW - 30, ['user' => 'u']));
        $sync = $this->sync();

        $read = $sync->readForScan($this->connections[0], ScanFence::everyLibrary(), self::NOW);
        self::assertTrue($read->upToPresent);
        self::assertSame(['/lib/Held Show'], $read->namedTitlePaths);
        $sync->finishScanRead($read, true);
        self::assertSame([['jellyfin_main', self::NOW - 30, '["a:e"]']], $this->cursorRows());

        $quiet = $sync->readForScan($this->connections[0], ScanFence::everyLibrary(), self::NOW);
        self::assertTrue($quiet->upToPresent, 'a quiet server is read up to the present');
        self::assertSame([], $quiet->titlePaths);
    }

    /**
     * A folder the changes name that Tabularr does not hold is queued for a scan as a run of the
     * task queues it, also when it lies under the scan's own folders, because the scan reads the
     * feed after its walk, so such a folder arrived after the walk passed it.
     */
    public function testAScanQueuesAFolderItDoesNotHoldAlsoUnderItsOwnFolders(): void
    {
        $this->connections = [self::connection('jellyfin_main', 'jellyfin')];
        $this->storeCursor(self::NOW - 900, [], 'jellyfin_main');
        $this->answers[] = Result::successWithObject(new ConnectionChangePage([
            new ConnectionChange('a:e', null, ['/lib/New Show/S01E01.mkv']),
            new ConnectionChange('b:e', null, ['/lib/Scanned Show/S01E01.mkv']),
        ], self::NOW - 30, ['user' => 'u']));
        $this->scanQueue->expects(self::once())->method('queue')->with(['/lib/New Show', '/lib/Scanned Show'])->willReturn(Result::successWithInt(77));
        $sync = $this->sync();

        $read = $sync->readForScan($this->connections[0], ScanFence::selected(['/lib/Scanned Show']), self::NOW);

        self::assertSame([], $read->titlePaths, 'no title the library holds was named');
        self::assertSame([['jellyfin_main', self::NOW - 30, '["a:e","b:e"]']], $this->cursorRows(), 'with nothing to read, the cursor moves at once');
    }

    /**
     * Scans in a row that read the same changes queue a scan of a folder Tabularr does not hold
     * once, and the first scan that reads the changes queues it, also when its pass does not read
     * the titles it was handed and it keeps the cursor, because the cursor records the changes
     * whose folder was queued. On lab guest 1400 on 2026-12-17 every scan queued the next one while
     * Plex's read of a title went unanswered, 1,173 library scans of the same 5 folders in 12
     * minutes, and on guests 1429 and 1430 a scan that kept the cursor left the folder to a run of
     * Get Recent Changes from Managers and Servers up to 15 minutes later.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('mediaServerTypes')]
    public function testScansInARowQueueAFolderOnceAtTheFirstScanThatReadsItsChange(string $type): void
    {
        $key = $type . '_main';
        $this->connections = [self::connection($key, $type)];
        $this->storeCursor(self::NOW - 900, [], $key);
        $changes = [
            new ConnectionChange('a:e', self::NOW - 60, ['/lib/Held Show/S01E01.mkv'], titleItemId: 'series-9'),
            new ConnectionChange('b:e', self::NOW - 40, ['/lib/New Film/Film.mkv'], titleItemId: 'movie-7'),
        ];
        $queued = [];
        $this->scanQueue->method('queue')->willReturnCallback(static function (array $folders, array $ids) use (&$queued): Result {
            $queued[] = [$folders, $ids];

            return Result::successWithInt(80 + count($queued));
        });
        $sync = $this->sync();

        foreach ([ScanFence::everyLibrary(), ScanFence::selected(['/lib/New Film']), ScanFence::everyLibrary()] as $fence) {
            $this->answers[] = Result::successWithObject(new ConnectionChangePage($changes, self::NOW - 40, ['user' => 'u']));
            $read = $sync->readForScan($this->connections[0], $fence, self::NOW);
            $sync->finishScanRead($read, false);
        }
        self::assertSame([[['/lib/New Film'], [$key => ['/lib/New Film' => ['movie-7']]]]], $queued, 'the first scan queues the folder with its id, though it keeps the cursor, and the scans after it read the change as queued');
        self::assertSame([[$key, self::NOW - 900, '[]']], $this->cursorRows());

        $this->answers[] = Result::successWithObject(new ConnectionChangePage($changes, self::NOW - 40, ['user' => 'u']));
        $read = $sync->readForScan($this->connections[0], ScanFence::everyLibrary(), self::NOW);
        $sync->finishScanRead($read, true);
        self::assertCount(1, $queued, 'the scan that takes the changes queues nothing more');
        self::assertSame([[$key, self::NOW - 40, '["a:e","b:e"]']], $this->cursorRows());

        $this->answers[] = Result::successWithObject(new ConnectionChangePage($changes, self::NOW - 40, ['user' => 'u']));
        $read = $sync->readForScan($this->connections[0], ScanFence::selected(['/lib/New Film']), self::NOW);
        $sync->finishScanRead($read, true);
        self::assertCount(1, $queued, 'the queued scan reads the same changes as taken and queues nothing');
    }

    /**
     * A scan over selected paths whose changes name a title outside them keeps the cursor, and the
     * first such scan queues the folder the changes name at once, so the scans after it and Get
     * Recent Changes from Managers and Servers, which takes the changes, queue nothing more.
     */
    public function testScansThatKeepTheCursorForATitleOutsideThemQueueTheFolderOnce(): void
    {
        $this->connections = [self::connection('plex_main', 'plex')];
        $this->db->exec("INSERT INTO media_titles VALUES (2, '/lib/Other Show')");
        $this->db->exec("INSERT INTO media_files VALUES (4, '/lib/Other Show/S01E01.mkv', NULL)");
        $this->storeCursor(self::NOW - 900, [], 'plex_main');
        $changes = [
            new ConnectionChange('a:e', self::NOW - 60, ['/lib/Other Show/S01E01.mkv']),
            new ConnectionChange('b:e', self::NOW - 40, ['/lib/New Film/Film.mkv']),
        ];
        $queued = [];
        $this->scanQueue->method('queue')->willReturnCallback(static function (array $folders) use (&$queued): Result {
            $queued[] = $folders;

            return Result::successWithInt(90);
        });
        $this->mediaServers->method('syncScopedForPaths')->willReturn(['plex_main' => new MediaServerSyncStats()]);
        $sync = $this->sync();

        foreach (['/lib/New Film', '/lib/Held Show', '/lib/New Film'] as $folder) {
            $this->answers[] = Result::successWithObject(new ConnectionChangePage($changes, self::NOW - 40, ['user' => 'u']));
            $read = $sync->readForScan($this->connections[0], ScanFence::selected([$folder]), self::NOW);
            $sync->finishScanRead($read, true);
        }
        self::assertSame([['/lib/New Film']], $queued, 'the first scan queues the folder, though it keeps the cursor');
        self::assertSame([['plex_main', self::NOW - 900, '[]']], $this->cursorRows());

        $this->answers[] = Result::successWithObject(new ConnectionChangePage($changes, self::NOW - 40, ['user' => 'u']));
        $sync->run(self::NOW);
        self::assertSame([['/lib/New Film']], $queued, 'the run takes the changes and queues nothing more');
        self::assertSame([['plex_main', self::NOW - 40, '["a:e","b:e"]']], $this->cursorRows());
    }

    /**
     * Scans in a row whose cursor cannot be saved queue no folder, because each of them would
     * read the same changes again and queue the same folder again, which is the loop that a scan
     * which keeps the cursor would make. A database that refuses the cursor's write, such as a
     * runtime database that became read-only, refuses the write the read makes before it queues.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('mediaServerTypes')]
    public function testScansInARowWhoseCursorCannotBeSavedQueueNothing(string $type): void
    {
        $key = $type . '_main';
        $this->connections = [self::connection($key, $type)];
        $this->storeCursor(self::NOW - 900, [], $key);
        $this->refuseCursorWrites();
        $changes = [new ConnectionChange('b:e', self::NOW - 40, ['/lib/New Film/Film.mkv'], titleItemId: 'movie-7')];
        $queued = [];
        $this->scanQueue->method('queue')->willReturnCallback(static function (array $folders) use (&$queued): Result {
            $queued[] = $folders;

            return Result::successWithInt(80 + count($queued));
        });
        $sync = $this->sync();

        foreach ([ScanFence::everyLibrary(), ScanFence::selected(['/lib/New Film']), ScanFence::selected(['/lib/New Film'])] as $fence) {
            $this->answers[] = Result::successWithObject(new ConnectionChangePage($changes, self::NOW - 40, ['user' => 'u']));
            $read = $sync->readForScan($this->connections[0], $fence, self::NOW);
            $sync->finishScanRead($read, true);
        }

        self::assertSame([], $queued, 'a scan whose cursor cannot be saved queues nothing, so the scans it would queue cannot queue one another');
        self::assertSame([[$key, self::NOW - 900, '[]']], $this->cursorRows());
    }

    /**
     * Runs of Get Recent Changes from Managers and Servers whose cursor cannot be saved queue no
     * folder either, because each of them, and each scan it queued, would read the same changes
     * again and queue the same folder again.
     */
    public function testRunsWhoseCursorCannotBeSavedQueueNothing(): void
    {
        $this->connections = [self::connection('plex_main', 'plex')];
        $this->storeCursor(self::NOW - 900, [], 'plex_main');
        $this->refuseCursorWrites();
        $queued = [];
        $this->scanQueue->method('queue')->willReturnCallback(static function (array $folders) use (&$queued): Result {
            $queued[] = $folders;

            return Result::successWithInt(90);
        });
        $sync = $this->sync();

        foreach ([1, 2, 3] as $run) {
            $this->answers[] = Result::successWithObject(new ConnectionChangePage([
                new ConnectionChange('b:e', self::NOW - 40, ['/lib/New Film/Film.mkv']),
            ], self::NOW - 40, ['user' => 'u']));
            $sync->run(self::NOW + $run);
        }

        self::assertSame([], $queued);
    }

    /**
     * A folder a scan's read of a media server's changes queues carries every id the changes gave
     * it, as the same folder queued by Get Recent Changes from Managers and Servers does, so the
     * queued scan fetches the folder's title by them, because the scan that queued it took the
     * change and a search by the folder name finds nothing when the server names the title
     * otherwise.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('mediaServerTypes')]
    public function testAFolderAScanQueuesCarriesTheIdsItsChangesGaveIt(string $type): void
    {
        $key = $type . '_main';
        $this->connections = [self::connection($key, $type)];
        $this->storeCursor(self::NOW - 900, [], $key);
        $this->answers[] = Result::successWithObject(new ConnectionChangePage([
            new ConnectionChange('a:e', self::NOW - 60, ['/lib/Held Show/S01E01.mkv'], titleItemId: 'series-9'),
            new ConnectionChange('b:e', self::NOW - 50, ['/lib/New Film/Film.mkv'], titleItemId: 'movie-7'),
            new ConnectionChange('c:e', self::NOW - 40, ['/lib/New Film/Film.4k.mkv'], titleItemId: 'movie-8'),
            new ConnectionChange('d:e', self::NOW - 30, ['/lib/Other Film/Other.mkv']),
        ], self::NOW - 30, ['user' => 'u']));
        $this->scanQueue->expects(self::once())->method('queue')
            ->with(['/lib/New Film', '/lib/Other Film'], [$key => ['/lib/New Film' => ['movie-7', 'movie-8']]])
            ->willReturn(Result::successWithInt(77));
        $sync = $this->sync();

        $read = $sync->readForScan($this->connections[0], ScanFence::everyLibrary(), self::NOW);
        $sync->finishScanRead($read, true);

        self::assertSame(['series-9'], $read->titleItemIds['/lib/Held Show'] ?? [], 'the held title keeps its own id for the scan\'s pass');
    }

    /**
     * A media server's read tells the feed which of the server's folders a library path covers,
     * so Plex lists only those sections. A folder counts when one of its local paths overlaps a
     * library path, and when a library path's path on the server lies inside it, because a path
     * mapping that names only a folder deep inside a server's library maps none of the library's
     * own folder. A media manager's read lists no libraries, so it is told nothing.
     */
    public function testAMediaServersReadTellsTheFeedWhichFoldersALibraryPathCovers(): void
    {
        $this->libraryPaths = ['/lib/Kids', '/tv'];
        $this->connections = [new Connection('plex_main', 'Plex', 'plex', true, '127.0.0.1', 32400, false, '', 'key-for-a-test', '', [
            ['remote' => '/srv/movies/Kids', 'local' => '/lib/Kids'],
        ]), self::connection('sonarr_main', 'sonarr')];
        $this->storeCursor(self::NOW - 900, [], 'plex_main');
        $this->storeCursor(self::NOW - 900, []);

        $this->sync()->run(self::NOW);

        self::assertCount(2, $this->queries);
        $reads = $this->queries[0]->readsFolder;
        self::assertNotNull($reads);
        self::assertTrue($reads('/srv/movies'), 'the library path covers a part of this folder');
        self::assertTrue($reads('/srv/movies/Kids'));
        self::assertTrue($reads('/srv/movies/Kids/Cartoons'));
        self::assertTrue($reads('/tv/Anime'), 'a folder no mapping names is read as it is');
        self::assertFalse($reads('/srv/movies2'));
        self::assertFalse($reads('/srv/music'));
        self::assertNull($this->queries[1]->readsFolder);
    }

    /**
     * Scans in a row, of every library and of the folder itself, alternately, while the server
     * answers nothing, answers too slowly, answers with an error, answers a part of the changes
     * and then fails, or goes away while the scan reads the titles its changes name, queue each
     * folder once: a scan whose read of the changes failed queues nothing, and the first scan that
     * reads the changes queues the folder, whether or not it then takes them. A scan in lanes reads
     * the feed and finishes it through the same two calls, so this holds it too.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('serversThatFail')]
    public function testScansInARowWhileTheServerFailsQueueEachFolderOnce(string $type, string $failure): void
    {
        $key = $type . '_main';
        $this->connections = [self::connection($key, $type)];
        $this->storeCursor(self::NOW - 900, [], $key);
        $changes = [
            new ConnectionChange('a:e', self::NOW - 60, ['/lib/Held Show/S01E01.mkv'], titleItemId: 'series-9'),
            new ConnectionChange('b:e', self::NOW - 40, ['/lib/New Film/Film.mkv'], titleItemId: 'movie-7'),
        ];
        $page = static fn(bool $complete = true): Result => Result::successWithObject(new ConnectionChangePage($changes, self::NOW - 40, ['user' => 'u'], $complete));
        $queued = [];
        $this->scanQueue->method('queue')->willReturnCallback(static function (array $folders) use (&$queued): Result {
            $queued[] = $folders;

            return Result::successWithInt(80 + count($queued));
        });
        $sync = $this->sync();
        $failed = match ($failure) {
            'nothing' => Result::commandFailure('The server accepted the request and sent nothing before the request timed out.'),
            'slowly' => self::timedOut(),
            'error' => Result::commandFailure('The server answered 500.'),
            default => null,
        };

        foreach ([ScanFence::everyLibrary(), ScanFence::selected(['/lib/New Film']), ScanFence::everyLibrary(), ScanFence::selected(['/lib/Held Show'])] as $index => $fence) {
            $titlesRead = true;
            if ($failure === 'a part and then fails' && $index === 0) {
                // The first part names only the held title, and the read that goes on fails.
                $this->answers[] = Result::successWithObject(new ConnectionChangePage([$changes[0]], null, ['user' => 'u', 'part' => '1'], false));
            } elseif ($failure === 'a part and then fails') {
                $this->answers[] = Result::commandFailure('The server went away in the middle of the read.');
            } elseif ($failed !== null) {
                $this->answers[] = $failed;
            } else {
                $this->answers[] = $page();
                $titlesRead = false;
            }
            $read = $sync->readForScan($this->connections[0], $fence, self::NOW + $index);
            $sync->finishScanRead($read, $titlesRead);
        }
        self::assertSame(
            $failure === 'goes away while its titles are read' ? [['/lib/New Film']] : [],
            $queued,
            'a scan that read the changes queued the folder once, and a scan that read none queued nothing',
        );

        foreach ([ScanFence::everyLibrary(), ScanFence::selected(['/lib/New Film']), ScanFence::everyLibrary()] as $index => $fence) {
            $this->answers[] = $page();
            $read = $sync->readForScan($this->connections[0], $fence, self::NOW + 10 + $index);
            $sync->finishScanRead($read, true);
        }
        self::assertSame([['/lib/New Film']], $queued, 'the folder was queued once, and the scans after it read the changes as queued or taken');
    }

    /** @return iterable<string, array{string, string}> */
    public static function serversThatFail(): iterable
    {
        foreach (['plex', 'jellyfin', 'emby'] as $type) {
            foreach (['nothing', 'slowly', 'error', 'a part and then fails', 'goes away while its titles are read'] as $failure) {
                yield sprintf('%s answers %s', $type, $failure) => [$type, $failure];
            }
        }
    }

    /**
     * Two folders whose changes name each other, each read by a scan of its own folder in turn,
     * queue each other once, because the first scan that takes the changes queues both and the
     * other scan reads them as taken.
     */
    public function testTwoFoldersWhoseChangesNameEachOtherQueueEachOtherOnce(): void
    {
        $this->connections = [self::connection('plex_main', 'plex')];
        $this->storeCursor(self::NOW - 900, [], 'plex_main');
        $changes = [
            new ConnectionChange('a:e', self::NOW - 50, ['/lib/Film A/A.mkv'], titleItemId: 'movie-1'),
            new ConnectionChange('b:e', self::NOW - 40, ['/lib/Film B/B.mkv'], titleItemId: 'movie-2'),
        ];
        $queued = [];
        $this->scanQueue->method('queue')->willReturnCallback(static function (array $folders) use (&$queued): Result {
            $queued[] = $folders;

            return Result::successWithInt(80 + count($queued));
        });
        $sync = $this->sync();

        foreach (['/lib/Film A', '/lib/Film B', '/lib/Film A', '/lib/Film B'] as $index => $folder) {
            $this->answers[] = Result::successWithObject(new ConnectionChangePage($changes, self::NOW - 40, ['user' => 'u']));
            $read = $sync->readForScan($this->connections[0], ScanFence::selected([$folder]), self::NOW + $index);
            $sync->finishScanRead($read, true);
        }

        self::assertSame([['/lib/Film A', '/lib/Film B']], $queued);
    }

    /**
     * A change the server makes again to a folder already queued, a change with a new key, queues
     * the folder once more, because the server saved the item again, and a read after it queues
     * nothing.
     */
    public function testANewChangeOfAQueuedFolderQueuesItOnceMore(): void
    {
        $this->connections = [self::connection('plex_main', 'plex')];
        $this->storeCursor(self::NOW - 900, [], 'plex_main');
        $held = new ConnectionChange('a:e', self::NOW - 60, ['/lib/Held Show/S01E01.mkv']);
        $first = new ConnectionChange('7:' . (self::NOW - 40), self::NOW - 40, ['/lib/New Film/Film.mkv']);
        $again = new ConnectionChange('7:' . (self::NOW - 20), self::NOW - 20, ['/lib/New Film/Film.mkv']);
        $queued = [];
        $this->scanQueue->method('queue')->willReturnCallback(static function (array $folders) use (&$queued): Result {
            $queued[] = $folders;

            return Result::successWithInt(80 + count($queued));
        });
        $sync = $this->sync();

        foreach ([[$held, $first], [$held, $first, $again], [$held, $first, $again]] as $index => $changes) {
            $this->answers[] = Result::successWithObject(new ConnectionChangePage($changes, self::NOW - 20, ['user' => 'u']));
            $read = $sync->readForScan($this->connections[0], ScanFence::everyLibrary(), self::NOW + $index);
            $sync->finishScanRead($read, false);
        }

        self::assertSame([['/lib/New Film'], ['/lib/New Film']], $queued);
    }

    /**
     * A read that queued a folder and then could not record its changes in the cursor, as a worker
     * killed between the two leaves it, lost no folder, and the next read queues the folder once
     * more and records it, so the read after that queues nothing.
     */
    public function testAFolderWhoseChangesWereNotRecordedIsQueuedOnceMoreByTheNextRead(): void
    {
        $this->connections = [self::connection('jellyfin_main', 'jellyfin')];
        $this->storeCursor(self::NOW - 900, [], 'jellyfin_main');
        $changes = [
            new ConnectionChange('a:e', null, ['/lib/Held Show/S01E01.mkv']),
            new ConnectionChange('b:e', null, ['/lib/New Film/Film.mkv'], titleItemId: 'movie-7'),
        ];
        $queued = [];
        $this->scanQueue->method('queue')->willReturnCallback(function (array $folders) use (&$queued): Result {
            $queued[] = $folders;
            if (count($queued) === 1) {
                $this->refuseCursorWrites();
            }

            return Result::successWithInt(80 + count($queued));
        });
        $sync = $this->sync();

        foreach ([0, 1, 2] as $index) {
            $this->answers[] = Result::successWithObject(new ConnectionChangePage($changes, self::NOW - 30, ['user' => 'u']));
            $read = $sync->readForScan($this->connections[0], ScanFence::everyLibrary(), self::NOW + $index);
            $sync->finishScanRead($read, false);
            $this->allowCursorWrites();
        }

        self::assertSame([['/lib/New Film'], ['/lib/New Film']], $queued);
        self::assertSame([['jellyfin_main', self::NOW - 900, '[]']], $this->cursorRows());
    }

    /**
     * The cursor keeps the keys of the changes whose folder was queued apart from the state the
     * feed keeps, so the feed never sees them, and drops them once a read takes those changes,
     * because no later read lists them again.
     */
    public function testTheQueuedChangesAreKeptApartFromTheFeedsStateAndDroppedOnceTaken(): void
    {
        $this->connections = [self::connection('plex_main', 'plex')];
        $this->storeCursor(self::NOW - 900, [], 'plex_main');
        $changes = [
            new ConnectionChange('a:e', self::NOW - 60, ['/lib/Held Show/S01E01.mkv']),
            new ConnectionChange('b:e', self::NOW - 40, ['/lib/New Film/Film.mkv']),
        ];
        $this->scanQueue->method('queue')->willReturn(Result::successWithInt(81));
        $sync = $this->sync();

        $this->answers[] = Result::successWithObject(new ConnectionChangePage($changes, self::NOW - 40, ['user' => 'u']));
        $sync->finishScanRead($sync->readForScan($this->connections[0], ScanFence::everyLibrary(), self::NOW), false);
        self::assertSame('{"' . ConnectionChangeCursor::QUEUED_SCANS . '":"{\"b:e\":' . (self::NOW - 40) . '}"}', $this->cursorState('plex_main'));

        $this->answers[] = Result::successWithObject(new ConnectionChangePage($changes, self::NOW - 40, ['user' => 'u']));
        $sync->finishScanRead($sync->readForScan($this->connections[0], ScanFence::everyLibrary(), self::NOW + 1), true);
        self::assertSame([], $this->queries[1]->state, 'the feed never sees the queued changes');
        self::assertSame('{"user":"u"}', $this->cursorState('plex_main'), 'a read that takes the changes drops them');
    }

    /**
     * A folder that Get Recent Changes from Managers and Servers queued while a scan read the same
     * server is not queued again once the scan saves its cursor, because the scan's save keeps the
     * changes another read recorded that it did not take itself.
     */
    public function testAFolderARunQueuedWhileAScanReadTheSameServerIsNotQueuedAgain(): void
    {
        $this->connections = [self::connection('plex_main', 'plex')];
        $this->storeCursor(self::NOW - 900, [], 'plex_main');
        $held = new ConnectionChange('a:e', self::NOW - 60, ['/lib/Held Show/S01E01.mkv']);
        $newFilm = new ConnectionChange('b:e', self::NOW - 40, ['/lib/New Film/Film.mkv']);
        $laterFilm = new ConnectionChange('c:e', self::NOW - 10, ['/lib/Later Film/Film.mkv']);
        $queued = [];
        $this->scanQueue->method('queue')->willReturnCallback(static function (array $folders) use (&$queued): Result {
            $queued[] = $folders;

            return Result::successWithInt(80 + count($queued));
        });
        $failed = new MediaServerSyncStats();
        $failed->incrementPagesFailed();
        $this->mediaServers->method('syncScopedForPaths')->willReturn(['plex_main' => $failed]);
        $sync = $this->sync();

        $this->answers[] = Result::successWithObject(new ConnectionChangePage([$held, $newFilm], self::NOW - 40, ['user' => 'u']));
        $scan = $sync->readForScan($this->connections[0], ScanFence::everyLibrary(), self::NOW);
        $this->answers[] = Result::successWithObject(new ConnectionChangePage([$held, $newFilm, $laterFilm], self::NOW - 10, ['user' => 'u']));
        $sync->run(self::NOW + 5);
        $sync->finishScanRead($scan, true);
        self::assertSame([['/lib/New Film'], ['/lib/Later Film']], $queued);
        self::assertSame([['plex_main', self::NOW - 40, '["a:e","b:e"]']], $this->cursorRows());

        $this->answers[] = Result::successWithObject(new ConnectionChangePage([$laterFilm], self::NOW - 10, ['user' => 'u']));
        $sync->finishScanRead($sync->readForScan($this->connections[0], ScanFence::everyLibrary(), self::NOW + 10), false);
        self::assertSame([['/lib/New Film'], ['/lib/Later Film']], $queued, 'the change the run recorded is still recorded');
    }

    /**
     * A run and a scan whose reads of the same server overlap, so both list a change before either
     * queued its folder, queue the folder once, because the read that answers second asks the
     * stored record whether the first queued it, rather than trusting the record as it stood when
     * its own read began, which a run's read of up to ten minutes holds for that long.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('overlappingReaders')]
    public function testARunAndAScanWhoseReadsOverlapQueueAFolderOnce(bool $scanAnswersFirst): void
    {
        $this->connections = [self::connection('plex_main', 'plex')];
        $this->storeCursor(self::NOW - 900, [], 'plex_main');
        $newFilm = new ConnectionChange('b:e', self::NOW - 40, ['/lib/New Film/Film.mkv']);
        $queued = [];
        $this->scanQueue->method('queue')->willReturnCallback(static function (array $folders) use (&$queued): Result {
            $queued[] = $folders;

            return Result::successWithInt(80 + count($queued));
        });
        $sync = $this->sync();
        $page = static fn(): Result => Result::successWithObject(new ConnectionChangePage([$newFilm], self::NOW - 40, ['user' => 'u']));
        $this->answers = [$page(), $page()];
        $scan = fn(): null => $sync->finishScanRead($sync->readForScan($this->connections[0], ScanFence::everyLibrary(), self::NOW), true);
        $run = static fn(): RecentChangesOutcome => $sync->run(self::NOW);
        // The reader that asks first answers second, because the other reader's whole read, its
        // queue and its record included, happens while the first one's request is in flight.
        $this->onQuery = function () use ($scanAnswersFirst, $scan, $run): void {
            $this->onQuery = null;
            $scanAnswersFirst ? $scan() : $run();
        };

        $scanAnswersFirst ? $run() : $scan();

        self::assertSame([['/lib/New Film']], $queued);
    }

    /**
     * A record that holds the most changes it keeps drops the oldest when a read records one more,
     * and a later read that lists a dropped change queues its folder once more, records it again,
     * and the read after it queues nothing, so a full record costs one more scan of a folder and
     * never a scan at every read.
     */
    public function testAFullRecordDropsItsOldestChangeWhoseFolderTheNextReadQueuesOnceMore(): void
    {
        $this->connections = [self::connection('plex_main', 'plex')];
        $this->storeCursor(self::NOW - 900, [], 'plex_main');
        $full = [];
        for ($index = 0; $index < ConnectionChangeCursor::QUEUED_SCANS_KEPT; $index++) {
            $full['old:' . $index] = self::NOW - 100;
        }
        $statement = $this->db->prepare("UPDATE runtime.connection_change_cursors SET state_json = :state WHERE connection_config_key = 'plex_main'");
        self::assertNotFalse($statement);
        $statement->bindValue(':state', (string) json_encode([ConnectionChangeCursor::QUEUED_SCANS => (string) json_encode($full)]), SQLITE3_TEXT);
        self::assertNotFalse($statement->execute());
        $held = new ConnectionChange('a:e', self::NOW - 60, ['/lib/Held Show/S01E01.mkv']);
        $oldest = new ConnectionChange('old:0', self::NOW - 100, ['/lib/Old Film/Film.mkv']);
        $newFilm = new ConnectionChange('new:1', self::NOW - 40, ['/lib/New Film/Film.mkv']);
        $queued = [];
        $this->scanQueue->method('queue')->willReturnCallback(static function (array $folders) use (&$queued): Result {
            $queued[] = $folders;

            return Result::successWithInt(80 + count($queued));
        });
        $sync = $this->sync();

        foreach ([[$held, $oldest, $newFilm], [$held, $oldest, $newFilm], [$held, $oldest, $newFilm]] as $index => $changes) {
            $this->answers[] = Result::successWithObject(new ConnectionChangePage($changes, self::NOW - 40, ['user' => 'u']));
            $sync->finishScanRead($sync->readForScan($this->connections[0], ScanFence::everyLibrary(), self::NOW + $index), false);
        }

        self::assertSame([['/lib/New Film'], ['/lib/Old Film']], $queued);
        $found = (new ConnectionChangeCursorRepository($this->databaseOf(), self::createStub(LoggerInterface::class), new SqliteRunnerFactory()))->find('plex_main')->getValue();
        self::assertNotNull($found);
        self::assertCount(ConnectionChangeCursor::QUEUED_SCANS_KEPT, $found->queued);
        self::assertArrayHasKey('old:0', $found->queued);
        self::assertArrayHasKey('new:1', $found->queued);
    }

    /**
     * A server that answers nothing holds no folder another server's changes name: a run and a scan
     * whose read of Plex runs out of time queue at once the folder Emby's changes name, with Emby's
     * id, and the reads after them, while Plex still answers nothing, queue it no more.
     */
    public function testASilentServerHoldsNoFolderAnotherServersChangesName(): void
    {
        $this->connections = [self::connection('plex_main', 'plex'), self::connection('emby_main', 'emby')];
        $this->storeCursor(self::NOW - 900, [], 'plex_main');
        $this->storeCursor(self::NOW - 900, [], 'emby_main');
        $queued = [];
        $this->scanQueue->method('queue')->willReturnCallback(static function (array $folders, array $ids) use (&$queued): Result {
            $queued[] = [$folders, $ids];

            return Result::successWithInt(80 + count($queued));
        });
        $silent = static fn(): Result => Result::runtimeFailure('Operation timed out after 30001 milliseconds.')->withFailureReason(ConnectionFailure::NoAnswer);
        $emby = static fn(): Result => Result::successWithObject(new ConnectionChangePage([
            new ConnectionChange('7720:e', null, ['/lib/New Film/Film.mkv'], titleItemId: '7720'),
        ], self::NOW - 30, ['user' => 'u']));
        $sync = $this->sync();

        $this->answers = [$silent(), $emby()];
        $sync->run(self::NOW);
        self::assertSame([[['/lib/New Film'], ['emby_main' => ['/lib/New Film' => ['7720']]]]], $queued, 'the run');

        $this->answers = [$silent(), $emby(), $silent(), $emby()];
        foreach ($this->connections as $connection) {
            $sync->finishScanRead($sync->readForScan($connection, ScanFence::everyLibrary(), self::NOW + 60), false);
        }
        $sync->run(self::NOW + 120);
        self::assertCount(1, $queued, 'the scan and the run after it');
    }

    /** The line about folders an earlier read queued says in a whole sentence that this read does not queue them again. */
    public function testTheLineAboutFoldersAnEarlierReadQueuedIsAWholeSentence(): void
    {
        $this->connections = [self::connection('plex_main', 'plex')];
        $this->storeCursor(self::NOW - 900, [], 'plex_main');
        $this->scanQueue->method('queue')->willReturn(Result::successWithInt(81));
        $held = new ConnectionChange('a:e', self::NOW - 60, ['/lib/Held Show/S01E01.mkv']);
        $sync = $this->sync();

        foreach ([[new ConnectionChange('b:e', self::NOW - 40, ['/lib/New Film/Film.mkv'])], [new ConnectionChange('c:e', self::NOW - 30, ['/lib/Other Film/Film.mkv'])]] as $index => $new) {
            foreach ([0, 1] as $again) {
                $this->answers[] = Result::successWithObject(new ConnectionChangePage([$held, ...($index === 0 ? $new : [new ConnectionChange('b:e', self::NOW - 40, ['/lib/New Film/Film.mkv']), ...$new])], self::NOW - 30, ['user' => 'u']));
                $sync->finishScanRead($sync->readForScan($this->connections[0], ScanFence::everyLibrary(), self::NOW + $index * 2 + $again), false);
            }
        }

        self::assertContains('The recent changes of Plex name 1 folder whose scan an earlier read queued for the same changes, so this read does not queue it again.', $this->verbose);
        self::assertContains('The recent changes of Plex name 2 folders whose scan an earlier read queued for the same changes, so this read queues none of them again.', $this->verbose);
    }

    private function databaseOf(): MainDatabase
    {
        $database = self::createStub(MainDatabase::class);
        $database->method('getDb')->willReturn($this->db);

        return $database;
    }

    /**
     * A run whose read of a server runs out of time, or fails after reads that ran out of time,
     * saves the cursor without dropping a change a scan recorded while the run's request was in
     * flight, so the next read does not queue that folder again.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('runsThatSaveAfterAFailedRead')]
    public function testARunWhoseReadFailsKeepsWhatAScanRecordedMeanwhile(int $timedOutBefore, bool $timesOut): void
    {
        $this->connections = [self::connection('plex_main', 'plex')];
        $this->storeCursor(self::NOW - 900, [], 'plex_main');
        if ($timedOutBefore > 0) {
            $this->db->exec("UPDATE runtime.connection_change_cursors SET state_json = '" . json_encode([ConnectionChangeCursor::TIMED_OUT_READS => (string) $timedOutBefore]) . "'");
        }
        $held = new ConnectionChange('a:e', self::NOW - 60, ['/lib/Held Show/S01E01.mkv']);
        $newFilm = new ConnectionChange('b:e', self::NOW - 40, ['/lib/New Film/Film.mkv']);
        $queued = [];
        $this->scanQueue->method('queue')->willReturnCallback(static function (array $folders) use (&$queued): Result {
            $queued[] = $folders;

            return Result::successWithInt(80 + count($queued));
        });
        $sync = $this->sync();
        $page = static fn(): Result => Result::successWithObject(new ConnectionChangePage([$held, $newFilm], self::NOW - 40, ['user' => 'u']));
        // The scan's read, which keeps the cursor, happens while the run's request is in flight.
        $this->answers = [$page(), $timesOut
            ? Result::commandFailure('The answer took too long.')->withFailureReason(TransferFailure::TimeLimit)
            : Result::runtimeFailure('Failed to connect')->withFailureReason(ConnectionFailure::Refused)];
        $this->onQuery = function () use ($sync): void {
            $this->onQuery = null;
            $sync->finishScanRead($sync->readForScan($this->connections[0], ScanFence::everyLibrary(), self::NOW), false);
        };
        $sync->run(self::NOW + 5);

        $this->answers = [$page()];
        $sync->finishScanRead($sync->readForScan($this->connections[0], ScanFence::everyLibrary(), self::NOW + 10), false);

        self::assertSame([['/lib/New Film']], $queued);
    }

    /**
     * A run whose read runs out of time, or fails after reads that ran out of time, while a scan
     * of the same server takes the changes in and saves the cursor, keeps the cursor where the
     * scan saved it, so the next read does not list the change again and queue its folder a
     * second time. A run that moves the cursor an hour back after reads that ran out of time in a
     * row is left out, because that move reads the hour again by design.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('runsThatKeepTheCursorAfterAFailedRead')]
    public function testARunWhoseReadFailsKeepsTheCursorAScanSavedMeanwhile(int $timedOutBefore, bool $timesOut): void
    {
        $this->connections = [self::connection('plex_main', 'plex')];
        $this->storeCursor(self::NOW - 900, [], 'plex_main');
        if ($timedOutBefore > 0) {
            $this->db->exec("UPDATE runtime.connection_change_cursors SET state_json = '" . json_encode([ConnectionChangeCursor::TIMED_OUT_READS => (string) $timedOutBefore]) . "'");
        }
        $newFilm = new ConnectionChange('b:e', self::NOW - 40, ['/lib/New Film/Film.mkv']);
        $queued = [];
        $this->scanQueue->method('queue')->willReturnCallback(static function (array $folders) use (&$queued): Result {
            $queued[] = $folders;

            return Result::successWithInt(80 + count($queued));
        });
        $sync = $this->sync();
        $page = static fn(): Result => Result::successWithObject(new ConnectionChangePage([$newFilm], self::NOW - 40, ['user' => 'u']));
        // The scan's read, which takes the change and saves the cursor, happens while the run's
        // request is in flight.
        $this->answers = [$page(), $timesOut
            ? Result::commandFailure('The answer took too long.')->withFailureReason(TransferFailure::TimeLimit)
            : Result::runtimeFailure('Failed to connect')->withFailureReason(ConnectionFailure::Refused)];
        $this->onQuery = function () use ($sync): void {
            $this->onQuery = null;
            $sync->finishScanRead($sync->readForScan($this->connections[0], ScanFence::everyLibrary(), self::NOW), true);
        };
        $sync->run(self::NOW + 5);
        self::assertSame([['plex_main', self::NOW - 40, '["b:e"]']], $this->cursorRows(), 'the cursor stays where the scan saved it');

        $this->answers = [$page()];
        $sync->finishScanRead($sync->readForScan($this->connections[0], ScanFence::everyLibrary(), self::NOW + 10), true);

        self::assertSame([['/lib/New Film']], $queued);
    }

    /** @return array<string, array{int, bool}> */
    public static function runsThatKeepTheCursorAfterAFailedRead(): array
    {
        return [
            'the first read that runs out of time' => [0, true],
            'a read that fails after one that ran out of time' => [1, false],
        ];
    }

    /** @return array<string, array{int, bool}> */
    public static function runsThatSaveAfterAFailedRead(): array
    {
        return [
            'the first read that runs out of time' => [0, true],
            'the read that runs out of time again and moves the cursor' => [SettingsRegistry::RECENT_CHANGES_TIMED_OUT_READS_BEFORE_MOVE - 1, true],
            'a read that fails after one that ran out of time' => [1, false],
        ];
    }

    /** @return array<string, array{bool}> */
    public static function overlappingReaders(): array
    {
        return ['the scan answers first' => [true], 'the run answers first' => [false]];
    }

    /** A scan's line about what it read counts one folder and many folders in whole sentences. */
    public function testAScansLineCountsTheFoldersItsChangesName(): void
    {
        $this->connections = [self::connection('emby_main', 'emby')];
        $this->storeCursor(self::NOW - 900, [], 'emby_main');
        $this->scanQueue->method('queue')->willReturn(Result::successWithInt(81));
        $this->answers[] = Result::successWithObject(new ConnectionChangePage([
            new ConnectionChange('b:e', null, ['/lib/New Film/Film.mkv'], titleItemId: 'movie-7'),
        ], self::NOW - 30, ['user' => 'u']));

        $this->sync()->readForScan($this->connections[0], ScanFence::everyLibrary(), self::NOW);

        self::assertContains('A scan read 1 recent change of Emby up to the present: 0 titles to read in the scan, and 1 folder that Tabularr does not hold.', $this->verbose);
    }

    /** The runtime database takes writes of a cursor again. */
    private function allowCursorWrites(): void
    {
        foreach (['insert', 'update'] as $what) {
            $this->db->exec('DROP TRIGGER IF EXISTS runtime.refuse_cursor_' . $what);
        }
    }

    /** The runtime database refuses every write of a cursor from here on, as a read-only file does. */
    private function refuseCursorWrites(): void
    {
        foreach (['INSERT', 'UPDATE'] as $what) {
            $this->db->exec(sprintf(
                "CREATE TRIGGER runtime.refuse_cursor_%s BEFORE %s ON connection_change_cursors BEGIN SELECT RAISE(ABORT, 'attempt to write a readonly database'); END",
                strtolower($what),
                $what,
            ));
        }
    }

    /** @return array<string, array{string}> */
    public static function mediaServerTypes(): array
    {
        return ['Plex' => ['plex'], 'Jellyfin' => ['jellyfin'], 'Emby' => ['emby']];
    }

    /**
     * A folder a media server named that Tabularr does not hold is queued with every id the
     * server's changes gave it, so the queued scan fetches its title by them, because the change
     * is taken and a search by the folder's name finds nothing when the server names the title
     * otherwise.
     */
    public function testAFolderAMediaServerNamedIsQueuedWithTheIdsItsChangesGaveIt(): void
    {
        $this->connections = [self::connection('jellyfin_main', 'jellyfin')];
        $this->storeCursor(self::NOW - 900, [], 'jellyfin_main');
        $this->answers[] = Result::successWithObject(new ConnectionChangePage([
            new ConnectionChange('a:e', null, ['/lib/New Film/Film.mkv'], [], 'movie-7'),
            new ConnectionChange('b:e', null, ['/lib/New Film/Film.4k.mkv'], [], 'movie-8'),
            new ConnectionChange('c:e', null, ['/lib/Other Film/Other.mkv']),
        ], self::NOW - 30, ['user' => 'u']));
        $this->scanQueue->expects(self::once())->method('queue')
            ->with(['/lib/New Film', '/lib/Other Film'], ['jellyfin_main' => ['/lib/New Film' => ['movie-7', 'movie-8']]])
            ->willReturn(Result::successWithInt(77));

        $outcome = $this->sync()->run(self::NOW);

        self::assertSame(77, $outcome->scanJobId);
    }

    /** A media manager's ids are its own and no media server's, so a folder it named is queued with none. */
    public function testAFolderAMediaManagerNamedIsQueuedWithNoIds(): void
    {
        $this->storeCursor(self::NOW - 900, []);
        $this->answers[] = Result::successWithObject(new ConnectionChangePage([
            new ConnectionChange('42', self::NOW - 60, ['/lib/New Show/S01E01.mkv'], [], '12'),
        ]));
        $this->scanQueue->expects(self::once())->method('queue')->with(['/lib/New Show'], [])->willReturn(Result::successWithInt(77));

        self::assertSame(77, $this->sync()->run(self::NOW)->scanJobId);
    }

    /** A queue that refuses the folders keeps the cursor, so the next reader queues them again. */
    public function testAScanWhoseQueueRefusesTheFoldersKeepsTheCursor(): void
    {
        $this->connections = [self::connection('jellyfin_main', 'jellyfin')];
        $this->storeCursor(self::NOW - 900, [], 'jellyfin_main');
        $this->answers[] = Result::successWithObject(new ConnectionChangePage([
            new ConnectionChange('a:e', null, ['/lib/New Show/S01E01.mkv']),
            new ConnectionChange('b:e', null, ['/lib/Held Show/S01E01.mkv']),
        ], self::NOW - 30, ['user' => 'u']));
        $this->scanQueue->method('queue')->willReturn(Result::databaseFailure('locked'));
        $sync = $this->sync();

        $read = $sync->readForScan($this->connections[0], ScanFence::selected(['/lib/Held Show']), self::NOW);
        $sync->finishScanRead($read, true);

        self::assertSame(['/lib/Held Show'], $read->titlePaths, 'the titles still join the scan');
        self::assertSame([['jellyfin_main', self::NOW - 900, '[]']], $this->cursorRows());
    }

    /**
     * A server that saved most of what it holds again is left to the task, which reads its
     * libraries once, so the scan takes no title from it and moves no cursor.
     */
    public function testAScanLeavesAServerThatSavedMostOfWhatItHoldsToTheTask(): void
    {
        $this->connections = [self::connection('jellyfin_main', 'jellyfin')];
        $this->libraryPaths = ['/lib'];
        $this->storeCursor(self::NOW - 900, [], 'jellyfin_main');
        $this->answers[] = Result::successWithObject(new ConnectionChangePage([], self::NOW - 20, ['user' => 'u'], true, new SavedLibraries(1800, 2200, ['TV Shows' => ['/lib']])));
        $this->mediaServers->expects(self::never())->method('syncScopedForPaths');
        $sync = $this->sync();

        $read = $sync->readForScan($this->connections[0], ScanFence::everyLibrary(), self::NOW);
        $sync->finishScanRead($read, true);

        self::assertFalse($read->upToPresent);
        self::assertSame([], $read->titlePaths);
        self::assertSame([['jellyfin_main', self::NOW - 900, '[]']], $this->cursorRows());
    }

    /** A first read asks nothing, so it places the cursor and is not the present. */
    public function testAScansFirstReadPlacesTheCursorAndIsNotThePresent(): void
    {
        $this->connections = [self::connection('jellyfin_main', 'jellyfin')];

        $read = $this->sync()->readForScan($this->connections[0], ScanFence::everyLibrary(), self::NOW);

        self::assertCount(0, $this->queries);
        self::assertFalse($read->upToPresent);
        self::assertSame([['jellyfin_main', self::NOW - 3600, '[]']], $this->cursorRows());
    }

    /** The read asks for no page past its limit of about 30 seconds, and a part it stopped is not the present. */
    public function testAScanReadStopsAtItsLimit(): void
    {
        $this->connections = [self::connection('jellyfin_main', 'jellyfin')];
        $this->storeCursor(self::NOW - 900, [], 'jellyfin_main');
        $asked = [];
        $this->onQuery = function (ConnectionChangeQuery $query) use (&$asked): void {
            $asked[] = $query->mayReadMore(0);
            $this->clock->advance(SettingsRegistry::RECENT_CHANGES_SCAN_READ_LIMIT_SECONDS + 1.0);
            $asked[] = $query->mayReadMore(0);
        };
        $this->answers[] = Result::successWithObject(new ConnectionChangePage([new ConnectionChange('a:e', null, ['/lib/Held Show/S01E01.mkv'])], null, ['user' => 'u', 'resume_start' => '500'], false));

        $read = $this->sync()->readForScan($this->connections[0], ScanFence::everyLibrary(), self::NOW);

        self::assertSame([true, false], $asked);
        self::assertSame(30, SettingsRegistry::RECENT_CHANGES_SCAN_READ_LIMIT_SECONDS);
        self::assertFalse($read->upToPresent);
        self::assertSame(['/lib/Held Show'], $read->titlePaths, 'the part it read still joins the scan');
    }

    /** A paused server is not read, and its cursor stays where it was. */
    public function testAScanReadsNoPausedServer(): void
    {
        $this->connections = [self::connection('jellyfin_main', 'jellyfin')];
        $this->storeCursor(self::NOW - 900, [], 'jellyfin_main');
        $this->paused['jellyfin_main'] = 'it was moved';

        $read = $this->sync()->readForScan($this->connections[0], ScanFence::everyLibrary(), self::NOW);

        self::assertCount(0, $this->queries);
        self::assertFalse($read->upToPresent);
        self::assertSame([], $read->titlePaths);
    }

    private function sync(): RecentChangesSync
    {
        $registry = self::createStub(ConnectionRegistry::class);
        $registry->method('getEnabledConnections')->willReturnCallback(fn(): array => $this->connections);
        $registry->method('buildConnectionBaseUrl')->willReturn('http://127.0.0.1:8989');
        $feed = new class ($this) implements ConnectionChangeFeed {
            public function __construct(private readonly RecentChangesSyncTest $test) {}

            public function types(): array
            {
                return ['sonarr', 'plex', 'jellyfin', 'emby'];
            }

            public function changesSince(Connection $connection, ConnectionChangeQuery $query): Result
            {
                return $this->test->answer($query);
            }
        };
        $database = self::createStub(MainDatabase::class);
        $database->method('getDb')->willReturn($this->db);
        $logger = self::createStub(LoggerInterface::class);
        $logger->method('verbose')->willReturnCallback(function (string $message): void {
            $this->verbose[] = $message;
        });
        $titles = self::createStub(TitlePathResolver::class);
        $titles->method('getTitlePath')->willReturnCallback(static function (string $path): string {
            $parts = explode('/', $path);
            return in_array($parts[1] ?? '', ['lib', 'tv'], true) && isset($parts[2], $parts[3]) ? '/' . $parts[1] . '/' . $parts[2] : '';
        });
        $libraries = self::createStub(LibraryRegistry::class);
        $libraries->method('getLibraries')->willReturnCallback(fn(): array => array_map(
            static fn(string $path): Library => new Library(basename($path), basename($path), '', [new LibraryPath($path, 'series', 1, null, false)]),
            $this->libraryPaths,
        ));

        return new RecentChangesSync(
            $registry,
            $feeds = new ConnectionChangeFeeds(['sonarr' => $feed, 'plex' => $feed, 'jellyfin' => $feed, 'emby' => $feed]),
            new FeedConnections($registry, $feeds),
            new class ($this, $database, $logger, new SqliteRunnerFactory()) extends ConnectionChangeCursorRepository {
                public function __construct(private readonly RecentChangesSyncTest $test, MainDatabase $database, LoggerInterface $logger, SqliteRunnerFactory $factory)
                {
                    parent::__construct($database, $logger, $factory);
                }

                public function find(string $connectionKey): Result
                {
                    $found = parent::find($connectionKey);
                    $this->test->cursorRead();

                    return $found;
                }
            },
            new RecentChangeTargetRepository($database, $logger, new SqliteRunnerFactory()),
            $titles,
            $libraries,
            new MediaManagerScanSyncs(['sonarr' => $this->sonarr]),
            $this->owedReads,
            $this->mediaServers,
            $this->scanQueue,
            $this->pauseOf(),
            $this->serverWaits,
            new ResultHandler($logger),
            $logger,
            $this->clock,
            ConnectionReaches::with(self::createStub(ConnectionHealthLedger::class), self::createStub(Config::class), $this->outages),
            new \App\Library\RecentChanges\OwedRecentChangesReads($database, $logger, new SqliteRunnerFactory(), new \App\Library\Owed\OwedWorkLedger($database, $logger, new SqliteRunnerFactory())),
            $this->runWatch,
        );
    }

    /** A scan's watch over these connections, holding the outages the test set. */
    private function scanWatch(): \App\Connections\Registry\ConnectionRunWatch
    {
        $registry = self::createStub(ConnectionRegistry::class);
        $registry->method('getConnection')->willReturnCallback(fn(string $key): ?Connection => array_values(array_filter($this->connections, static fn(Connection $c): bool => $c->id === $key))[0] ?? null);
        $watch = new \App\Connections\Registry\ConnectionRunWatch(
            ConnectionReaches::with(self::createStub(ConnectionHealthLedger::class), self::createStub(Config::class), $this->outages),
            $registry,
        );
        $watch->begin();

        return $watch;
    }

    private function pauseOf(): \App\MediaServer\MediaServerPause
    {
        $pause = self::createStub(\App\MediaServer\MediaServerPause::class);
        $pause->method('reasonForKey')->willReturnCallback(fn(string $key): string => $this->paused[$key] ?? '');

        return $pause;
    }

    /** @return Result<ConnectionChangePage> */
    public function answer(ConnectionChangeQuery $query): Result
    {
        $this->queries[] = $query;
        if ($this->onQuery !== null) {
            ($this->onQuery)($query);
        }

        return array_shift($this->answers) ?? Result::successWithObject(new ConnectionChangePage([]));
    }

    /**
     * A server that gives a run no answer is owed a read, and the run's line says Tabularr reads it
     * once it answers, which a run the connection monitor starts does. A run that then reads its
     * changes settles the debt, and a server that answered something Tabularr could not use is owed
     * nothing, because the monitor sees it answer at once.
     */
    public function testAServerThatGivesNoAnswerIsOwedAReadUntilARunReadsIt(): void
    {
        $this->connections = [self::connection('plex_main', 'plex')];
        $this->storeCursor(self::NOW - 900, [], 'plex_main');
        $this->answers = [Result::runtimeFailure('Failed to connect')->withFailureReason(ConnectionFailure::Refused)];

        $outcome = $this->sync()->run(self::NOW);

        self::assertStringStartsWith('Plex did not answer, so Tabularr reads it again once it answers.', $outcome->sentence());
        self::assertSame(['plex_main'], $this->owedChangeReads());

        $this->answers = [Result::successWithObject(new ConnectionChangePage([], self::NOW, ['user' => 'u']))];
        $this->sync()->run(self::NOW + 300, null, null, 'plex_main');

        self::assertSame([], $this->owedChangeReads(), 'The read settles the debt.');

        $this->answers = [Result::runtimeFailure('HTTP 500')->withFailureReason(ConnectionFailure::ServiceError)];
        $outcome = $this->sync()->run(self::NOW + 600);

        self::assertStringContainsString('so the next run asks it again', $outcome->sentence());
        self::assertSame([], $this->owedChangeReads());
    }

    /** A scan whose read of a server's changes got no answer owes the server a read too. */
    public function testAScanWhoseReadOfAServerGotNoAnswerOwesItARead(): void
    {
        $this->connections = [self::connection('plex_main', 'plex')];
        $this->storeCursor(self::NOW - 900, [], 'plex_main');
        // The server accepts the connection and sends nothing back in time, as a silent Plex does.
        $this->answers = [Result::runtimeFailure('Operation timed out after 30000 milliseconds with 0 bytes received')->withFailureReason(ConnectionFailure::Silent)];

        $this->sync()->readForScan($this->connections[0], ScanFence::everyLibrary(), self::NOW);

        self::assertSame(['plex_main'], $this->owedChangeReads());
    }

    /** A run for one connection reads that connection and asks no other, and reads no owed titles of other connections. */
    public function testARunForOneConnectionReadsThatConnectionAlone(): void
    {
        $this->connections = [self::connection('sonarr_main', 'sonarr'), self::connection('plex_main', 'plex')];
        $this->storeCursor(self::NOW - 900, []);
        $this->storeCursor(self::NOW - 900, [], 'plex_main');
        $this->owedReads->expects(self::never())->method('due');
        $this->serverWaits->expects(self::never())->method('runLibraryWaits');
        $this->answers = [Result::successWithObject(new ConnectionChangePage([], self::NOW, ['user' => 'u']))];

        $outcome = $this->sync()->run(self::NOW, null, null, 'plex_main');

        self::assertCount(1, $this->queries, 'Only Plex is asked.');
        self::assertSame(1, $outcome->connections);
    }

    /** @return list<string> the config keys of the connections owed a read of their recent changes */
    private function owedChangeReads(): array
    {
        $rows = [];
        $result = $this->db->query("SELECT source FROM scan_owed_work_items WHERE reason = 'recent-changes-read' ORDER BY source");
        self::assertNotFalse($result);
        while (is_array($row = $result->fetchArray(SQLITE3_NUM))) {
            $rows[] = \App\Core\Utils\RowCast::string($row[0] ?? null);
        }

        return $rows;
    }

    /** Runs the hook a test set for a read of a stored cursor. */
    public function cursorRead(): void
    {
        if ($this->onCursorRead !== null) {
            ($this->onCursorRead)();
        }
    }

    /**
     * Two saves of one connection's cursor at the same moment: while the sync's save has read the
     * stored cursor and not yet written it, another read's save records a queued change. Each save
     * reads and writes in one transaction, so the other save waits for this one to be written and
     * then adds to it, and the change it recorded is kept. Read and written in two steps, the
     * sync's save wrote the cursor it read back over the other save, and the next read queued that
     * change's folder once more.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('savesOfOneCursor')]
    public function testTwoSavesOfOneCursorAtOnceKeepWhatEachRecorded(string $save): void
    {
        $this->useFileDatabase();
        $this->connections = [self::connection('plex_main', 'plex')];
        $this->storeCursor(self::NOW - 900, [], 'plex_main');
        $this->scanQueue->method('queue')->willReturn(Result::successWithInt(81));
        $sync = $this->sync();
        $other = $this->secondConnection();
        $waited = null;
        $this->onCursorRead = function () use ($save, $other, &$waited): void {
            if (!in_array($save, array_column(debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS), 'function'), true)) {
                return;
            }
            $this->onCursorRead = null;
            // The other save goes on at once when nothing holds the cursor, and otherwise waits
            // until the save that holds it is written.
            $waited = !self::recordQueuedOn($other);
        };

        if ($save === 'saveTimedOutReads') {
            $this->answers = [Result::commandFailure('The answer took too long.')->withFailureReason(TransferFailure::TimeLimit)];
            $sync->run(self::NOW + 5);
        } else {
            $this->answers = [Result::successWithObject(new ConnectionChangePage([new ConnectionChange('b:e', self::NOW - 40, ['/lib/New Film/Film.mkv'])], self::NOW - 40, ['user' => 'u']))];
            $sync->finishScanRead($sync->readForScan($this->connections[0], ScanFence::everyLibrary(), self::NOW), true);
        }
        self::assertNotNull($waited, 'The other save came while ' . $save . ' held what it read.');
        if ($waited) {
            self::assertTrue(self::recordQueuedOn($other), 'The other save goes on once the first is written.');
        }
        $other->close();

        $stored = (new ConnectionChangeCursorRepository($this->databaseOf(), self::createStub(LoggerInterface::class), new SqliteRunnerFactory()))->find('plex_main')->getValue();
        self::assertNotNull($stored);
        self::assertArrayHasKey('other:e', $stored->queued, 'The change the other save recorded is kept.');
    }

    /** @return array<string, array{string}> */
    public static function savesOfOneCursor(): array
    {
        return [
            'the record of a folder a read queued' => ['recordQueued'],
            'the cursor a read moves on'           => ['saveTaking'],
            'the count of reads that ran out of time' => ['saveTimedOutReads'],
        ];
    }

    /** Moves the test's tables into files, so a second connection can work beside the sync's. */
    private function useFileDatabase(): void
    {
        $this->db->close();
        $this->files = $this->createTemporaryDirectory('cursor-saves');
        $this->db = new SqliteConnection($this->files . '/tabularr.db');
        $this->db->exec('PRAGMA journal_mode = WAL');
        $this->db->exec("ATTACH DATABASE '" . $this->files . "/runtime.db' AS runtime");
        $this->db->exec('PRAGMA runtime.journal_mode = WAL');
        $this->createTables();
    }

    /** A second connection to the test's files, which waits for no lock. */
    private function secondConnection(): SqliteConnection
    {
        self::assertNotNull($this->files);
        $other = new SqliteConnection($this->files . '/tabularr.db');
        $other->exec("ATTACH DATABASE '" . $this->files . "/runtime.db' AS runtime");
        $other->exec('PRAGMA busy_timeout = 0');

        return $other;
    }

    /** Records the change `other:e` as queued on the stored cursor through `$other`, as another read's save does, and answers whether it was written. */
    private static function recordQueuedOn(SqliteConnection $other): bool
    {
        $row = $other->querySingle("SELECT since, seen_json, state_json FROM runtime.connection_change_cursors WHERE connection_config_key = 'plex_main'", true);
        self::assertIsArray($row);
        /** @var array<string, mixed> $row */
        $cursor = ConnectionChangeCursor::fromRow($row);
        $state = $cursor->withQueued($cursor->queued + ['other:e' => null])->storedState();
        self::assertNotNull($state);
        $statement = $other->prepare("UPDATE runtime.connection_change_cursors SET state_json = :state WHERE connection_config_key = 'plex_main'");
        self::assertNotFalse($statement);
        $statement->bindValue(':state', (string) json_encode((object) $state), SQLITE3_TEXT);

        return @$statement->execute() !== false;
    }

    /** @param list<string> $seen */
    private function storeCursor(int $since, array $seen, string $key = 'sonarr_main'): void
    {
        $statement = $this->db->prepare("INSERT INTO runtime.connection_change_cursors (connection_config_key, since, seen_json, read_at) VALUES (:key, :since, :seen, '2026-11-20 00:00:00')");
        self::assertNotFalse($statement);
        $statement->bindValue(':key', $key, SQLITE3_TEXT);
        $statement->bindValue(':since', $since, SQLITE3_INTEGER);
        $statement->bindValue(':seen', json_encode($seen), SQLITE3_TEXT);
        self::assertNotFalse($statement->execute());
    }

    /** @return list<array{0: string, 1: int, 2: string}> */
    private function cursorRows(): array
    {
        $rows = [];
        $result = $this->db->query('SELECT connection_config_key, since, seen_json FROM runtime.connection_change_cursors ORDER BY connection_config_key');
        self::assertNotFalse($result);
        while (($row = $result->fetchArray(SQLITE3_ASSOC)) !== false) {
            $rows[] = [RowCast::string($row['connection_config_key']), RowCast::int($row['since']), RowCast::string($row['seen_json'])];
        }

        return $rows;
    }

    /**
     * The state a cursor row stores after a part that took in the change `a:e`, which has no
     * stamp: the feed's place and the keys of the read's parts so far.
     *
     * @param array<string, string> $part
     */
    private static function storedPart(array $part): string
    {
        return (string) json_encode($part + [ConnectionChangeCursor::TAKEN_IN_PARTS => '{"a:e":null}']);
    }

    private static function connection(string $key, string $type): Connection
    {
        return new Connection($key, ucfirst($type), $type, true, '127.0.0.1', 8989, false, '', 'key-for-a-test', '');
    }
}
