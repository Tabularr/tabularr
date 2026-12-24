<?php

declare(strict_types=1);

namespace Tests\Unit\MediaServer\Sync;

use App\Config\Cli\RunOptions;
use App\Config\SettingsRegistry;
use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionHttp;
use App\Connections\Registry\ConnectionRegistry;
use App\Connections\Registry\ConnectionRootFolders;
use App\Connections\Registry\ConnectionRootFoldersRegistry;
use App\Connections\Registry\FolderWatchStatus;
use App\Connections\Registry\RootFolderRequest;
use App\Connections\Registry\ScanRequests;
use App\Core\Database\MainDatabase;
use App\Core\Database\Schema\RuntimeSchema;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Http\HttpClient;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Platform\HostPlatform;
use App\Core\Utils\Cast;
use App\Core\Utils\DbClock;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\RowCast;
use App\Library\Files\MediaFileScopeRepository;
use App\Library\Libraries\LibraryPathCache;
use App\Library\Libraries\LibraryRepository;
use App\Library\Scanner\ScanFence;
use App\MediaManager\MediaManagerChangeSink;
use App\MediaServer\MediaServerHeldFolders;
use App\MediaServer\MediaServerService;
use App\MediaServer\Notify\LibraryChangeBroadcaster;
use App\MediaServer\Notify\MediaServerNotifier;
use App\MediaServer\Repositories\MediaServerLibraryFillRepository;
use App\MediaServer\Repositories\MediaServerOwedReadRepository;
use App\MediaServer\Repositories\MediaServerTitleAbsenceRepository;
use App\MediaServer\Repositories\MediaServerUnmatchedSyncRepository;
use App\MediaServer\Sync\MediaServerAppChangeReads;
use App\MediaServer\Sync\MediaServerLibraryFills;
use App\MediaServer\Sync\MediaServerOwedReads;
use App\MediaServer\Sync\MediaServerScanFill;
use App\MediaServer\Sync\MediaServerSync;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\MediaServerSatelliteDatabase;

/**
 * A changed file a media server has not listed is read again until the server lists it, and
 * no longer. The pending rows are real rows in an attached runtime.db over a migrated main
 * database, so the joins against `media_files` and `mediaserver_files` are the shipped ones.
 */
final class MediaServerOwedReadsTest extends TestCase
{
    use MediaServerSatelliteDatabase;

    /** Every connection the harness enables, as a settle after a read that read them all. */
    private const array READ = ['plex_main', 'jf_main', 'plex_music'];

    private SqliteConnection $connection;

    /** @var \ArrayObject<int, array{list<string>, int, string}> */
    private \ArrayObject $followUps;

    /** @var list<string> */
    private array $enabledTypes = ['plex', 'jellyfin'];

    /** Whether a second Plex connection, `plex_music` with row id 3, is enabled too. */
    private bool $plexMusic = false;
    private \App\Connections\Registry\ScanRequests $scanRequests = \App\Connections\Registry\ScanRequests::Off;
    private \App\Connections\Registry\FolderWatchStatus $watchStatus = \App\Connections\Registry\FolderWatchStatus::Unknown;
    private ?LoggerInterface $testLogger = null;
    private ?MediaServerNotifier $notifier = null;
    private ?\App\Library\EpisodeGuard\EpisodeGuard $guard = null;
    private ?\App\MediaServer\Sync\ReadableMediaServers $readable = null;

    /** @var list<array<string, mixed>> the live updates sent */
    private array $published = [];

    /**
     * Each connection's library mark, by config key. A connection absent here cannot list its
     * libraries. A listed one holds every title under `/m` in the library `lib-<config key>`.
     *
     * @var array<string, string>
     */
    private array $libraryMarks = [];

    /** @var array<string, int> each connection's last scan of its library, by config key; absent gives none */
    private array $walkedThrough = [];

    /** @var array<string, string> the mark each connection's last walk stored, by config key; absent gives the library mark */
    private array $walkedMarks = [];

    /**
     * Each connection's scan stamp, by config key. A connection absent here gives its library
     * mark, so every mark move is a scan.
     *
     * @var array<string, string>
     */
    private array $scanStamps = [];

    /** @var list<string> the connections whose library state read fails while the listing works */
    private array $stateUnread = [];

    /** The folder a listed library holds every title under. */
    private string $libraryFolder = '/m/';

    /** @var list<string> the connections whose libraries were listed, in order */
    private array $libraryListings = [];

    /** @var array<string, list<string>|null> each type's library folders, null for a failed read */
    private array $folders = ['plex' => ['/m'], 'jellyfin' => ['/m']];

    /** @var list<array{remote: string, local: string}> */
    private array $pathMappings = [];

    /** @var list<int> the connection row ids the library path `/m` names */
    private array $servedBy = [1, 2];

    /** Whether the library paths read, which a test turns off to see what an unread list does. */
    private bool $pathsRead = true;

    protected function setUp(): void
    {
        $this->setUpSatelliteDatabase();
        $this->followUps = new \ArrayObject();
        $this->connection = $this->db();
        self::assertTrue($this->connection->exec("ATTACH DATABASE ':memory:' AS runtime"));
        (new RuntimeSchema())->ensure($this->connection);
        \Tests\Support\RuntimeOwedWorkViews::createWithLedger($this->connection);
        $this->connection->exec("INSERT INTO connections (id, config_key, name, type) VALUES (1, 'plex_main', 'Plex', 'plex'), (2, 'jf_main', 'Jellyfin', 'jellyfin')");
    }

    /**
     * Each origin follows the connection's scan choice and discovered folder monitoring. A miss
     * a timed read can confirm waits on the clock, and every other miss waits on the scan of
     * the library that holds it.
     */
    #[DataProvider('readPolicyCells')]
    public function testEachReadPolicyCell(ScanRequests $requests, FolderWatchStatus $watch, bool $appChange, string $waitsOn): void
    {
        $this->scanRequests = $requests;
        $this->watchStatus = $watch;
        $this->libraryMarks = ['plex_main' => 'scan-1'];
        $this->seedTitleChain(10, '/m/Movies/Ten (2020)', '/m/Movies/Ten (2020)/Ten.mkv');
        $service = $this->service();
        $clock = $waitsOn === 'clock';

        self::assertSame(1, $service->recordMisses([$this->fileId('Ten.mkv')], [MediaServerService::from('plex')], $appChange));
        self::assertSame([[1, 'Ten.mkv']], $this->pendingRows());
        self::assertSame($clock ? null : 'lib-plex_main', $this->connection->querySingle('SELECT remote_library_id FROM owed_media_server_reads'));
        $this->follow($service);
        self::assertCount($clock ? 1 : 0, $this->followUps);
        $this->makeEveryRowDue();
        $batch = $service->due();
        self::assertSame($clock ? ['plex_main' => ['/m/Movies/Ten (2020)']] : [], $batch->titlePathsByConnection(MediaServerService::from('plex')));
        $service->settle($batch, self::READ);
        self::assertSame(1, $this->rowCount());
    }

    /** @return iterable<string, array{ScanRequests, FolderWatchStatus, bool, string}> */
    public static function readPolicyCells(): iterable
    {
        $rows = [
            [ScanRequests::Off, FolderWatchStatus::Yes, 'clock', 'clock'],
            [ScanRequests::Off, FolderWatchStatus::Some, 'clock', 'clock'],
            [ScanRequests::Off, FolderWatchStatus::No, 'library', 'library'],
            [ScanRequests::Off, FolderWatchStatus::Unknown, 'clock', 'clock'],
            [ScanRequests::App, FolderWatchStatus::Yes, 'clock', 'clock'],
            [ScanRequests::App, FolderWatchStatus::Some, 'clock', 'clock'],
            [ScanRequests::App, FolderWatchStatus::No, 'clock', 'library'],
            [ScanRequests::App, FolderWatchStatus::Unknown, 'clock', 'clock'],
            [ScanRequests::All, FolderWatchStatus::Yes, 'clock', 'clock'],
            [ScanRequests::All, FolderWatchStatus::Some, 'clock', 'clock'],
            [ScanRequests::All, FolderWatchStatus::No, 'clock', 'clock'],
            [ScanRequests::All, FolderWatchStatus::Unknown, 'clock', 'clock'],
        ];
        foreach ($rows as [$requests, $watch, $appWaitsOn, $discoveryWaitsOn]) {
            yield $requests->value . '/' . $watch->value . '/app' => [$requests, $watch, true, $appWaitsOn];
            yield $requests->value . '/' . $watch->value . '/discovery' => [$requests, $watch, false, $discoveryWaitsOn];
        }
    }

    /**
     * EPISODE-MATCHING-CARD-FOLLOWS-A-RENAME: from the rename on, the series waits on each server until
     * that server lists the file, each settled read judges the series again and tells the open pages,
     * and once the last timed read has run without the file, nothing waits, so the card counts it.
     */
    #[DataProvider('whoRenamed')]
    public function testARenamedFileIsAwaitedOnEachServerUntilItListsItOrTheTimedReadsEnd(bool $appChange): void
    {
        $this->libraryMarks = ['plex_main' => 'scan-1', 'jf_main' => 'scan-1'];
        $this->seedTitleChain(10, '/m/Shows/Ten', '/m/Shows/Ten/Old.mkv');
        $this->guard = $this->createMock(\App\Library\EpisodeGuard\EpisodeGuard::class);
        $this->guard->expects(self::exactly(1 + count(SettingsRegistry::MEDIASERVER_OWED_READ_DELAYS_SECONDS)))->method('check')->with([10])->willReturn(Result::successWithInt(0));
        $service = $this->service();
        $file = $this->rename('Old.mkv', 'New.mkv');
        self::assertSame([], $this->updatingOn(), 'No read is owed yet.');

        $service->recordMisses([$file], [MediaServerService::from('plex'), MediaServerService::from('jellyfin')], $appChange);
        self::assertSame([1, 2], $this->updatingOn());
        self::assertSame([], $this->published);

        self::assertTrue($this->connection->exec("INSERT INTO mediaserver_files (media_file_id, connection_id, service, remote_file_id, created_at, updated_at) VALUES ({$file}, 1, 'plex', '9', '2026-11-15', '2026-11-15')"));
        self::assertSame([2], $this->updatingOn(), 'Plex lists the file.');
        foreach (array_keys(SettingsRegistry::MEDIASERVER_OWED_READ_DELAYS_SECONDS) as $read) {
            self::assertSame([2], $this->updatingOn(), 'Jellyfin is read again after read ' . $read . '.');
            $this->makeEveryRowDue();
            $service->settle($service->due(), self::READ);
            self::assertCount($read + 1, $this->published, 'Each read tells the open pages once.');
        }
        self::assertSame(['title_ids' => [10], 'redraw' => true, 'server_reads' => true], array_intersect_key($this->published[0], ['title_ids' => 1, 'redraw' => 1, 'server_reads' => 1]));
        self::assertSame([], $this->updatingOn(), 'The last timed read ran and Jellyfin still lacks the file, so it is said to be missing.');
    }

    /** @return iterable<string, array{bool}> */
    public static function whoRenamed(): iterable
    {
        yield 'Tabularr' => [true];
        yield 'Sonarr, found by a scan' => [false];
    }

    /**
     * A second rename while the reads of the first are owed starts the wait over for the file's name
     * now, and the reads of the name it no longer has hold nothing back. Another process, as after a
     * restart, reads the same wait, and it ends with the last timed read of the second name.
     */
    public function testASecondRenameWaitsForTheNewNameAloneAlsoAfterARestart(): void
    {
        $this->libraryMarks = ['plex_main' => 'scan-1', 'jf_main' => 'scan-1'];
        $this->seedTitleChain(10, '/m/Shows/Ten', '/m/Shows/Ten/Old.mkv');
        $service = $this->service();
        $service->recordMisses([$this->rename('Old.mkv', 'New.mkv')], [MediaServerService::from('plex')], true);
        $this->makeEveryRowDue();
        $service->settle($service->due(), self::READ);
        $second = $this->rename('New.mkv', 'Newer.mkv');
        self::assertSame([], $this->updatingOn(), 'No read of the name it has now is owed yet.');

        $service->recordMisses([$second], [MediaServerService::from('plex')], true);
        foreach (SettingsRegistry::MEDIASERVER_OWED_READ_DELAYS_SECONDS as $read => $seconds) {
            $service = $this->service();
            self::assertSame([1], $this->updatingOn(), 'Before read ' . ($read + 1) . ' of the second name.');
            $this->makeEveryRowDue();
            $service->settle($service->due(), self::READ);
        }
        self::assertSame([], $this->updatingOn());
    }

    /** A file renamed long before a server was added is one the server never listed, so its series is not judged again and no page is told. */
    public function testARenameFromLongAgoTellsNoPage(): void
    {
        $this->seedTitleChain(10, '/m/Shows/Ten', '/m/Shows/Ten/Old.mkv');
        $this->guard = $this->createMock(\App\Library\EpisodeGuard\EpisodeGuard::class);
        $this->guard->expects(self::never())->method('check');
        $service = $this->service();
        $file = $this->rename('Old.mkv', 'New.mkv');
        self::assertTrue($this->connection->exec("UPDATE media_files SET created_at = '2026-01-01 00:00:00' WHERE id = {$file}"));
        self::assertTrue($this->connection->exec("UPDATE media_files SET deleted_at = '2026-01-01 00:00:00' WHERE filename = 'Old.mkv'"));

        $service->recordMisses([$file], [MediaServerService::from('plex')], false);
        self::assertSame([], $this->updatingOn());
        $this->makeEveryRowDue();
        $service->settle($service->due(), self::READ);
        self::assertSame([], $this->published);
    }

    /** A server that gives no answer, or that no timed read can confirm, holds back no count, and neither does a file that is new. */
    public function testAServerThatCannotBeReadAndANewFileHoldBackNoCount(): void
    {
        $this->seedTitleChain(10, '/m/Shows/Ten', '/m/Shows/Ten/Old.mkv');
        $service = $this->service();
        $plex = [MediaServerService::from('plex')];

        $service->recordMisses([$this->fileId('Old.mkv')], $plex, false);
        self::assertSame([], $this->updatingOn(), 'A new file was not renamed.');

        $service->recordMisses([$this->rename('Old.mkv', 'New.mkv')], $plex, true);
        self::assertSame([1], $this->updatingOn());
        $this->makeEveryRowDue();
        $service->settle($service->due(), []);
        self::assertSame([], $this->updatingOn(), 'Plex did not answer.');
        self::assertSame([1], $this->silentOn(), 'Its last read knew the old name.');
        self::assertCount(1, $this->published, 'An open card is drawn again.');
        $this->makeEveryRowDue();
        $service->settle($service->due(), self::READ);
        self::assertSame([1], $this->updatingOn(), 'Plex answers again and does not list the file yet.');
        self::assertSame([], $this->silentOn(), 'Plex answered.');

        $this->scanRequests = ScanRequests::Off;
        $this->watchStatus = FolderWatchStatus::No;
        self::assertSame([], $this->updatingOn(), 'Nothing reads a change on this server.');
        self::assertSame([], $this->silentOn());
    }

    /**
     * A server that is off when the reads of 1, 5, and 15 minutes run, from the first of them or from a
     * later one, leaves no cell at Updating: the first read it does not answer ends it, the reads that
     * follow while it stays off bring it back at none of their times, and each tells the open pages to
     * draw the card again. From the first of them on the cell says Not read yet, because the count of
     * the server's last read knew the old file name.
     */
    #[DataProvider('readsBeforeTheServerIsOff')]
    public function testACellStopsSayingUpdatingWhenItsServerIsOff(int $answered): void
    {
        $this->libraryMarks = ['plex_main' => 'scan-1', 'jf_main' => 'scan-1'];
        $this->seedTitleChain(10, '/m/Shows/Ten', '/m/Shows/Ten/Old.mkv');
        $service = $this->service();
        $service->recordMisses([$this->rename('Old.mkv', 'New.mkv')], [MediaServerService::from('plex')], true);

        $says = [];
        foreach (array_keys(SettingsRegistry::MEDIASERVER_OWED_READ_DELAYS_SECONDS) as $read) {
            self::assertCount($read, $this->published);
            $says[] = $this->saysNow();
            $this->makeEveryRowDue();
            $service->settle($service->due(), $read < $answered ? self::READ : []);
        }
        $says[] = $this->saysNow();

        self::assertSame([...array_fill(0, $answered + 1, 'Updating'), ...array_fill(0, 3 - $answered, 'Not read yet')], $says, 'Before each of the three reads, and after the last.');
        self::assertCount(3, $this->published, 'Each read tells the open pages once.');
        self::assertSame([[1, 'New.mkv']], $this->pendingRows(), 'The server is asked again once it is back.');

        $file = $this->fileId('New.mkv');
        self::assertTrue($this->connection->exec("INSERT INTO mediaserver_files (media_file_id, connection_id, service, remote_library_id, remote_id, created_at, updated_at) VALUES ({$file}, 1, 'plex', '7', 'f1', '2026-12-23 00:00:00', '2026-12-23 00:00:00')"), $this->connection->lastErrorMsg());
        $this->makeEveryRowDue();
        $service->settle($service->due(), self::READ);
        self::assertSame('its count', $this->saysNow(), 'The first read the server answers brings the count back.');
    }

    /** Two servers of which one is off, and a file that is renamed twice: each cell follows its own server, and the wait is that of the last name. */
    public function testOfTwoServersOnlyTheOneThatIsOffSaysNotReadYet(): void
    {
        $this->libraryMarks = ['plex_main' => 'scan-1', 'jf_main' => 'scan-1'];
        $this->seedTitleChain(10, '/m/Shows/Ten', '/m/Shows/Ten/Old.mkv');
        $service = $this->service();
        $servers = [MediaServerService::from('plex'), MediaServerService::from('jellyfin')];
        $jellyfinAlone = ['jf_main'];
        $service->recordMisses([$this->rename('Old.mkv', 'New.mkv')], $servers, true);
        self::assertSame([[1, 2], []], [$this->updatingOn(), $this->silentOn()]);

        $this->makeEveryRowDue();
        $service->settle($service->due(), $jellyfinAlone);
        self::assertSame([[2], [1]], [$this->updatingOn(), $this->silentOn()], 'Plex is off, and Jellyfin answers and does not list the file yet.');

        $service->recordMisses([$this->rename('New.mkv', 'Newer.mkv')], $servers, true);
        self::assertSame([[1, 2], []], [$this->updatingOn(), $this->silentOn()], 'Both are read again for the second name.');
        $this->makeEveryRowDue();
        $service->settle($service->due(), $jellyfinAlone);
        self::assertSame([[2], [1]], [$this->updatingOn(), $this->silentOn()]);

        self::assertTrue($this->connection->exec('UPDATE connections SET enabled = 0 WHERE id = 1'), $this->connection->lastErrorMsg());
        self::assertSame([[2], []], [$this->updatingOn(), $this->silentOn()], 'A connection that is turned off in Tabularr keeps its count.');
    }

    /**
     * NOT-READ-YET-STAYS-UNTIL-THE-SERVER-ANSWERS: 14 days after the rename the wait ends with its
     * notice and no read is planned, and the cell still says Not read yet, with no time, because no read
     * is of the new file name. A pass that reads the series ends it, and where the server does not list
     * the file yet, the wait begins again. One that began before the rename or read another series does not. A read a person makes has Tabularr read
     * the series now, and where that read fails too, the wait ends again as before.
     */
    public function testACellSaysNotReadYetAfterTheWaitEndedUntilAReadGetsAnAnswer(): void
    {
        $service = $this->renamedAndSilentFor(days: 15);
        self::assertSame('Not read yet', $this->saysNow());
        self::assertSame([], $this->pendingRows(), 'The wait ended.');
        self::assertNull($service->nextFollowUp(), 'No request is planned.');
        self::assertNull($this->renamedSeriesReads()->unanswered([10])[10][1]['at'], 'So no time is given.');
        self::assertCount(1, $this->published, 'An open card is drawn again.');

        $reads = $this->owedReadRows();
        self::assertSame([], $reads->answered(1, [11], \App\Core\Utils\FolderRoots::of(['/m/Other']), DbClock::now())->getValue());
        self::assertSame([], $reads->answered(2, [10], \App\Core\Utils\FolderRoots::of([]), DbClock::now())->getValue(), 'Another server answered.');
        self::assertSame([], $reads->answered(1, [10], \App\Core\Utils\FolderRoots::of([]), DbClock::fromTimestamp(time() - 16 * 86_400))->getValue(), 'The read began before the rename.');
        self::assertSame('Not read yet', $this->saysNow());

        self::assertSame(1, $reads->readAnsweredNow(1, 10, DbClock::now(), DbClock::now())->getValue());
        self::assertSame([[1, 'New.mkv']], $this->pendingRows());
        self::assertNotNull($service->nextFollowUp(), 'Tabularr reads the series now.');
        $service->settle($service->due(), []);
        self::assertSame(['Not read yet', []], [$this->saysNow(), $this->pendingRows()], 'The server was off again.');

        self::assertSame([10], $reads->answered(1, [], \App\Core\Utils\FolderRoots::of(['/m/Shows']), DbClock::now())->getValue());
        self::assertSame(['Updating', [[1, 'New.mkv']]], [$this->saysNow(), $this->pendingRows()], 'The server is on and still lists the old name, so no count of its last read is shown.');
        $service->settle($service->due(), self::READ);
        self::assertSame(['Updating', [[1, 'New.mkv']]], [$this->saysNow(), $this->pendingRows()], 'The wait began again, so one more read without the file does not end it.');
    }

    /** A read that finds the file under its new name after the wait ended leaves nothing to wait for. */
    public function testAReadThatListsTheFileAfterTheWaitEndedBringsTheCountBack(): void
    {
        $this->renamedAndSilentFor(days: 15);
        $file = $this->fileId('New.mkv');
        self::assertTrue($this->connection->exec("INSERT INTO mediaserver_files (media_file_id, connection_id, service, remote_library_id, remote_id, created_at, updated_at) VALUES ({$file}, 1, 'plex', '7', 'f1', '2026-12-23 00:00:00', '2026-12-23 00:00:00')"), $this->connection->lastErrorMsg());

        self::assertSame([10], $this->owedReadRows()->answered(1, [10], \App\Core\Utils\FolderRoots::of([]), DbClock::now())->getValue());
        self::assertSame(['its count', 0], [$this->saysNow(), (int) $this->connection->querySingle('SELECT COUNT(*) FROM scan_owed_work_items')]);
    }

    /** A wait that ends for a file of a series the server never showed, or for a new file, leaves nothing behind. */
    public function testOnlyARenamedFileOfASeriesTheServerShowedStaysUnanswered(): void
    {
        $this->renamedAndSilentFor(days: 15, shown: false);
        self::assertSame('its count', $this->saysNow());
        self::assertSame(0, (int) $this->connection->querySingle('SELECT COUNT(*) FROM scan_owed_work_items'));
    }

    /**
     * A file renamed again after its wait ended, or one whose title was purged, leaves its old row behind,
     * which no read is planned for. The next scan of every library takes it away, and the row of the file
     * that is still there, and still says Not read yet, stays.
     */
    public function testTheNextScanTakesAwayTheEndedWaitOfAFileThatIsGone(): void
    {
        $service = $this->renamedAndSilentFor(days: 15);
        $service->due(libraryScans: true);
        self::assertSame('Not read yet', $this->saysNow(), 'The file is still there.');

        $service->recordMisses([$this->rename('New.mkv', 'Newer.mkv')], [MediaServerService::from('plex')], true);
        self::assertSame(['Updating', 2], [$this->saysNow(), (int) $this->connection->querySingle('SELECT COUNT(*) FROM scan_owed_work_items')]);
        $service->due(libraryScans: true);
        self::assertSame(['Updating', 1], [$this->saysNow(), (int) $this->connection->querySingle('SELECT COUNT(*) FROM scan_owed_work_items')], 'The row of the name in between went.');
    }

    /** A pass that reads the series while its timed reads still run ends Not read yet, and the file it did not list waits as one a server that answers has not listed. */
    public function testAPassDuringTheWaitCountsAsTheAnswer(): void
    {
        $this->renamedAndSilentFor(days: 1);
        self::assertSame('Not read yet', $this->saysNow());
        self::assertSame([10], $this->owedReadRows()->answered(1, [10], \App\Core\Utils\FolderRoots::of([]), DbClock::now())->getValue());
        self::assertSame(['Updating', [[1, 'New.mkv']]], [$this->saysNow(), $this->pendingRows()]);
    }

    /** The end of a read owed again 20 days after the rename still judges the series and tells the open pages. */
    public function testAReadThatIsAnsweredLongAfterTheRenameTellsTheOpenPages(): void
    {
        $service = $this->renamedAndSilentFor(days: 20);
        $this->published = [];
        self::assertSame(1, $this->owedReadRows()->readAnsweredNow(1, 10, DbClock::now(), DbClock::now())->getValue());
        self::assertSame([10], $this->owedReadRows()->answered(1, [10], \App\Core\Utils\FolderRoots::of([]), DbClock::now())->getValue());
        $service->settle($service->due(), self::READ);
        self::assertCount(1, $this->published);
    }

    /** The rows of a deleted connection go, those with an ended wait included. */
    public function testAForgottenConnectionLeavesNoUnansweredFile(): void
    {
        $this->renamedAndSilentFor(days: 15);
        self::assertSame(1, $this->owedReadRows()->forgetConnection(1)->getValue());
        self::assertSame('its count', $this->saysNow());
    }

    /** Title 10, a series Plex showed, whose one file was renamed that many days ago, read once since while Plex gave no answer. */
    private function renamedAndSilentFor(int $days, bool $shown = true): MediaServerOwedReads
    {
        $this->seedTitleChain(10, '/m/Shows/Ten', '/m/Shows/Ten/Old.mkv');
        if ($shown) {
            self::assertTrue($this->connection->exec("INSERT INTO mediaserver_entries (media_entry_id, connection_id, service, remote_library_id, remote_id, created_at, updated_at) SELECT id, 1, 'plex', '7', 'e1', '2026-10-10 00:00:00', '2026-10-10 00:00:00' FROM media_entries WHERE media_title_id = 10"), $this->connection->lastErrorMsg());
        }
        $service = $this->service();
        $service->recordMisses([$this->rename('Old.mkv', 'New.mkv')], [MediaServerService::from('plex')], true);
        $then = DbClock::fromTimestamp(time() - $days * 86_400);
        self::assertTrue($this->connection->exec("UPDATE media_files SET created_at = '{$then}' WHERE filename = 'New.mkv'"));
        self::assertTrue($this->connection->exec("UPDATE media_files SET deleted_at = '{$then}' WHERE filename = 'Old.mkv'"));
        self::assertTrue($this->connection->exec("UPDATE owed_media_server_reads SET owed_at = '{$then}'"));
        $this->makeEveryRowDue();
        $service->settle($service->due(), []);

        return $service;
    }

    private function owedReadRows(): MediaServerOwedReadRepository
    {
        $logger = self::createStub(LoggerInterface::class);
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($this->connection);

        return new MediaServerOwedReadRepository($main, new SqliteRunnerFactory(), $logger, new \App\Library\Owed\OwedWorkLedger($main, $logger, new SqliteRunnerFactory()));
    }

    /** @return iterable<string, array{int}> How many of the three timed reads the server answered before it was turned off. */
    public static function readsBeforeTheServerIsOff(): iterable
    {
        yield 'off from the first read on' => [0];
        yield 'off after the first read' => [1];
        yield 'off after the second read' => [2];
    }

    /** App boundaries record the changed file without waiting for a library scan or including its neighbors. */
    #[DataProvider('appBoundaries')]
    public function testAppBoundariesRecordOnlyTheirChangedFiles(string $operation): void
    {
        $this->scanRequests = ScanRequests::App;
        $this->watchStatus = FolderWatchStatus::No;
        $title = '/m/Movies/Ten (2020)';
        $file = $title . '/Ten.mkv';
        $this->seedTitleChain(10, $title, $file);
        $this->seedFile(10, $title . '/Neighbor.mkv');
        $this->seedFile(10, $title . '/Ten.en.srt');
        $broadcaster = $this->appBroadcaster();

        match ($operation) {
            'move', 'rename' => $broadcaster->afterMoveOrRename(
                [['kind' => $operation === 'move' ? 'folder' : 'file', 'oldPath' => '/m/Old', 'newPath' => $title]],
                true,
                [$file],
            ),
            'task output' => $broadcaster->afterInPlaceChange([$title], false, true, [$file]),
            'copy', 'restore' => $broadcaster->afterCopy([$file, $title . '/Ten.en.srt'], true),
            default => self::fail('Unknown app boundary: ' . $operation),
        };

        self::assertSame([[1, 'Ten.mkv'], [2, 'Ten.mkv']], $this->pendingRows());
        self::assertSame(2, (int) $this->connection->querySingle('SELECT COUNT(*) FROM owed_media_server_reads WHERE app_change = 1'));
        $this->follow($this->service());
        self::assertCount(1, $this->followUps);
        $this->makeEveryRowDue();
        self::assertSame(['plex_main' => [$title]], $this->service()->due()->titlePathsByConnection(MediaServerService::from('plex')));
    }

    /** @return iterable<string, array{string}> */
    public static function appBoundaries(): iterable
    {
        foreach (['move', 'rename', 'copy', 'task output', 'restore'] as $operation) {
            yield $operation => [$operation];
        }
    }

    /** An unchecked notification choice and a dry run create no app-origin reads. */
    public function testAppBoundariesRespectTheRunChoices(): void
    {
        $this->scanRequests = ScanRequests::App;
        $this->watchStatus = FolderWatchStatus::No;
        $file = '/m/Movies/Ten/Ten.mkv';
        $this->seedTitleChain(10, '/m/Movies/Ten', $file);
        $broadcaster = $this->appBroadcaster();
        $broadcaster->afterMoveOrRename([['kind' => 'file', 'oldPath' => '/m/Old.mkv', 'newPath' => $file]], false, [$file]);
        $broadcaster->afterCopy([$file], false);
        $broadcaster->afterInPlaceChange(['/m/Movies/Ten'], false, false, [$file]);
        $this->appBroadcaster(dryRun: true)->afterCopy([$file], true);

        self::assertSame([], $this->pendingRows());
        $this->follow($this->service());
        self::assertCount(0, $this->followUps);
    }

    /** Monitoring changes end discovery rows while app-origin rows remain readable. */
    public function testOnlyAppOriginRowsSurviveWhenFolderMonitoringStops(): void
    {
        $this->scanRequests = ScanRequests::App;
        $this->watchStatus = FolderWatchStatus::Yes;
        $this->seedTitleChain(10, '/m/Movies/Ten', '/m/Movies/Ten/App.mkv');
        $this->seedFile(10, '/m/Movies/Ten/Discovered.mkv');
        $service = $this->service();
        self::assertSame(1, $service->recordMisses([$this->fileId('App.mkv')], [MediaServerService::from('plex')], true));
        self::assertSame(1, $service->recordMisses([$this->fileId('Discovered.mkv')], [MediaServerService::from('plex')], false));

        $this->watchStatus = FolderWatchStatus::No;
        $service = $this->service();
        $this->makeEveryRowDue();
        $service->settle($service->due(), self::READ);
        self::assertSame([[1, 'App.mkv']], $this->pendingRows());
    }

    /** An app change upgrades a waiting discovery row without restarting its reads or losing its origin later. */
    public function testAnAppChangeUpgradesAnExistingRowAndDiscoveryDoesNotDowngradeIt(): void
    {
        $this->scanRequests = ScanRequests::App;
        $this->seedTitleChain(10, '/m/Movies/Ten', '/m/Movies/Ten/Ten.mkv');
        $id = $this->fileId('Ten.mkv');
        $service = $this->service();
        self::assertSame(1, $service->recordMisses([$id], [MediaServerService::from('plex')], false));
        $this->connection->exec('UPDATE owed_media_server_reads SET reads = 2');
        $dueAt = $this->connection->querySingle('SELECT next_read_at FROM owed_media_server_reads');

        self::assertSame(1, $service->recordMisses([$id], [MediaServerService::from('plex')], true));
        self::assertSame(0, $service->recordMisses([$id], [MediaServerService::from('plex')], false));
        self::assertSame(1, (int) $this->connection->querySingle('SELECT app_change FROM owed_media_server_reads'));
        self::assertSame(2, (int) $this->connection->querySingle('SELECT reads FROM owed_media_server_reads'));
        self::assertSame($dueAt, $this->connection->querySingle('SELECT next_read_at FROM owed_media_server_reads'));
    }

    /** An earlier discovery row that cannot be read does not determine the next app-origin follow-up. */
    public function testQueueingIgnoresAnEarlierIneligibleDiscoveryRow(): void
    {
        $this->scanRequests = ScanRequests::App;
        $this->seedTitleChain(10, '/m/Movies/Ten', '/m/Movies/Ten/Discovered.mkv');
        $this->seedTitleChain(11, '/m/Movies/Eleven', '/m/Movies/Eleven/App.mkv');
        $service = $this->service();
        self::assertSame(1, $service->recordMisses([$this->fileId('Discovered.mkv')], [MediaServerService::from('plex')], false));
        self::assertSame(1, $service->recordMisses([$this->fileId('App.mkv')], [MediaServerService::from('plex')], true));
        $this->setNextRead('Discovered.mkv', -10);
        $this->setNextRead('App.mkv', 500);

        $this->watchStatus = FolderWatchStatus::No;
        $this->follow($this->service());

        self::assertCount(1, $this->followUps);
        $queued = $this->followUps[0];
        self::assertNotNull($queued);
        self::assertSame(['/m/Movies/Eleven'], $queued[0]);
        self::assertGreaterThanOrEqual(495, $queued[1]);
        self::assertStringContainsString('1 file in 1 title', $queued[2]);
    }

    private function appBroadcaster(bool $dryRun = false): LibraryChangeBroadcaster
    {
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($this->connection);
        $options = self::createStub(RunOptions::class);
        $options->method('isDryRun')->willReturn($dryRun);

        return new LibraryChangeBroadcaster(
            self::createStub(MediaManagerChangeSink::class),
            self::createStub(MediaServerNotifier::class),
            new MediaServerAppChangeReads(
                new MediaFileScopeRepository($main, self::createStub(LoggerInterface::class), new SqliteRunnerFactory()),
                $this->service(),
                $options,
            ),
        );
    }

    /**
     * A renamed or new video the server has not listed is recorded for every server that
     * covers it. A sidecar subtitle, a file the server lists, a file outside every bound path
     * and a file no longer live are not.
     */
    public function testAChangedVideoTheServerHasNotListedIsRecordedForEachServerCoveringIt(): void
    {
        $this->seedTitleChain(10, '/m/Movies/Ten (2020)', '/m/Movies/Ten (2020)/Ten.mkv');
        $this->seedFile(10, '/m/Movies/Ten (2020)/Ten.en.srt');
        $this->seedTitleChain(11, '/m/Movies/Listed (2021)', '/m/Movies/Listed (2021)/Listed.mkv');
        $this->seedTitleChain(12, '/elsewhere/Outside (2022)', '/elsewhere/Outside (2022)/Outside.mkv');
        $this->seedTitleChain(13, '/m/Movies/Gone (2023)', '/m/Movies/Gone (2023)/Gone.mkv');
        $this->connection->exec("UPDATE media_files SET deleted_at = '2026-10-10 00:00:00' WHERE file_path LIKE '%/Gone.mkv'");
        $this->connection->exec("INSERT INTO mediaserver_files (media_file_id, connection_id, service, remote_file_id, created_at, updated_at) VALUES ({$this->fileId('Listed.mkv')}, 1, 'plex', '9', '2026-10-10', '2026-10-10')");

        $recorded = $this->service()->recordMisses(
            [$this->fileId('Ten.mkv'), $this->fileId('Ten.en.srt'), $this->fileId('Listed.mkv'), $this->fileId('Outside.mkv'), $this->fileId('Gone.mkv')],
            [MediaServerService::from('plex'), MediaServerService::from('jellyfin')],
            false,
        );

        self::assertSame(3, $recorded, 'Ten for both servers, and Listed for Jellyfin, which does not list it');
        self::assertSame(
            [[1, 'Ten.mkv'], [2, 'Listed.mkv'], [2, 'Ten.mkv']],
            $this->pendingRows(),
        );
        self::assertSame(0, (int) $this->connection->querySingle('SELECT COUNT(*) FROM owed_media_server_reads WHERE reads <> 0'));
    }

    /**
     * A library no scan has settled is filled for the first time. A server that lists one of its
     * files has scanned it, so a file it left out is its answer and none waits. Once the scan
     * settles, the record names the library, and a later scan's new file waits. A deleted file
     * is not one the library holds.
     */
    public function testAFirstFillAServerHasScannedRecordsNoneOfItsFiles(): void
    {
        $this->seedTitleChain(10, '/m/Movies/Ten (2020)', '/m/Movies/Ten (2020)/Ten.mkv');
        $this->seedTitleChain(11, '/m/Movies/Eleven (2021)', '/m/Movies/Eleven (2021)/Eleven.mkv');
        $this->seedTitleChain(12, '/m/Movies/Gone (2022)', '/m/Movies/Gone (2022)/Gone.mkv');
        self::assertTrue($this->connection->exec("INSERT INTO libraries (id, name) VALUES (7, 'Movies')"));
        $this->servePath(7, '/m');
        self::assertTrue($this->connection->exec('UPDATE media_files SET library_id = 7'));
        $this->connection->exec("UPDATE media_files SET deleted_at = '2026-10-10 00:00:00' WHERE filename = 'Gone.mkv'");
        $this->connection->exec("INSERT INTO mediaserver_files (media_file_id, connection_id, service, remote_file_id, created_at, updated_at) VALUES ({$this->fileId('Eleven.mkv')}, 1, 'plex', '1', '2026-10-10', '2026-10-10'), ({$this->fileId('Eleven.mkv')}, 2, 'jellyfin', '2', '2026-10-10', '2026-10-10')");
        $services = [MediaServerService::from('plex'), MediaServerService::from('jellyfin')];
        $this->libraryMarks = ['plex_main' => 'scan-1', 'jf_main' => 'scan-1'];
        $service = $this->service();
        $changed = [$this->fileId('Ten.mkv'), $this->fileId('Eleven.mkv')];

        $fill = $service->openScan(ScanFence::everyLibrary(), $changed, true);
        self::assertSame(0, $service->recordMisses($changed, $services, false, $fill));
        $service->closeScan($fill, $changed);
        self::assertSame(0, $this->rowCount());

        $fill = $service->openScan(ScanFence::everyLibrary(), [$this->fileId('Ten.mkv')], true);
        self::assertSame(2, $service->recordMisses([$this->fileId('Ten.mkv')], $services, false, $fill), 'the library was settled before, so Ten is new to both servers');
        self::assertSame([[1, 'Ten.mkv'], [2, 'Ten.mkv']], $this->pendingRows());
    }

    /**
     * A first fill of a library a server lists no file of is one the server has not scanned,
     * as on a Plex section made over an empty folder with no scan requests and no folder watch.
     * Its files wait on the library's next scan, and a plain scan that finds nothing new reads
     * them once Plex has scanned. A server that lists a file of it has scanned it, and its
     * misses do not wait, but a change the app made always waits.
     */
    public function testAFirstFillTheServerHasNotScannedWaitsOnItsNextLibraryScan(): void
    {
        $this->seedTitleChain(10, '/m/Shows/Ten', '/m/Shows/Ten/S01E01.mkv');
        $this->seedFile(10, '/m/Shows/Ten/S01E02.mkv');
        self::assertTrue($this->connection->exec("INSERT INTO libraries (id, name) VALUES (7, 'Shows')"));
        self::assertTrue($this->connection->exec('UPDATE media_files SET library_id = 7'));
        $this->scanRequests = ScanRequests::Off;
        $this->watchStatus = FolderWatchStatus::No;
        $this->libraryMarks = ['plex_main' => 'scan-1'];
        $plex = [MediaServerService::from('plex')];
        $files = [$this->fileId('S01E01.mkv'), $this->fileId('S01E02.mkv')];

        $service = $this->service();
        $fill = $service->openScan(ScanFence::everyLibrary(), $files, false);
        self::assertSame(2, $service->recordMisses($files, $plex, false, $fill));
        self::assertSame([], $service->due(libraryScans: true)->titlePathsByConnection(MediaServerService::from('plex')), 'Plex has not scanned the library yet');
        $this->libraryMarks = ['plex_main' => 'scan-2'];
        self::assertSame(['plex_main' => ['/m/Shows/Ten']], $service->due(libraryScans: true)->titlePathsByConnection(MediaServerService::from('plex')));

        $this->connection->exec('DELETE FROM owed_media_server_reads');
        $this->connection->exec("INSERT INTO mediaserver_files (media_file_id, connection_id, service, remote_file_id, created_at, updated_at) VALUES ({$files[0]}, 1, 'plex', '1', '2026-10-10', '2026-10-10')");
        self::assertSame(0, $service->recordMisses($files, $plex, false, $fill), 'Plex lists S01E01, so it has scanned the library and left S01E02 out');
        self::assertSame(1, $service->recordMisses($files, $plex, true));
    }

    /**
     * A server that lists some of a first-filled library's files has scanned it, but a file
     * newer than that scan reached the folder after it and waits. Plex says when it scanned;
     * one hour of clock slip still waits, and an older file does not. A server that cannot list
     * its libraries has not answered, so each of its files waits for the next listing.
     */
    public function testAFirstFillWaitsOnAFileNewerThanTheServersLastScan(): void
    {
        $this->seedTitleChain(10, '/m/Movies/Old', '/m/Movies/Old/Old.mkv');
        $this->seedTitleChain(11, '/m/Movies/Listed', '/m/Movies/Listed/Listed.mkv');
        $this->seedTitleChain(12, '/m/Movies/Slip', '/m/Movies/Slip/Slip.mkv');
        $this->seedTitleChain(13, '/m/Movies/New', '/m/Movies/New/New.mkv');
        self::assertTrue($this->connection->exec("INSERT INTO libraries (id, name) VALUES (7, 'Movies')"));
        self::assertTrue($this->connection->exec('UPDATE media_files SET library_id = 7, file_mtime = 1000000'));
        $this->connection->exec("UPDATE media_files SET file_mtime = 1000000 - 7200 WHERE filename = 'Old.mkv'");
        $this->connection->exec("UPDATE media_files SET file_mtime = 1000000 - 1800 WHERE filename = 'Slip.mkv'");
        $this->connection->exec("UPDATE media_files SET file_mtime = 1000100 WHERE filename = 'New.mkv'");
        $this->connection->exec("INSERT INTO mediaserver_files (media_file_id, connection_id, service, remote_file_id, created_at, updated_at) VALUES ({$this->fileId('Listed.mkv')}, 1, 'plex', '1', '2026-10-10', '2026-10-10'), ({$this->fileId('Listed.mkv')}, 2, 'jellyfin', '2', '2026-10-10', '2026-10-10')");
        $this->libraryMarks = ['plex_main' => 'scan-1'];
        $this->walkedThrough = ['plex_main' => 1000000];
        $files = array_map($this->fileId(...), ['Old.mkv', 'Listed.mkv', 'Slip.mkv', 'New.mkv']);

        $service = $this->service();
        self::assertSame(5, $service->recordMisses($files, [MediaServerService::from('plex'), MediaServerService::from('jellyfin')], false, $service->openScan(ScanFence::everyLibrary(), $files, true)));
        self::assertSame([[1, 'New.mkv'], [1, 'Slip.mkv'], [2, 'New.mkv'], [2, 'Old.mkv'], [2, 'Slip.mkv']], $this->pendingRows(), 'Jellyfin could not list its libraries, so its misses wait undecided');
        self::assertSame(3, (int) $this->connection->querySingle("SELECT COUNT(*) FROM owed_media_server_reads WHERE connection_id = 2 AND first_fill = 1 AND remote_library_id = ''"));
        self::assertEqualsCanonicalizing(['plex_main', 'jf_main'], $this->libraryListings, 'each server is listed once');
    }

    /**
     * A first fill's file the server left out is its answer, unless the server holds the
     * file's title and lists none of its files. The server then holds the title at another
     * folder, as after a rename that kept the files' times, and the file waits for its next
     * scan. A title the server lists a file of, or does not hold, is answered.
     */
    public function testAFirstFillWaitsOnTheFilesOfATitleTheServerHoldsAtAnotherFolder(): void
    {
        $this->seedTitleChain(10, '/m/Movies/Renamed', '/m/Movies/Renamed/Renamed.mkv');
        $this->seedTitleChain(11, '/m/Movies/Listed', '/m/Movies/Listed/Listed.mkv');
        $this->seedFile(11, '/m/Movies/Listed/Extra.mkv');
        $this->seedTitleChain(12, '/m/Movies/Unheld', '/m/Movies/Unheld/Unheld.mkv');
        self::assertTrue($this->connection->exec("INSERT INTO libraries (id, name) VALUES (7, 'Movies')"));
        self::assertTrue($this->connection->exec('UPDATE media_files SET library_id = 7, file_mtime = 1000'));
        $this->connection->exec("INSERT INTO mediaserver_files (media_file_id, connection_id, service, remote_file_id, created_at, updated_at) VALUES ({$this->fileId('Listed.mkv')}, 1, 'plex', '1', '2026-10-10', '2026-10-10')");
        $this->connection->exec("INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_id, created_at, updated_at) VALUES (10, 1, 'plex', '10', '2026-10-10', '2026-10-10'), (11, 1, 'plex', '11', '2026-10-10', '2026-10-10')");
        $this->libraryMarks = ['plex_main' => 'scan-1'];
        $this->walkedThrough = ['plex_main' => 1000000];
        $files = array_map($this->fileId(...), ['Renamed.mkv', 'Listed.mkv', 'Extra.mkv', 'Unheld.mkv']);

        $service = $this->service();
        self::assertSame(1, $service->recordMisses($files, [MediaServerService::from('plex')], false, $service->openScan(ScanFence::everyLibrary(), $files, true)));
        self::assertSame([[1, 'Renamed.mkv']], $this->pendingRows());
    }

    /** A server that lists its libraries but gives no scan time keeps the first-fill rule. */
    public function testAFirstFillOnAServerWithNoScanTimeWaitsOnNothingItLeftOut(): void
    {
        $this->seedTitleChain(10, '/m/Movies/New', '/m/Movies/New/New.mkv');
        $this->seedTitleChain(11, '/m/Movies/Listed', '/m/Movies/Listed/Listed.mkv');
        self::assertTrue($this->connection->exec("INSERT INTO libraries (id, name) VALUES (7, 'Movies')"));
        self::assertTrue($this->connection->exec('UPDATE media_files SET library_id = 7, file_mtime = 2000000000'));
        $this->connection->exec("INSERT INTO mediaserver_files (media_file_id, connection_id, service, remote_file_id, created_at, updated_at) VALUES ({$this->fileId('Listed.mkv')}, 1, 'plex', '1', '2026-10-10', '2026-10-10')");
        $this->libraryMarks = ['plex_main' => 'scan-1'];

        $service = $this->service();
        $files = [$this->fileId('New.mkv'), $this->fileId('Listed.mkv')];
        self::assertSame(0, $service->recordMisses($files, [MediaServerService::from('plex')], false, $service->openScan(ScanFence::everyLibrary(), $files, true)));
    }

    /**
     * A change the app made is never a first fill, so it waits where a scan that changed the
     * same files would not.
     */
    public function testAnAppChangeWaitsWhereAFirstFillWouldNot(): void
    {
        $this->seedTitleChain(10, '/m/Movies/Ten', '/m/Movies/Ten/Ten.mkv');
        $this->seedTitleChain(11, '/m/Movies/Eleven', '/m/Movies/Eleven/Eleven.mkv');
        self::assertTrue($this->connection->exec("INSERT INTO libraries (id, name) VALUES (8, 'Movies')"));
        self::assertTrue($this->connection->exec('UPDATE media_files SET library_id = 8'));
        $this->connection->exec("INSERT INTO mediaserver_files (media_file_id, connection_id, service, remote_file_id, created_at, updated_at) VALUES ({$this->fileId('Eleven.mkv')}, 1, 'plex', '1', '2026-10-10', '2026-10-10')");
        $plex = [MediaServerService::from('plex')];
        $files = [$this->fileId('Ten.mkv'), $this->fileId('Eleven.mkv')];
        $this->libraryMarks = ['plex_main' => 'scan-1'];
        $service = $this->service();

        self::assertSame(0, $service->recordMisses($files, $plex, false, $service->openScan(ScanFence::everyLibrary(), $files, true)));
        self::assertSame(1, $service->recordMisses($files, $plex, true));
    }

    /**
     * A server whose library folders do not hold the file never lists it, so no read waits
     * on it, while a server whose folders hold it still waits.
     */
    public function testAServerWhoseLibraryFoldersDoNotHoldTheFileRecordsNothing(): void
    {
        $this->folders = ['plex' => ['/m/Movies'], 'jellyfin' => ['/m/Music']];
        $this->seedTitleChain(10, '/m/Movies/Ten (2020)', '/m/Movies/Ten (2020)/Ten.mkv');

        self::assertSame(1, $this->service()->recordMisses([$this->fileId('Ten.mkv')], [MediaServerService::from('plex'), MediaServerService::from('jellyfin')], false));
        self::assertSame([[1, 'Ten.mkv']], $this->pendingRows());
    }

    /** A server the library path does not name records nothing, even with folders that hold the file. */
    public function testAServerThePathDoesNotNameRecordsNothing(): void
    {
        $this->servedBy = [1];
        $this->seedTitleChain(10, '/m/Movies/Ten (2020)', '/m/Movies/Ten (2020)/Ten.mkv');

        self::assertSame(1, $this->service()->recordMisses([$this->fileId('Ten.mkv')], [MediaServerService::from('plex'), MediaServerService::from('jellyfin')], false));
        self::assertSame([[1, 'Ten.mkv']], $this->pendingRows());

        $this->servedBy = [];
        self::assertSame(0, $this->service()->recordMisses([$this->fileId('Ten.mkv')], [MediaServerService::from('plex'), MediaServerService::from('jellyfin')], false), 'a path that names no server waits on none');
    }

    /**
     * A server folder spelled in another letter case holds the file on Windows, where the two
     * are one folder, and not on Linux, where they are two.
     */
    public function testAServerFolderInAnotherLetterCaseHoldsTheFileOnlyWhereNamesFold(): void
    {
        $this->enabledTypes = ['plex'];
        $this->folders = ['plex' => ['/M/MOVIES']];
        $this->seedTitleChain(10, '/m/Movies/Ten (2020)', '/m/Movies/Ten (2020)/Ten.mkv');

        $expected = HostPlatform::current()->isWindows() ? 1 : 0;
        self::assertSame($expected, $this->service()->recordMisses([$this->fileId('Ten.mkv')], [MediaServerService::from('plex')], false));
    }

    /** A folder the server names in its own paths holds the file once the path mapping translates it. */
    public function testALibraryFolderIsTranslatedThroughThePathMapping(): void
    {
        $this->enabledTypes = ['plex'];
        $this->folders = ['plex' => ['/data/Movies']];
        $this->pathMappings = [['remote' => '/data', 'local' => '/m']];
        $this->seedTitleChain(10, '/m/Movies/Ten (2020)', '/m/Movies/Ten (2020)/Ten.mkv');

        self::assertSame(1, $this->service()->recordMisses([$this->fileId('Ten.mkv')], [MediaServerService::from('plex')], false));
    }

    /**
     * A server whose folders cannot be read keeps the library-path rule, so a brief outage
     * loses no read. A server that reports no folder holds nothing.
     */
    public function testAServerWhoseFoldersCannotBeReadKeepsTheLibraryPathRule(): void
    {
        $this->folders = ['plex' => null, 'jellyfin' => []];
        $this->seedTitleChain(10, '/m/Movies/Ten (2020)', '/m/Movies/Ten (2020)/Ten.mkv');

        self::assertSame(1, $this->service()->recordMisses([$this->fileId('Ten.mkv')], [MediaServerService::from('plex'), MediaServerService::from('jellyfin')], false));
        self::assertSame([[1, 'Ten.mkv']], $this->pendingRows());
    }

    /** A server whose phase the scan does not run records nothing, so no read waits on it. */
    public function testOnlyTheServersTheScanReadRecordAMiss(): void
    {
        $this->seedTitleChain(10, '/m/Movies/Ten (2020)', '/m/Movies/Ten (2020)/Ten.mkv');

        self::assertSame(1, $this->service()->recordMisses([$this->fileId('Ten.mkv')], [MediaServerService::from('plex')], false));
        self::assertSame([[1, 'Ten.mkv']], $this->pendingRows());
    }

    /**
     * Nothing is due before the first wait has passed, so the scan that recorded a miss does
     * not read it straight back. Once due, each server gets its own titles.
     */
    public function testARecordedMissFallsDueAfterTheFirstWaitForItsOwnServer(): void
    {
        $this->seedTitleChain(10, '/m/Movies/Ten (2020)', '/m/Movies/Ten (2020)/Ten.mkv');
        $service = $this->service();
        $service->recordMisses([$this->fileId('Ten.mkv')], [MediaServerService::from('plex')], false);

        self::assertSame([], $service->due()->rows);

        $this->makeEveryRowDue();
        $batch = $service->due();
        self::assertCount(1, $batch->rows);
        self::assertSame(['plex_main' => ['/m/Movies/Ten (2020)']], $batch->titlePathsByConnection(MediaServerService::from('plex')));
        self::assertSame([], $batch->titlePathsByConnection(MediaServerService::from('jellyfin')));
    }

    /**
     * Two connections of one type each read only the titles their own rows name, so the
     * music server's waiting films never widen the main server's scope.
     */
    public function testEachConnectionOfOneTypeReadsOnlyItsOwnTitles(): void
    {
        $this->plexMusic = true;
        $this->connection->exec("INSERT INTO connections (id, config_key, name, type) VALUES (3, 'plex_music', 'Plex Music', 'plex')");
        $this->seedTitleChain(10, '/m/Movies/Ten (2020)', '/m/Movies/Ten (2020)/Ten.mkv');
        $this->seedTitleChain(11, '/m/Shows/Eleven', '/m/Shows/Eleven/S01E01.mkv');
        $this->seedTitleChain(12, '/m/Movies/Twelve (2022)', '/m/Movies/Twelve (2022)/Twelve.mkv');
        $this->connection->exec(sprintf(
            "INSERT INTO owed_media_server_reads (connection_id, media_file_id, title_path, owed_at, reads, next_read_at) VALUES
                (1, %d, '/m/Shows/Eleven', '2026-10-17 00:00:00', 0, '2000-01-01 00:00:00'),
                (3, %d, '/m/Movies/Ten (2020)', '2026-10-17 00:00:00', 0, '2000-01-01 00:00:00'),
                (3, %d, '/m/Movies/Twelve (2022)', '2026-10-17 00:00:00', 0, '2000-01-01 00:00:00')",
            $this->fileId('S01E01.mkv'),
            $this->fileId('Ten.mkv'),
            $this->fileId('Twelve.mkv'),
        ));

        $batch = $this->service()->due();

        self::assertSame(
            ['plex_main' => ['/m/Shows/Eleven'], 'plex_music' => ['/m/Movies/Ten (2020)', '/m/Movies/Twelve (2022)']],
            $batch->titlePathsByConnection(MediaServerService::from('plex')),
        );
    }

    /**
     * A read that listed the file ends its row. One that did not moves it to the next wait,
     * and after the last wait the row leaves the clock, so a file no server will ever list costs
     * a bounded number of reads. A server that cannot list its libraries ties it to no library,
     * for the next listing to place.
     */
    public function testARowEndsWhenTheServerListsTheFileOrItsReadsRunOut(): void
    {
        $this->seedTitleChain(10, '/m/Movies/Ten (2020)', '/m/Movies/Ten (2020)/Ten.mkv');
        $this->seedTitleChain(11, '/m/Movies/Eleven (2021)', '/m/Movies/Eleven (2021)/Eleven.mkv');
        $service = $this->service();
        $service->recordMisses([$this->fileId('Ten.mkv'), $this->fileId('Eleven.mkv')], [MediaServerService::from('plex')], false);

        $this->makeEveryRowDue();
        $batch = $service->due();
        $this->connection->exec("INSERT INTO mediaserver_files (media_file_id, connection_id, service, remote_file_id, created_at, updated_at) VALUES ({$this->fileId('Ten.mkv')}, 1, 'plex', '9', '2026-10-10', '2026-10-10')");
        $service->settle($batch, self::READ);

        self::assertSame([[1, 'Eleven.mkv']], $this->pendingRows());
        self::assertSame(1, (int) $this->connection->querySingle('SELECT reads FROM owed_media_server_reads'));
        self::assertGreaterThan(DbClock::now(), RowCast::string($this->connection->querySingle('SELECT next_read_at FROM owed_media_server_reads')));

        for ($read = 2; $read <= count(SettingsRegistry::MEDIASERVER_OWED_READ_DELAYS_SECONDS); $read++) {
            $this->makeEveryRowDue();
            $service->settle($service->due(), self::READ);
        }
        self::assertSame([[1, 'Eleven.mkv']], $this->pendingRows());
        self::assertSame('', $this->connection->querySingle('SELECT remote_library_id FROM owed_media_server_reads'), 'the last read ties the file to a library scan');
    }

    /**
     * A file a media server has not listed is read again at most three times, 1, 5, and 15
     * minutes after the scan, because Plex listed new files by the first read while Jellyfin and
     * Emby had not by the second, and from 15 minutes on Get Recent Changes from Managers and
     * Servers reads each server's change feed, which names the file once the server holds it.
     * After the third read the file waits on its library's next scan. Six reads, at 1, 2, 5, 15,
     * 30, and 60 minutes, brought a task of their own every few minutes for each scan the folder
     * watcher started as the episodes of a season arrived.
     */
    public function testAFileIsReadAgainAtOneFiveAndFifteenMinutesAndThenWaitsOnItsLibrary(): void
    {
        $this->seedTitleChain(10, '/m/Movies/Ten', '/m/Movies/Ten/Ten.mkv');
        $this->scanRequests = ScanRequests::All;
        $this->libraryMarks = ['plex_main' => 'scan-1'];
        $service = $this->service();
        $service->recordMisses([$this->fileId('Ten.mkv')], [MediaServerService::from('plex')], false);

        $waits = [$this->secondsToNextRead()];
        for ($read = 1; $read <= 3; $read++) {
            $this->makeEveryRowDue();
            $service->settle($service->due(), self::READ);
            if ($read < 3) {
                $waits[] = $this->secondsToNextRead();
            }
        }

        $waits = array_map(static fn(int $wait): int => (int) (round($wait / 10) * 10), $waits);
        self::assertSame([60, 240, 600], $waits, 'each read waits from the read before');
        $afterTheScan = [];
        $sum = 0;
        foreach ($waits as $wait) {
            $afterTheScan[] = $sum += $wait;
        }
        self::assertSame([60, 300, 900], $afterTheScan, 'so the three reads come 1, 5, and 15 minutes after the scan');
        self::assertSame('lib-plex_main', $this->connection->querySingle('SELECT remote_library_id FROM owed_media_server_reads'), 'after the third read the file waits on the next scan of its library');
        $this->follow($service);
        self::assertCount(0, $this->followUps, 'and no fourth read is planned');
    }

    /**
     * A row an older build recorded with more timed reads than three, which has had its third
     * read, gets no fourth: no follow-up is planned for it, and the next settle ties it to its
     * library's next scan without a read.
     */
    public function testARowPastItsThirdReadGetsNoFourthAndWaitsOnItsLibraryFromTheNextSettle(): void
    {
        $this->seedTitleChain(10, '/m/Movies/Ten', '/m/Movies/Ten/Ten.mkv');
        $this->seedTitleChain(11, '/m/Movies/Eleven', '/m/Movies/Eleven/Eleven.mkv');
        $this->scanRequests = ScanRequests::All;
        $this->libraryMarks = ['plex_main' => 'scan-1'];
        $service = $this->service();
        $service->recordMisses([$this->fileId('Ten.mkv'), $this->fileId('Eleven.mkv')], [MediaServerService::from('plex')], false);
        $this->connection->exec('UPDATE owed_media_server_reads SET reads = 4 WHERE media_file_id = ' . $this->fileId('Ten.mkv'));
        $this->makeEveryRowDue();

        $this->follow($service);
        self::assertSame([['/m/Movies/Eleven']], array_map(static fn(array $followUp): array => $followUp[0], $this->followUps->getArrayCopy()), 'only the row with reads left is read again');
        $batch = $service->due();
        self::assertSame(['plex_main' => ['/m/Movies/Eleven']], $batch->titlePathsByConnection(MediaServerService::from('plex')));

        $service->settle($batch, self::READ);

        self::assertSame('lib-plex_main', $this->connection->querySingle('SELECT remote_library_id FROM owed_media_server_reads WHERE media_file_id = ' . $this->fileId('Ten.mkv')), 'the older row waits on its library');
        self::assertSame(1, (int) $this->connection->querySingle('SELECT reads FROM owed_media_server_reads WHERE media_file_id = ' . $this->fileId('Eleven.mkv')), 'the other row had its first read');
    }

    /**
     * The reads several scans owe close together run as one task. Watch scans of the episodes
     * of two shows, a minute and a half apart, each owe their files a read, and the follow-up
     * that reads the first also reads the second.
     */
    public function testTheReadsOfTwoScansAMinuteAndAHalfApartRunAsOneTask(): void
    {
        $this->seedTitleChain(10, '/m/Shows/One', '/m/Shows/One/One1.mkv');
        $this->seedTitleChain(11, '/m/Shows/Two', '/m/Shows/Two/Two1.mkv');
        $service = $this->service();
        $service->recordMisses([$this->fileId('One1.mkv'), $this->fileId('Two1.mkv')], [MediaServerService::from('plex')], false);
        $this->setNextRead('One1.mkv', 60);
        $this->setNextRead('Two1.mkv', 150);

        $this->follow($service);

        self::assertSame([['/m/Shows/One', '/m/Shows/Two']], array_map(static fn(array $followUp): array => $followUp[0], $this->followUps->getArrayCopy()));
    }

    /** A row whose connection was turned off is ended rather than read through another server. */
    public function testARowOfADisabledConnectionIsEnded(): void
    {
        $this->seedTitleChain(10, '/m/Movies/Ten (2020)', '/m/Movies/Ten (2020)/Ten.mkv');
        $this->service()->recordMisses([$this->fileId('Ten.mkv')], [MediaServerService::from('plex')], false);
        $this->makeEveryRowDue();

        $this->enabledTypes = ['jellyfin'];
        $service = $this->service();
        $service->settle(new \App\MediaServer\Sync\MediaServerOwedReadBatch(
            [['connection_id' => 1, 'media_file_id' => $this->fileId('Ten.mkv'), 'title_path' => '/m/Movies/Ten (2020)', 'reads' => 0, 'app_change' => false, 'owed_at' => DbClock::now()]],
            [],
        ), self::READ);

        self::assertSame([], $this->pendingRows());
    }

    /**
     * A row whose path stopped naming its connection is read by nothing, so the next settle
     * ends it rather than letting it wait out its reads and report a file the server never
     * listed. A row of the connection the path still names keeps waiting.
     */
    public function testARowWhosePathNoLongerNamesItsConnectionIsEnded(): void
    {
        $this->seedTitleChain(10, '/m/Movies/Ten (2020)', '/m/Movies/Ten (2020)/Ten.mkv');
        self::assertSame(2, $this->service()->recordMisses([$this->fileId('Ten.mkv')], [MediaServerService::from('plex'), MediaServerService::from('jellyfin')], false));
        $this->connection->exec('UPDATE owed_media_server_reads SET reads = 2 WHERE connection_id = 1');
        $this->makeEveryRowDue();

        $this->servedBy = [2];
        $this->testLogger = $this->createMock(LoggerInterface::class);
        $this->testLogger->expects(self::never())->method('notice');
        $service = $this->service();
        $service->settle($service->due(), self::READ);

        self::assertSame([[2, 'Ten.mkv']], $this->pendingRows());
    }

    /**
     * Library paths that cannot be read are not paths that stopped naming the connection, so a
     * settle leaves every row as it was rather than ending rows nothing has read.
     */
    public function testASettleWhoseLibraryPathsCannotBeReadEndsNothing(): void
    {
        $this->seedTitleChain(10, '/m/Movies/Ten (2020)', '/m/Movies/Ten (2020)/Ten.mkv');
        self::assertSame(2, $this->service()->recordMisses([$this->fileId('Ten.mkv')], [MediaServerService::from('plex'), MediaServerService::from('jellyfin')], false));
        $this->makeEveryRowDue();
        $before = $this->connection->querySingle('SELECT group_concat(reads || next_read_at) FROM owed_media_server_reads');

        $this->pathsRead = false;
        $service = $this->service();
        $service->settle($service->due(), self::READ);

        self::assertSame([[1, 'Ten.mkv'], [2, 'Ten.mkv']], $this->pendingRows());
        self::assertSame($before, $this->connection->querySingle('SELECT group_concat(reads || next_read_at) FROM owed_media_server_reads'));
    }

    /** A row that waits on its library's scans is not ended while the library paths cannot be read. */
    public function testALibraryWaitIsNotEndedWhileTheLibraryPathsCannotBeRead(): void
    {
        $this->seedTitleChain(10, '/m/Movies/Ten', '/m/Movies/Ten/Ten.mkv');
        $this->watchStatus = FolderWatchStatus::No;
        $this->libraryMarks = ['plex_main' => 'scan-1'];
        self::assertSame(1, $this->service()->recordMisses([$this->fileId('Ten.mkv')], [MediaServerService::from('plex')], false));
        $this->libraryMarks = ['plex_main' => 'scan-2'];

        $this->pathsRead = false;
        $this->service()->due(libraryScans: true);

        self::assertSame([[1, 'Ten.mkv']], $this->pendingRows());
    }

    /** The titles one scan recorded fall due together, so one follow-up scan reads them all. */
    public function testTheFollowUpScanCoversTheTitlesOneScanRecorded(): void
    {
        $this->seedTitleChain(10, '/m/Movies/Ten (2020)', '/m/Movies/Ten (2020)/Ten.mkv');
        $this->seedTitleChain(11, '/m/Movies/Eleven (2021)', '/m/Movies/Eleven (2021)/Eleven.mkv');
        $service = $this->service();
        $service->recordMisses([$this->fileId('Ten.mkv'), $this->fileId('Eleven.mkv')], [MediaServerService::from('plex')], false);

        $this->follow($service);

        self::assertCount(1, $this->followUps);
        [$paths, $delay] = $this->followUps[0] ?? [[], -1];
        self::assertSame(['/m/Movies/Eleven (2021)', '/m/Movies/Ten (2020)'], $paths);
        self::assertGreaterThanOrEqual(SettingsRegistry::MEDIASERVER_OWED_READ_DELAYS_SECONDS[0] - 5, $delay);
        self::assertLessThanOrEqual(SettingsRegistry::MEDIASERVER_OWED_READ_DELAYS_SECONDS[0], $delay);
    }

    /**
     * A server that waits longer before it reads the folder a library scan names is read after that
     * wait and a margin, and so is each later read, because Emby starts its wait over on the library
     * scan a read that comes first sends. A server whose wait is not known keeps the fixed delays.
     */
    public function testAServerThatWaitsLongerIsReadAfterItsWaitEachTime(): void
    {
        $this->seedTitleChain(10, '/m/Movies/Ten (2020)', '/m/Movies/Ten (2020)/Ten.mkv');
        $this->connection->exec("UPDATE connections SET properties_json = '{\"mediaserver.folder_read_wait\": 300}' WHERE config_key = 'jf_main'");
        $service = $this->service();

        $before = time();
        self::assertSame(2, $service->recordMisses([$this->fileId('Ten.mkv')], [MediaServerService::from('plex'), MediaServerService::from('jellyfin')], false));

        $due = $this->nextReadInSeconds($before);
        self::assertEqualsWithDelta(SettingsRegistry::MEDIASERVER_OWED_READ_DELAYS_SECONDS[0], $due[1], 2, 'Plex keeps the fixed first read.');
        self::assertEqualsWithDelta(300 + SettingsRegistry::MEDIASERVER_FOLDER_READ_MARGIN_SECONDS, $due[2], 2, 'Jellyfin is read after its wait.');

        $this->makeEveryRowDue();
        $before = time();
        $service->settle($service->due(), self::READ);

        $due = $this->nextReadInSeconds($before);
        self::assertEqualsWithDelta(SettingsRegistry::MEDIASERVER_OWED_READ_DELAYS_SECONDS[1], $due[1], 2);
        self::assertEqualsWithDelta(300 + SettingsRegistry::MEDIASERVER_FOLDER_READ_MARGIN_SECONDS, $due[2], 2);
    }

    /**
     * Seconds from `$from` to each connection row's next read.
     *
     * @return array<int, int>
     */
    private function nextReadInSeconds(int $from): array
    {
        $due = [];
        $rows = $this->connection->query('SELECT connection_id, next_read_at FROM owed_media_server_reads');
        while ($rows !== false && ($row = $rows->fetchArray(SQLITE3_ASSOC)) !== false) {
            $due[RowCast::int($row['connection_id'])] = (DbClock::parse(RowCast::string($row['next_read_at'])) ?? 0) - $from;
        }

        return $due;
    }

    /**
     * The check of the changed files against the folders a server holds keys each folder once, so
     * its time does not grow with the number of folders. It compared each file with each folder and
     * keyed both every time, which made a lab guest's check of hundreds of thousands of changed files against one
     * server's folders take 237 s. The two runs are compared with each other rather than with a
     * clock, so a busy machine slows both alike.
     */
    public function testTheCheckOfTheFilesDoesNotGrowWithTheFoldersTheServerHolds(): void
    {
        $fileIds = $this->seedMovies(1_500);
        $one = $this->fastestCheck($fileIds, ['/m']);
        // The folder that holds the files comes last, because a comparison of each file with each
        // folder stops at the first that holds it.
        $many = $this->fastestCheck($fileIds, [...array_map(static fn(int $n): string => '/elsewhere/Folder ' . $n, range(1, 3_000)), '/m']);

        self::assertSame(1_500, $this->rowCount(), 'every file lies under the folder /m, which the server holds');
        self::assertLessThan(4 * $one, $many, sprintf('1,500 files took %.0f ms against 3,001 folders and %.0f ms against one.', $many / 1e6, $one / 1e6));
    }

    /**
     * The fastest of two checks of these files against a Plex that holds these folders, in
     * nanoseconds.
     *
     * @param list<int> $fileIds
     * @param list<string> $folders
     */
    private function fastestCheck(array $fileIds, array $folders): float
    {
        $this->folders['plex'] = $folders;
        $service = $this->service();
        $fastest = INF;
        for ($run = 0; $run < 2; $run++) {
            $this->connection->exec('DELETE FROM owed_media_server_reads');
            $start = hrtime(true);
            $service->recordMisses($fileIds, [MediaServerService::from('plex')], false);
            $fastest = min($fastest, (float) (hrtime(true) - $start));
        }

        return $fastest;
    }

    /**
     * A settle moves every row that waits again to one due time, however long it takes to
     * write them, so the rows of one read never spread into a cascade of follow-up scans.
     */
    public function testOneSettleMovesEveryWaitingRowToOneDueTime(): void
    {
        $fileIds = $this->seedMovies(40);
        $service = $this->service();
        $service->recordMisses($fileIds, [MediaServerService::from('plex'), MediaServerService::from('jellyfin')], false);
        self::assertSame(80, $this->rowCount());

        $this->makeEveryRowDue();
        $service->settle($service->due(), self::READ);

        self::assertSame(80, $this->rowCount());
        self::assertSame(1, (int) $this->connection->querySingle('SELECT COUNT(DISTINCT next_read_at) FROM owed_media_server_reads'));
    }

    /**
     * The follow-up reads the titles due first and those due within the coalescing window
     * after them, and starts when the last of those falls due. A title due later waits for
     * the follow-up after it.
     */
    public function testTheFollowUpReadsOnlyTheTitlesDueAndStartsWhenTheLastOfThemFallsDue(): void
    {
        $this->seedTitleChain(10, '/m/Movies/Ten (2020)', '/m/Movies/Ten (2020)/Ten.mkv');
        $this->seedTitleChain(11, '/m/Movies/Eleven (2021)', '/m/Movies/Eleven (2021)/Eleven.mkv');
        $this->seedTitleChain(12, '/m/Movies/Twelve (2022)', '/m/Movies/Twelve (2022)/Twelve.mkv');
        $service = $this->service();
        $service->recordMisses([$this->fileId('Ten.mkv'), $this->fileId('Eleven.mkv'), $this->fileId('Twelve.mkv')], [MediaServerService::from('plex')], false);
        $window = SettingsRegistry::MEDIASERVER_OWED_READ_COALESCE_SECONDS;
        $this->setNextRead('Ten.mkv', 100);
        $this->setNextRead('Eleven.mkv', 100 + $window - 10);
        $this->setNextRead('Twelve.mkv', 100 + $window + 10);

        $this->follow($service);

        self::assertCount(1, $this->followUps);
        [$paths, $delay] = $this->followUps[0] ?? [[], -1];
        self::assertSame(['/m/Movies/Eleven (2021)', '/m/Movies/Ten (2020)'], $paths);
        self::assertGreaterThanOrEqual(100 + $window - 15, $delay);
        self::assertLessThanOrEqual(100 + $window - 10, $delay);
    }

    /**
     * A server the no-match check holds matched no file at all, so no miss of it is recorded
     * and no row of it is read: its rows end at the next settle.
     */
    public function testAConnectionTheNoMatchCheckHoldsRecordsNothingAndItsRowsEnd(): void
    {
        $this->seedTitleChain(10, '/m/Movies/Ten (2020)', '/m/Movies/Ten (2020)/Ten.mkv');
        $service = $this->service();
        $service->recordMisses([$this->fileId('Ten.mkv')], [MediaServerService::from('plex'), MediaServerService::from('jellyfin')], false);
        $this->makeEveryRowDue();

        $this->connection->exec("INSERT INTO runtime.mediaserver_unmatched_syncs (connection_config_key, first_seen_at, last_seen_at) VALUES ('plex_main', '2026-10-10 00:00:00', '2026-10-10 00:00:00')");
        $this->seedTitleChain(11, '/m/Movies/Eleven (2021)', '/m/Movies/Eleven (2021)/Eleven.mkv');
        self::assertSame(1, $service->recordMisses([$this->fileId('Eleven.mkv')], [MediaServerService::from('plex'), MediaServerService::from('jellyfin')], false), 'Jellyfin alone');

        $batch = $service->due();
        self::assertSame([], $batch->titlePathsByConnection(MediaServerService::from('plex')));
        self::assertSame(['jf_main' => ['/m/Movies/Ten (2020)']], $batch->titlePathsByConnection(MediaServerService::from('jellyfin')));
        $service->settle($batch, self::READ);

        self::assertSame([[2, 'Eleven.mkv'], [2, 'Ten.mkv']], $this->pendingRows());
    }

    /**
     * The bound: the rows one scan recorded cost one follow-up scan per delay step and no
     * more, whatever their number, and the table is empty after the last.
     */
    public function testTheRowsOfOneScanCostOneFollowUpPerDelayStep(): void
    {
        $service = $this->service();
        $service->recordMisses($this->seedMovies(60), [MediaServerService::from('plex'), MediaServerService::from('jellyfin')], false);

        $steps = 0;
        while ($this->clockRowCount() > 0) {
            $before = count($this->followUps);
            $this->follow($service);
            self::assertCount($before + 1, $this->followUps, 'one follow-up for every waiting row');
            [$paths] = $this->followUps[$before] ?? [[]];
            self::assertCount(60, $paths);
            $this->makeEveryRowDue();
            $service->settle($service->due(), self::READ);
            $steps++;
            self::assertLessThanOrEqual(count(SettingsRegistry::MEDIASERVER_OWED_READ_DELAYS_SECONDS), $steps);
        }

        self::assertSame(count(SettingsRegistry::MEDIASERVER_OWED_READ_DELAYS_SECONDS), $steps);
    }

    /**
     * The background runner plans the next follow-up every 15 seconds under a PHP memory limit
     * of 128 MB, and a first scan of a large library leaves a row for each file each media
     * server has not listed yet. Loading every row into PHP held over a kilobyte a row, and the
     * runner stopped at its limit, so the plan is read as aggregates, and what it holds grows
     * with the titles of one batch, not with the rows.
     */
    public function testPlanningAFollowUpOverManyWaitingRowsHoldsLittleMemory(): void
    {
        $titles = 5000;
        $filesPerTitle = 20;
        $this->connection->exec("WITH RECURSIVE n(i) AS (SELECT 0 UNION ALL SELECT i + 1 FROM n WHERE i < " . ($titles * $filesPerTitle - 1) . ")
            INSERT INTO owed_media_server_reads (connection_id, media_file_id, title_path, owed_at, reads, next_read_at, app_change)
            SELECT c.id, 1000000 + n.i, '/m/Shows/A Show With A Long Title Number ' || (n.i / {$filesPerTitle}), '2026-10-10 00:00:00', 0, '2000-01-01 00:00:00', 0
              FROM n CROSS JOIN (SELECT 1 AS id UNION ALL SELECT 2) c");
        self::assertSame(2 * $titles * $filesPerTitle, $this->rowCount());
        $service = $this->service();

        gc_collect_cycles();
        $before = memory_get_usage();
        memory_reset_peak_usage();
        $plan = $service->nextFollowUp();
        $held = memory_get_peak_usage() - $before;

        self::assertNotNull($plan);
        self::assertCount($titles, $plan->titlePaths);
        self::assertSame('Plex, Jellyfin: 100,000 files in 5,000 titles (A Show With A Long Title Number 0). Read 1 of 3.', $plan->summary);
        self::assertLessThan(8 * 1048576, $held, sprintf('planning held %.1f MB', $held / 1048576));
    }

    /** With nothing waiting there is no follow-up scan. */
    public function testNothingWaitingQueuesNoScan(): void
    {
        $this->follow($this->service());

        self::assertCount(0, $this->followUps);
    }

    public function testTheQueuedSummaryNamesItsServersFilesTitlesAndRead(): void
    {
        $this->seedTitleChain(10, '/m/Movies/Ten', '/m/Movies/Ten/Ten.mkv');
        $service = $this->service();
        self::assertSame(2, $service->recordMisses([$this->fileId('Ten.mkv')], MediaServerService::cases(), false));
        $this->follow($service);
        self::assertSame('Plex, Jellyfin: 1 file in 1 title (Ten). Read 1 of 3.', ($this->followUps[0] ?? null)[2] ?? null);
    }

    /**
     * A server neither asked to scan nor watching its folders lists a new file only after its
     * next library scan. Each scan it finishes without listing the file counts, the second
     * is its answer, and no timed follow-up is queued meanwhile.
     */
    public function testAServerNeitherAskedNorWatchingWaitsOnItsLibrarysNextScans(): void
    {
        $this->seedTitleChain(10, '/m/Movies/Ten', '/m/Movies/Ten/Ten.mkv');
        $this->scanRequests = ScanRequests::App;
        $this->watchStatus = FolderWatchStatus::No;
        $this->libraryMarks = ['plex_main' => 'scan-1'];
        $this->testLogger = $this->createMock(LoggerInterface::class);
        $this->testLogger->expects(self::once())->method('notice')->with(
            NameMark::fromStars('Plex scanned the library holding "/m/Movies/Ten" 2 times and did not list 1 changed file. *Scan & Update* reads it.'),
            'MediaServerOwedReads',
        );
        $service = $this->service();
        self::assertSame(1, $service->recordMisses([$this->fileId('Ten.mkv')], [MediaServerService::from('plex')], false));
        $this->follow($service);
        self::assertCount(0, $this->followUps);

        self::assertSame([], $service->due(libraryScans: true)->titlePathsByConnection(MediaServerService::from('plex')), 'an unscanned library reads nothing');
        $this->libraryMarks = ['plex_main' => 'scan-2'];
        $batch = $service->due(libraryScans: true);
        self::assertSame(['plex_main' => ['/m/Movies/Ten']], $batch->titlePathsByConnection(MediaServerService::from('plex')));
        self::assertSame([], $service->due()->titlePathsByConnection(MediaServerService::from('plex')), 'the timed read never takes it');
        $service->settle($batch, self::READ);
        self::assertSame([1, 'scan-2'], [
            (int) $this->connection->querySingle('SELECT reads FROM owed_media_server_reads'),
            $this->connection->querySingle('SELECT library_mark FROM owed_media_server_reads'),
        ]);

        self::assertSame([], $service->due(libraryScans: true)->titlePathsByConnection(MediaServerService::from('plex')));
        $this->libraryMarks = ['plex_main' => 'scan-3'];
        $service->settle($service->due(libraryScans: true), self::READ);
        self::assertSame(0, $this->rowCount());
    }

    /**
     * A Jellyfin or Emby scan stamp has three parts, the end of the server's whole-library scan
     * task, the library's newest item, and its item count, because a refresh of one library or a
     * path scan runs no task and leaves only a changed library behind. A move of any part is a
     * scan of the library, so a server that never runs its task still ends a waiting row.
     */
    public function testAMoveOfAnyPartOfTheScanStampCountsAScan(): void
    {
        $this->seedTitleChain(10, '/m/Movies/Ten', '/m/Movies/Ten/Ten.mkv');
        $this->scanRequests = ScanRequests::App;
        $this->watchStatus = FolderWatchStatus::No;
        $this->libraryMarks = ['plex_main' => 'end-1|100|5'];
        $service = $this->service();
        self::assertSame(1, $service->recordMisses([$this->fileId('Ten.mkv')], [MediaServerService::from('plex')], false));
        $this->follow($service);

        // The count moved alone, as a path scan that added another folder leaves it.
        $this->libraryMarks = ['plex_main' => 'end-1|100|6'];
        $service->settle($service->due(libraryScans: true), self::READ);
        self::assertSame(1, (int) $this->connection->querySingle('SELECT reads FROM owed_media_server_reads'));
        // The newest item moved alone, as a refresh of the one library that found a new file leaves it.
        $this->libraryMarks = ['plex_main' => 'end-1|200|6'];
        $service->settle($service->due(libraryScans: true), self::READ);
        self::assertSame(0, $this->rowCount());
    }

    /**
     * A row recorded before the stamp had more than one part holds the task's end alone, and it
     * is compared with the first part only, so the first scan after an upgrade counts no scan the
     * server did not run.
     */
    public function testAOnePartScanStampComparesWithTheFirstPartOnly(): void
    {
        $this->seedTitleChain(10, '/m/Movies/Ten', '/m/Movies/Ten/Ten.mkv');
        $this->scanRequests = ScanRequests::App;
        $this->watchStatus = FolderWatchStatus::No;
        $this->libraryMarks = ['plex_main' => 'end-1'];
        $service = $this->service();
        self::assertSame(1, $service->recordMisses([$this->fileId('Ten.mkv')], [MediaServerService::from('plex')], false));
        $this->follow($service);

        $this->libraryMarks = ['plex_main' => 'end-1|100|5'];
        $service->settle($service->due(libraryScans: true), self::READ);
        self::assertSame(0, (int) $this->connection->querySingle('SELECT reads FROM owed_media_server_reads'));
        self::assertSame('end-1|100|5', $this->connection->querySingle('SELECT scan_mark FROM owed_media_server_reads'));
    }

    /**
     * Get Recent Changes from Managers and Servers settles the rows waiting on a library scan, as
     * a Library Scan does, and takes no row a timed read owes, which Finish Media Server Reads takes.
     */
    public function testTheLibraryWaitsAloneCanBeTaken(): void
    {
        $this->seedTitleChain(10, '/m/Movies/Ten', '/m/Movies/Ten/Ten.mkv');
        $this->seedTitleChain(11, '/m/Movies/Eleven', '/m/Movies/Eleven/Eleven.mkv');
        $this->watchStatus = FolderWatchStatus::No;
        $this->libraryMarks = ['plex_main' => 'scan-1'];
        $service = $this->service();
        self::assertSame(1, $service->recordMisses([$this->fileId('Ten.mkv')], [MediaServerService::from('plex')], false));
        $this->watchStatus = FolderWatchStatus::Yes;
        self::assertSame(1, $this->service()->recordMisses([$this->fileId('Eleven.mkv')], [MediaServerService::from('plex')], false));
        self::assertSame(1, (int) $this->connection->querySingle('SELECT COUNT(*) FROM owed_media_server_reads WHERE remote_library_id IS NULL'), 'Eleven waits on a timed read');
        $this->connection->exec("UPDATE owed_media_server_reads SET next_read_at = '2000-01-01 00:00:00'");

        $this->libraryMarks = ['plex_main' => 'scan-2'];
        $batch = $service->due(libraryScans: true, timed: false);

        self::assertSame(['plex_main' => ['/m/Movies/Ten']], $batch->titlePathsByConnection(MediaServerService::from('plex')));
        self::assertSame([], $batch->rows);
    }

    /**
     * On a server whose change feed the scan read up to the present, a row waiting on a library
     * scan joins the scope only when the feed names its file's title, because the feed names
     * each item the server saved, and no longer because the library's mark moved. The server's
     * scans still count toward the row's end with no read, and after two it ends as the
     * server's answer.
     */
    public function testOnAServerWhoseFeedWasReadUpToThePresentARowJoinsWhenTheFeedNamesItsTitle(): void
    {
        $this->seedTitleChain(10, '/m/Movies/Ten', '/m/Movies/Ten/Ten.mkv');
        $this->seedTitleChain(11, '/m/Movies/Eleven', '/m/Movies/Eleven/Eleven.mkv');
        $this->scanRequests = ScanRequests::App;
        $this->watchStatus = FolderWatchStatus::No;
        $this->libraryMarks = ['plex_main' => 'scan-1'];
        $this->testLogger = $this->createMock(LoggerInterface::class);
        $this->testLogger->expects(self::exactly(2))->method('notice')->with(
            self::stringContains('scanned the library holding "/m/Movies/'),
            'MediaServerOwedReads',
        );
        $service = $this->service();
        self::assertSame(2, $service->recordMisses([$this->fileId('Ten.mkv'), $this->fileId('Eleven.mkv')], [MediaServerService::from('plex')], false));

        $this->libraryMarks = ['plex_main' => 'scan-2'];
        $batch = $service->due(libraryScans: true);
        self::assertSame(['plex_main' => ['/m/Movies/Eleven', '/m/Movies/Ten']], self::sortedPaths($batch->titlePathsByConnection(MediaServerService::from('plex'))), 'the mark moved, which is today\'s rule');
        $heeded = $service->heedFeeds($batch, ['plex_main' => ['/m/Movies/Ten']]);
        self::assertSame(['plex_main' => ['/m/Movies/Ten']], $heeded->titlePathsByConnection(MediaServerService::from('plex')), 'only the title the feed named joins');
        $service->settle($heeded, self::READ);
        self::assertSame([['Eleven.mkv', 1, 'scan-2'], ['Ten.mkv', 1, 'scan-2']], $this->libraryWaits(), 'the server\'s scan counts for both, with a read of one');

        $this->libraryMarks = ['plex_main' => 'scan-3'];
        $heeded = $service->heedFeeds($service->due(libraryScans: true), ['plex_main' => []]);
        self::assertSame([], $heeded->titlePathsByConnection(MediaServerService::from('plex')), 'a feed that names neither reads neither');
        $service->settle($heeded, []);
        self::assertSame(0, $this->rowCount(), 'the second scan without the files is the server\'s answer');
    }

    /** A row whose library has not moved joins when the feed names its title, and a read that lists nothing counts no scan. */
    public function testARowWhoseLibraryHasNotMovedJoinsWhenTheFeedNamesItsTitle(): void
    {
        $this->seedTitleChain(10, '/m/Movies/Ten', '/m/Movies/Ten/Ten.mkv');
        $this->scanRequests = ScanRequests::App;
        $this->watchStatus = FolderWatchStatus::No;
        $this->libraryMarks = ['plex_main' => 'scan-1'];
        $service = $this->service();
        self::assertSame(1, $service->recordMisses([$this->fileId('Ten.mkv')], [MediaServerService::from('plex')], false));

        $batch = $service->due(libraryScans: true);
        self::assertSame([], $batch->titlePathsByConnection(MediaServerService::from('plex')));
        $heeded = $service->heedFeeds($batch, ['plex_main' => ['/m/Movies/Ten']]);
        self::assertSame(['plex_main' => ['/m/Movies/Ten']], $heeded->titlePathsByConnection(MediaServerService::from('plex')));
        $service->settle($heeded, self::READ);

        self::assertSame([['Ten.mkv', 0, 'scan-1']], $this->libraryWaits());
    }

    /** A connection whose feed the scan did not read up to the present keeps today's rule. */
    public function testAConnectionWithNoFeedReadUpToThePresentKeepsTheMarkRule(): void
    {
        $this->seedTitleChain(10, '/m/Movies/Ten', '/m/Movies/Ten/Ten.mkv');
        $this->scanRequests = ScanRequests::App;
        $this->watchStatus = FolderWatchStatus::No;
        $this->libraryMarks = ['plex_main' => 'scan-1'];
        $service = $this->service();
        self::assertSame(1, $service->recordMisses([$this->fileId('Ten.mkv')], [MediaServerService::from('plex')], false));
        $this->libraryMarks = ['plex_main' => 'scan-2'];

        $heeded = $service->heedFeeds($service->due(libraryScans: true), ['jf_main' => []]);

        self::assertSame(['plex_main' => ['/m/Movies/Ten']], $heeded->titlePathsByConnection(MediaServerService::from('plex')));
    }

    /**
     * Each waiting row's file name, its count of the server's scans, and its library mark.
     *
     * @return list<array{0: string, 1: int, 2: string}>
     */
    private function libraryWaits(): array
    {
        $rows = [];
        $result = $this->connection->query('SELECT f.file_path, o.reads, o.library_mark FROM owed_media_server_reads o JOIN media_files f ON f.id = o.media_file_id ORDER BY f.file_path');
        self::assertNotFalse($result);
        while (($row = $result->fetchArray(SQLITE3_ASSOC)) !== false) {
            $rows[] = [basename(RowCast::string($row['file_path'])), RowCast::int($row['reads']), RowCast::string($row['library_mark'])];
        }
        usort($rows, static fn(array $a, array $b): int => strcmp($a[0], $b[0]));

        return $rows;
    }

    /**
     * @param array<string, list<string>> $paths
     * @return array<string, list<string>>
     */
    private static function sortedPaths(array $paths): array
    {
        foreach ($paths as &$list) {
            sort($list);
        }

        return $paths;
    }

    /**
     * A server left out of a scan is sent no request for its due rows and keeps them as they
     * are, so the follow-up duty reads them at the time they were due.
     */
    public function testAServerLeftOutOfAScanKeepsItsDueRowsForTheFollowUp(): void
    {
        $this->seedTitleChain(10, '/m/Movies/Ten', '/m/Movies/Ten/Ten.mkv');
        $service = $this->service();
        self::assertSame(2, $service->recordMisses([$this->fileId('Ten.mkv')], [MediaServerService::from('plex'), MediaServerService::from('jellyfin')], false));
        $this->connection->exec("UPDATE owed_media_server_reads SET next_read_at = '2026-10-10 00:00:00'");

        $batch = $service->due(libraryScans: true, leftOut: [MediaServerService::from('plex')]);
        self::assertSame([], $batch->titlePathsByConnection(MediaServerService::from('plex')));
        self::assertSame(['jf_main' => ['/m/Movies/Ten']], $batch->titlePathsByConnection(MediaServerService::from('jellyfin')));
        $service->settle($batch, ['jf_main']);

        self::assertSame([0, '2026-10-10 00:00:00'], [
            (int) $this->connection->querySingle('SELECT reads FROM owed_media_server_reads WHERE connection_id = 1'),
            $this->connection->querySingle('SELECT next_read_at FROM owed_media_server_reads WHERE connection_id = 1'),
        ], 'the settle of a scan that left Plex out moves none of its rows');
        self::assertSame('Plex: 1 file in 1 title (Ten). Read 1 of 3.', $service->nextFollowUp()?->summary);
        self::assertSame(['plex_main' => ['/m/Movies/Ten']], $service->due()->titlePathsByConnection(MediaServerService::from('plex')), 'the follow-up task reads it');
    }

    /** A scan that leaves out a server whose rows wait on its library's scans lists no library of it. */
    public function testAServerLeftOutOfAScanIsNotAskedForItsLibraries(): void
    {
        $this->seedTitleChain(10, '/m/Movies/Ten', '/m/Movies/Ten/Ten.mkv');
        $this->scanRequests = ScanRequests::App;
        $this->watchStatus = FolderWatchStatus::No;
        $this->libraryMarks = ['plex_main' => 'scan-1'];
        $service = $this->service();
        self::assertSame(1, $service->recordMisses([$this->fileId('Ten.mkv')], [MediaServerService::from('plex')], false));
        $this->libraryMarks = ['plex_main' => 'scan-2'];
        $this->libraryListings = [];

        self::assertSame([], $service->due(libraryScans: true, leftOut: [MediaServerService::from('plex')])->libraryRows);
        self::assertSame([], $this->libraryListings);
        self::assertSame(1, $this->rowCount());
        self::assertSame(['plex_main' => ['/m/Movies/Ten']], $service->due(libraryScans: true)->titlePathsByConnection(MediaServerService::from('plex')), 'the next scan that asks Plex reads it');
    }

    /** An answer of a server left out of a scan is neither read again nor forgotten by it. */
    public function testAnAnswerOfAServerLeftOutOfAScanIsKept(): void
    {
        $this->seedSeries();
        $this->connection->exec("INSERT INTO runtime.mediaserver_title_absences (connection_id, media_title_id, answered_at) VALUES (2, 20, '2026-10-10 00:00:00')");
        $this->seedServerTitle(20, '2026-10-11 00:00:00');

        $this->service()->due(libraryScans: true, leftOut: [MediaServerService::from('jellyfin')]);
        self::assertSame([], $this->pendingRows());
        self::assertCount(1, $this->absences());

        $this->service()->due(libraryScans: true);
        self::assertSame([[2, 'S01E01.mkv'], [2, 'S01E02.mkv']], $this->pendingRows(), 'the next scan that asks Jellyfin records its files');
        self::assertSame([], $this->absences());
    }

    /** A file the server lists, by a Scan & Update for example, ends its row before any library is listed. */
    public function testAWaitingFileTheServerListsEndsWithoutAListing(): void
    {
        $this->seedTitleChain(10, '/m/Movies/Ten', '/m/Movies/Ten/Ten.mkv');
        $this->watchStatus = FolderWatchStatus::No;
        $this->libraryMarks = ['plex_main' => 'scan-1'];
        $service = $this->service();
        self::assertSame(1, $service->recordMisses([$this->fileId('Ten.mkv')], [MediaServerService::from('plex')], false));
        $this->connection->exec("INSERT INTO mediaserver_files (media_file_id, connection_id, service, remote_file_id, created_at, updated_at) VALUES ({$this->fileId('Ten.mkv')}, 1, 'plex', '9', '2026-10-10', '2026-10-10')");
        $this->libraryListings = [];

        self::assertSame([], $service->due(libraryScans: true)->libraryRows);
        self::assertSame(0, $this->rowCount());
        self::assertSame([], $this->libraryListings);
    }

    /** No waiting row costs no listing, and a scan with rows lists each of their servers once. */
    public function testOnlyAServerWithWaitingRowsIsListedAndOnlyOnce(): void
    {
        $this->watchStatus = FolderWatchStatus::No;
        $this->libraryMarks = ['plex_main' => 'scan-1', 'jf_main' => 'scan-1'];
        $service = $this->service();
        $service->due(libraryScans: true);
        self::assertSame([], $this->libraryListings);

        $ids = $this->seedMovies(3);
        self::assertSame(3, $service->recordMisses($ids, [MediaServerService::from('plex')], false));
        $this->libraryListings = [];
        $service->due(libraryScans: true);
        self::assertSame(['plex_main'], $this->libraryListings);
    }

    /** A mark the server could not give is never a scan, and the first mark it gives is waited from. */
    public function testAMarkTheServerCouldNotGiveIsNoScan(): void
    {
        $this->seedTitleChain(10, '/m/Movies/Ten', '/m/Movies/Ten/Ten.mkv');
        $this->watchStatus = FolderWatchStatus::No;
        $this->libraryMarks = ['plex_main' => ''];
        $service = $this->service();
        self::assertSame(1, $service->recordMisses([$this->fileId('Ten.mkv')], [MediaServerService::from('plex')], false));

        $this->libraryMarks = ['plex_main' => 'scan-1'];
        self::assertSame([], $service->due(libraryScans: true)->libraryRows);
        self::assertSame('scan-1', $this->connection->querySingle('SELECT library_mark FROM owed_media_server_reads'));
        $this->libraryMarks = ['plex_main' => ''];
        self::assertSame([], $service->due(libraryScans: true)->libraryRows);
        $this->libraryMarks = ['plex_main' => 'scan-2'];
        self::assertCount(1, $service->due(libraryScans: true)->libraryRows);
    }

    /**
     * A server that cannot list its libraries records each file with no library, and keeps its
     * waiting rows for the next scan, whose listing places them. A row of a connection turned
     * off, or of a title its library no longer holds, ends.
     */
    public function testAServerThatCannotListKeepsItsRowsAndAnUnreadableRowEnds(): void
    {
        $this->seedTitleChain(10, '/m/Movies/Ten', '/m/Movies/Ten/Ten.mkv');
        $this->watchStatus = FolderWatchStatus::No;
        self::assertSame(1, $this->service()->recordMisses([$this->fileId('Ten.mkv')], [MediaServerService::from('plex')], false));
        self::assertSame('', $this->connection->querySingle('SELECT remote_library_id FROM owed_media_server_reads'));

        $this->libraryMarks = ['plex_main' => 'scan-1', 'jf_main' => 'scan-1'];
        self::assertSame(1, $this->service()->recordMisses([$this->fileId('Ten.mkv')], MediaServerService::cases(), false), 'Plex keeps its row');
        $this->libraryMarks = ['jf_main' => 'scan-1'];
        self::assertSame([], $this->service()->due(libraryScans: true)->libraryRows);
        self::assertSame([[1, 'Ten.mkv'], [2, 'Ten.mkv']], $this->pendingRows());
        $this->libraryMarks = ['plex_main' => 'scan-1', 'jf_main' => 'scan-1'];
        self::assertSame([], $this->service()->due(libraryScans: true)->libraryRows);
        self::assertSame(['lib-plex_main', 'scan-1'], [
            $this->connection->querySingle('SELECT remote_library_id FROM owed_media_server_reads WHERE connection_id = 1'),
            $this->connection->querySingle('SELECT library_mark FROM owed_media_server_reads WHERE connection_id = 1'),
        ], 'the listing places the row and gives it the mark to wait from');

        $this->enabledTypes = ['plex'];
        $this->libraryMarks = ['plex_main' => 'scan-1'];
        $this->connection->exec("UPDATE owed_media_server_reads SET remote_library_id = 'lib-gone' WHERE connection_id = 1");
        self::assertSame([], $this->service()->due(libraryScans: true)->libraryRows);
        self::assertSame([], $this->pendingRows());
    }

    /**
     * A file still unlisted after the last timed read waits on its library's next scans
     * instead of being given up, and writes no notice.
     */
    public function testAFileUnlistedAfterTheLastTimedReadWaitsOnItsLibrarysNextScan(): void
    {
        $this->seedTitleChain(10, '/m/Movies/Ten', '/m/Movies/Ten/Ten.mkv');
        $this->scanRequests = ScanRequests::All;
        $this->libraryMarks = ['plex_main' => 'scan-1'];
        $this->testLogger = $this->createMock(LoggerInterface::class);
        $this->testLogger->expects(self::never())->method('notice');
        $service = $this->service();
        self::assertSame(1, $service->recordMisses([$this->fileId('Ten.mkv')], [MediaServerService::from('plex')], false));
        $this->connection->exec('UPDATE owed_media_server_reads SET reads = 2');
        $this->makeEveryRowDue();
        $service->settle($service->due(), self::READ);

        self::assertSame([0, 'lib-plex_main', 'scan-1'], [
            (int) $this->connection->querySingle('SELECT reads FROM owed_media_server_reads'),
            $this->connection->querySingle('SELECT remote_library_id FROM owed_media_server_reads'),
            $this->connection->querySingle('SELECT library_mark FROM owed_media_server_reads'),
        ]);
        $this->follow($service);
        self::assertCount(0, $this->followUps);
        $this->libraryMarks = ['plex_main' => 'scan-2'];
        self::assertSame(['plex_main' => ['/m/Movies/Ten']], $service->due(libraryScans: true)->titlePathsByConnection(MediaServerService::from('plex')));
    }

    public function testTwelveSpentFilesOfOneTitleWriteOneNotice(): void
    {
        $this->libraryMarks = ['plex_main' => 'scan-1'];
        $this->libraryFolder = '/elsewhere/';
        $this->seedTitleChain(10, '/m/Movies/Ten', '/m/Movies/Ten/One.mkv');
        for ($n = 2; $n <= 12; $n++) {
            $this->seedFile(10, '/m/Movies/Ten/' . $n . '.mkv');
        }
        $ids = [$this->fileId('One.mkv')];
        for ($n = 2; $n <= 12; $n++) {
            $ids[] = $this->fileId($n . '.mkv');
        }
        $this->testLogger = $this->createMock(LoggerInterface::class);
        $this->testLogger->expects(self::once())->method('notice')->with(
            NameMark::fromStars('Plex did not list 12 changed files of "/m/Movies/Ten" after 3 reads. *Scan & Update* reads them.'),
            'MediaServerOwedReads',
        );
        $service = $this->service();
        self::assertSame(12, $service->recordMisses($ids, [MediaServerService::from('plex')], false));
        $this->connection->exec('UPDATE owed_media_server_reads SET reads = 2');
        $this->makeEveryRowDue();
        $service->settle($service->due(), self::READ);
        self::assertSame(0, $this->rowCount());
    }

    public function testOneSpentFileIsNamedInTheSingular(): void
    {
        $this->libraryMarks = ['plex_main' => 'scan-1'];
        $this->libraryFolder = '/elsewhere/';
        $this->seedTitleChain(10, '/m/Movies/Ten', '/m/Movies/Ten/One.mkv');
        $this->testLogger = $this->createMock(LoggerInterface::class);
        $this->testLogger->expects(self::once())->method('notice')->with(
            NameMark::fromStars('Plex did not list 1 changed file of "/m/Movies/Ten" after 3 reads. *Scan & Update* reads it.'),
            'MediaServerOwedReads',
        );
        $service = $this->service();
        self::assertSame(1, $service->recordMisses([$this->fileId('One.mkv')], [MediaServerService::from('plex')], false));
        $this->connection->exec('UPDATE owed_media_server_reads SET reads = 2');
        $this->makeEveryRowDue();
        $service->settle($service->due(), self::READ);
        self::assertSame(0, $this->rowCount());
    }

    /**
     * A read that finds the server holding a series and none of its changed episodes asks that
     * server once to scan the series folder. Jellyfin refreshes the library root for a folder
     * it does not know, which creates the series empty, and only this request fills it.
     */
    public function testALocatedSeriesListingNoChangedFileIsAskedToScanItsFolderOnce(): void
    {
        $this->enabledTypes = ['jellyfin'];
        $this->scanRequests = \App\Connections\Registry\ScanRequests::App;
        $this->seedSeries();
        $notifier = $this->createMock(MediaServerNotifier::class);
        $notifier->expects(self::once())->method('rescanTitlesFor')->with('jf_main', ['/m/Shows/Show'])->willReturn(['/m/Shows/Show']);
        $this->notifier = $notifier;
        $service = $this->service();
        $service->recordMisses([$this->fileId('S01E01.mkv'), $this->fileId('S01E02.mkv')], [MediaServerService::from('jellyfin')], false);

        $this->makeEveryRowDue();
        $batch = $service->due();
        $this->seedServerTitle(20, $batch->readAt);
        $service->settle($batch, self::READ);

        self::assertSame(2, $this->rowCount());
        self::assertSame(2, (int) $this->connection->querySingle('SELECT COUNT(*) FROM owed_media_server_reads WHERE rescan_asked_at IS NOT NULL'));
    }

    /**
     * A read that finds the series row unchanged writes nothing to it and records it as seen,
     * and that record counts as the read finding the series.
     */
    public function testASeriesTheReadFoundUnchangedCountsAsLocated(): void
    {
        $this->enabledTypes = ['jellyfin'];
        $this->scanRequests = \App\Connections\Registry\ScanRequests::App;
        $this->seedSeries();
        $notifier = $this->createMock(MediaServerNotifier::class);
        $notifier->expects(self::once())->method('rescanTitlesFor')->with('jf_main', ['/m/Shows/Show'])->willReturn(['/m/Shows/Show']);
        $this->notifier = $notifier;
        $service = $this->service();
        $service->recordMisses([$this->fileId('S01E01.mkv')], [MediaServerService::from('jellyfin')], false);

        $this->makeEveryRowDue();
        $batch = $service->due();
        $this->seedServerTitle(20, '2026-01-01 00:00:00');
        self::assertTrue($this->sweeps()->openSeenRows(2, $batch->readAt)->isSuccess());
        self::assertTrue($this->connection->exec("INSERT INTO temp.mediaserver_seen_rows (connection_id, row_table, remote_key, seen_at) VALUES (2, 'mediaserver_titles', 'series-20', '{$batch->readAt}')"));
        $service->settle($batch, self::READ);

        self::assertSame(1, (int) $this->connection->querySingle('SELECT COUNT(*) FROM owed_media_server_reads WHERE rescan_asked_at IS NOT NULL'));
    }

    /**
     * A series item with no episodes is linked by its provider id, which after a move names the
     * title the files left. The row still carries the moved title's tvdb id, so it counts, and
     * a row for another series does not.
     */
    public function testAnEmptySeriesLinkedToTheTitleTheFilesLeftCountsByItsProviderId(): void
    {
        $this->enabledTypes = ['jellyfin'];
        $this->scanRequests = \App\Connections\Registry\ScanRequests::All;
        $this->seedSeries();
        $this->connection->exec("UPDATE media_titles SET tvdb_id = 276360 WHERE id = 20");
        $this->connection->exec("INSERT INTO media_titles (id, title_path, tvdb_id, created_at, updated_at) VALUES (21, '/m/Shows/Old', 276360, '2026-07-10 00:00:00', '2026-07-10 00:00:00'), (22, '/m/Shows/Other', 999, '2026-07-10 00:00:00', '2026-07-10 00:00:00')");
        $notifier = $this->createMock(MediaServerNotifier::class);
        $notifier->expects(self::once())->method('rescanTitlesFor')->with('jf_main', ['/m/Shows/Show'])->willReturn(['/m/Shows/Show']);
        $this->notifier = $notifier;
        $service = $this->service();
        $service->recordMisses([$this->fileId('S01E01.mkv')], [MediaServerService::from('jellyfin')], false);

        $this->makeEveryRowDue();
        $batch = $service->due();
        $this->seedServerTitle(22, $batch->readAt, 999);
        $service->settle($batch, self::READ);

        $this->makeEveryRowDue();
        $batch = $service->due();
        $this->seedServerTitle(21, $batch->readAt, 276360);
        $service->settle($batch, self::READ);
    }

    /** A title already asked is not asked again by a later read, while any of its rows waits. */
    public function testASecondReadDoesNotRepeatTheRequest(): void
    {
        $this->enabledTypes = ['jellyfin'];
        $this->scanRequests = \App\Connections\Registry\ScanRequests::All;
        $this->seedSeries();
        $notifier = $this->createMock(MediaServerNotifier::class);
        $notifier->expects(self::once())->method('rescanTitlesFor')->willReturn(['/m/Shows/Show']);
        $this->notifier = $notifier;
        $service = $this->service();
        $service->recordMisses([$this->fileId('S01E01.mkv')], [MediaServerService::from('jellyfin')], false);

        for ($read = 1; $read <= 2; $read++) {
            $this->makeEveryRowDue();
            $batch = $service->due();
            $this->connection->exec('DELETE FROM mediaserver_titles');
            $this->seedServerTitle(20, $batch->readAt);
            $service->settle($batch, self::READ);
        }

        $service->recordMisses([$this->fileId('S01E02.mkv')], [MediaServerService::from('jellyfin')], false);
        $this->makeEveryRowDue();
        $batch = $service->due();
        $this->connection->exec('DELETE FROM mediaserver_titles');
        $this->seedServerTitle(20, $batch->readAt);
        $service->settle($batch, self::READ);

        self::assertSame(2, $this->rowCount(), 'a file recorded later joins the title already asked');
    }

    /** A series that lists one of its changed episodes is being filled, so nothing is sent. */
    public function testAPartlyListedSeriesSendsNothing(): void
    {
        $this->enabledTypes = ['jellyfin'];
        $this->scanRequests = \App\Connections\Registry\ScanRequests::App;
        $this->seedSeries();
        $notifier = $this->createMock(MediaServerNotifier::class);
        $notifier->expects(self::never())->method('rescanTitlesFor');
        $this->notifier = $notifier;
        $service = $this->service();
        $service->recordMisses([$this->fileId('S01E01.mkv'), $this->fileId('S01E02.mkv')], [MediaServerService::from('jellyfin')], false);

        $this->makeEveryRowDue();
        $batch = $service->due();
        $this->seedServerTitle(20, $batch->readAt);
        $this->connection->exec("INSERT INTO mediaserver_files (media_file_id, connection_id, service, remote_file_id, created_at, updated_at) VALUES ({$this->fileId('S01E01.mkv')}, 2, 'jellyfin', '9', '{$batch->readAt}', '{$batch->readAt}')");
        $service->settle($batch, self::READ);

        self::assertSame([[2, 'S01E02.mkv']], $this->pendingRows());
    }

    /** A connection whose Scan Requests is Off is never asked, whatever its read found. */
    public function testScanRequestsOffSendsNothing(): void
    {
        $this->enabledTypes = ['jellyfin'];
        $this->scanRequests = \App\Connections\Registry\ScanRequests::Off;
        $this->seedSeries();
        $notifier = $this->createMock(MediaServerNotifier::class);
        $notifier->expects(self::never())->method('rescanTitlesFor');
        $this->notifier = $notifier;
        $service = $this->service();
        $service->recordMisses([$this->fileId('S01E01.mkv')], [MediaServerService::from('jellyfin')], false);

        $this->makeEveryRowDue();
        $batch = $service->due();
        $this->seedServerTitle(20, $batch->readAt);
        $service->settle($batch, self::READ);

        self::assertSame(0, (int) $this->connection->querySingle('SELECT COUNT(*) FROM owed_media_server_reads WHERE rescan_asked_at IS NOT NULL'));
    }

    /**
     * A new title the server does not hold is asked about once, from its second read on. A scan
     * stopped before its end never asked the server to scan the title's folder, and the scan
     * after it finds the files already indexed, so without this request a server that does not
     * watch its folders would not list them before its own next library scan. On lab guest 785
     * on 2026-12-03 a new movie and album waited through every timed read for that reason.
     */
    public function testATitleTheServerDoesNotHoldIsAskedAboutOnceFromItsSecondRead(): void
    {
        $this->enabledTypes = ['jellyfin'];
        $this->scanRequests = ScanRequests::All;
        $this->seedSeries();
        $notifier = $this->createMock(MediaServerNotifier::class);
        $notifier->expects(self::once())->method('rescanTitlesFor')->with('jf_main', ['/m/Shows/Show'])->willReturn(['/m/Shows/Show']);
        $this->notifier = $notifier;
        $service = $this->service();
        $service->recordMisses([$this->fileId('S01E01.mkv'), $this->fileId('S01E02.mkv')], [MediaServerService::from('jellyfin')], false);

        $this->makeEveryRowDue();
        $service->settle($service->due(), self::READ);
        self::assertSame(0, (int) $this->connection->querySingle('SELECT COUNT(*) FROM owed_media_server_reads WHERE rescan_asked_at IS NOT NULL'), 'the first read leaves the scan its own request');

        $this->makeEveryRowDue();
        $service->settle($service->due(), self::READ);
        self::assertSame(2, (int) $this->connection->querySingle('SELECT COUNT(*) FROM owed_media_server_reads WHERE rescan_asked_at IS NOT NULL'), 'the second read asks');

        // The third read, the last, asks nothing more, which the notifier's single call proves.
        $this->makeEveryRowDue();
        $service->settle($service->due(), self::READ);
    }

    /**
     * Under This App's Changes a scan asks a server only about Tabularr's own changes, so an
     * unheld title is asked about for such a change and never for a file the scan discovered.
     */
    public function testThisAppsChangesAsksAboutAnUnheldTitleOnlyForTabularrsOwnChange(): void
    {
        $this->enabledTypes = ['jellyfin'];
        $this->scanRequests = ScanRequests::App;
        $this->seedSeries();
        $notifier = $this->createMock(MediaServerNotifier::class);
        $notifier->expects(self::once())->method('rescanTitlesFor')->with('jf_main', ['/m/Shows/Show'])->willReturn(['/m/Shows/Show']);
        $this->notifier = $notifier;
        $service = $this->service();
        $service->recordMisses([$this->fileId('S01E01.mkv')], [MediaServerService::from('jellyfin')], false);

        for ($read = 1; $read <= 2; $read++) {
            $this->makeEveryRowDue();
            $service->settle($service->due(), self::READ);
        }
        self::assertSame(0, (int) $this->connection->querySingle('SELECT COUNT(*) FROM owed_media_server_reads WHERE rescan_asked_at IS NOT NULL'), 'a discovered file sends nothing');

        $this->connection->exec('DELETE FROM owed_media_server_reads');
        $service->recordMisses([$this->fileId('S01E02.mkv')], [MediaServerService::from('jellyfin')], true);
        for ($read = 1; $read <= 2; $read++) {
            $this->makeEveryRowDue();
            $service->settle($service->due(), self::READ);
        }

        self::assertSame(1, (int) $this->connection->querySingle('SELECT COUNT(*) FROM owed_media_server_reads WHERE rescan_asked_at IS NOT NULL'));
    }

    /**
     * More unheld titles than a scan asks a server about are a bulk change, which a scan leaves
     * to the server's own scanner, so none of them is asked about.
     */
    public function testMoreUnheldTitlesThanAScanAsksAboutSendNothing(): void
    {
        $this->enabledTypes = ['jellyfin'];
        $this->scanRequests = ScanRequests::All;
        $fileIds = [];
        for ($title = 1; $title <= SettingsRegistry::MEDIA_SERVER_NOTIFY_STORM_CAP + 1; $title++) {
            $this->seedTitleChain(100 + $title, "/m/Shows/Show {$title}", "/m/Shows/Show {$title}/S01E01 {$title}.mkv");
            $fileIds[] = $this->fileId("S01E01 {$title}.mkv");
        }
        $notifier = $this->createMock(MediaServerNotifier::class);
        $notifier->expects(self::never())->method('rescanTitlesFor');
        $this->notifier = $notifier;
        $service = $this->service();
        $service->recordMisses($fileIds, [MediaServerService::from('jellyfin')], false);

        for ($read = 1; $read <= 2; $read++) {
            $this->makeEveryRowDue();
            $service->settle($service->due(), self::READ);
        }

        self::assertSame(SettingsRegistry::MEDIA_SERVER_NOTIFY_STORM_CAP + 1, $this->rowCount());
    }

    /**
     * A title row older than the read was not found by it, and a row on its last read has no
     * read after it to see the result, so neither sends a request.
     */
    public function testAnOlderTitleRowOrTheLastReadSendsNothing(): void
    {
        $this->enabledTypes = ['jellyfin'];
        $this->scanRequests = \App\Connections\Registry\ScanRequests::All;
        $this->seedSeries();
        $notifier = $this->createMock(MediaServerNotifier::class);
        $notifier->expects(self::never())->method('rescanTitlesFor');
        $this->notifier = $notifier;
        $service = $this->service();
        $service->recordMisses([$this->fileId('S01E01.mkv')], [MediaServerService::from('jellyfin')], false);

        $this->makeEveryRowDue();
        $this->seedServerTitle(20, '2026-01-01 00:00:00');
        $service->settle($service->due(), self::READ);

        $this->connection->exec('UPDATE owed_media_server_reads SET reads = 2');
        $this->makeEveryRowDue();
        $batch = $service->due();
        $this->connection->exec('DELETE FROM mediaserver_titles');
        $this->seedServerTitle(20, $batch->readAt);
        $service->settle($batch, self::READ);

        self::assertSame(0, $this->clockRowCount());
    }

    /**
     * SF2. A read that failed is no answer: its clock row counts no read and is tried again
     * after the first delay, and the next read that works counts. A row that has waited past
     * the age limit without a read ends as the server's answer, with a notice.
     */
    public function testAFailedReadCountsNoReadAndAnUnreadRowEndsAtTheAgeLimit(): void
    {
        $this->seedTitleChain(10, '/m/Movies/Ten', '/m/Movies/Ten/Ten.mkv');
        $this->seedTitleChain(11, '/m/Movies/Old', '/m/Movies/Old/Old.mkv');
        $this->testLogger = $this->createMock(LoggerInterface::class);
        $this->testLogger->expects(self::once())->method('notice')->with(
            NameMark::fromStars('Plex gave no answer for 1 changed file of "/m/Movies/Old" in 14 days, so the wait ended. *Scan & Update* reads it.'),
            'MediaServerOwedReads',
        );
        $service = $this->service();
        self::assertSame(2, $service->recordMisses([$this->fileId('Ten.mkv'), $this->fileId('Old.mkv')], [MediaServerService::from('plex')], false));
        $this->connection->exec("UPDATE owed_media_server_reads SET owed_at = '" . DbClock::fromTimestamp(time() - 15 * 86_400) . "' WHERE media_file_id = " . $this->fileId('Old.mkv'));
        $this->makeEveryRowDue();

        $service->settle($service->due(), []);
        self::assertSame([[1, 'Ten.mkv']], $this->pendingRows(), 'the aged row ends');
        self::assertSame(0, (int) $this->connection->querySingle('SELECT reads FROM owed_media_server_reads'), 'a failed read counts no read');
        self::assertGreaterThan(DbClock::fromTimestamp(time() + 30), RowCast::string($this->connection->querySingle('SELECT next_read_at FROM owed_media_server_reads')));
        self::assertSame([[1, 11]], $this->absences());

        $this->makeEveryRowDue();
        $service->settle($service->due(), self::READ);
        self::assertSame(1, (int) $this->connection->querySingle('SELECT reads FROM owed_media_server_reads'));
    }

    /** SF2. A library row a failed read covered waits as it was, and counts no scan. */
    public function testALibraryRowAFailedReadCoveredWaitsAsItWas(): void
    {
        $this->seedTitleChain(10, '/m/Movies/Ten', '/m/Movies/Ten/Ten.mkv');
        $this->watchStatus = FolderWatchStatus::No;
        $this->libraryMarks = ['plex_main' => 'scan-1'];
        $service = $this->service();
        self::assertSame(1, $service->recordMisses([$this->fileId('Ten.mkv')], [MediaServerService::from('plex')], false));

        $this->libraryMarks = ['plex_main' => 'scan-2'];
        $batch = $service->due(libraryScans: true);
        self::assertCount(1, $batch->libraryRows);
        $service->settle($batch, ['jf_main']);
        self::assertSame([0, 'scan-1'], [
            (int) $this->connection->querySingle('SELECT reads FROM owed_media_server_reads'),
            $this->connection->querySingle('SELECT library_mark FROM owed_media_server_reads'),
        ]);
        self::assertCount(1, $service->due(libraryScans: true)->libraryRows, 'the next scan reads it again');
    }

    /**
     * SF2. A first fill on a server that could not list its libraries waits undecided. The next
     * listing decides it as the scan would have: a file older than the server's last scan is
     * its answer, and a newer one waits on the library's scans.
     */
    public function testAnUndecidedFirstFillIsDecidedAtTheNextListing(): void
    {
        $this->enabledTypes = ['jellyfin'];
        $this->seedTitleChain(10, '/m/Movies/Old', '/m/Movies/Old/Old.mkv');
        $this->seedTitleChain(11, '/m/Movies/Listed', '/m/Movies/Listed/Listed.mkv');
        $this->seedTitleChain(12, '/m/Movies/New', '/m/Movies/New/New.mkv');
        self::assertTrue($this->connection->exec("INSERT INTO libraries (id, name) VALUES (7, 'Movies')"));
        self::assertTrue($this->connection->exec('UPDATE media_files SET library_id = 7, file_mtime = 1000000'));
        $this->connection->exec("UPDATE media_files SET file_mtime = 1000000 - 7200 WHERE filename = 'Old.mkv'");
        $this->connection->exec("INSERT INTO mediaserver_files (media_file_id, connection_id, service, remote_file_id, created_at, updated_at) VALUES ({$this->fileId('Listed.mkv')}, 2, 'jellyfin', '2', '2026-10-10', '2026-10-10')");
        $files = array_map($this->fileId(...), ['Old.mkv', 'Listed.mkv', 'New.mkv']);
        $this->libraryMarks = ['jf_main' => 'scan-1'];
        $this->stateUnread = ['jf_main'];
        $service = $this->service();

        self::assertSame(2, $service->recordMisses($files, [MediaServerService::from('jellyfin')], false, $service->openScan(ScanFence::everyLibrary(), $files, true)));
        self::assertSame([], $service->due(libraryScans: true)->libraryRows, 'a state still unread decides nothing');
        self::assertSame(2, (int) $this->connection->querySingle('SELECT COUNT(*) FROM owed_media_server_reads WHERE first_fill = 1'));

        $this->stateUnread = [];
        $this->walkedThrough = ['jf_main' => 1000000];
        self::assertSame([], $service->due(libraryScans: true)->libraryRows);
        self::assertSame([[2, 'New.mkv']], $this->pendingRows());
        self::assertSame(['lib-jf_main', 'scan-1', 0], [
            $this->connection->querySingle('SELECT remote_library_id FROM owed_media_server_reads'),
            $this->connection->querySingle('SELECT library_mark FROM owed_media_server_reads'),
            (int) $this->connection->querySingle('SELECT first_fill FROM owed_media_server_reads'),
        ]);
        self::assertSame([[2, 10]], $this->absences(), 'Old is the answer of a server that scanned after it arrived');
    }

    /**
     * Jellyfin walked the library at mark scan-1 and scanned again before this scan's
     * settle, so its mark is scan-2 and it may list New.mkv already. A server no timed read
     * confirms records New.mkv on the walk's mark, so the next settle reads it.
     */
    public function testALateFirstFillFileWaitsOnTheMarkTheWalkStored(): void
    {
        $this->enabledTypes = ['jellyfin'];
        $this->seedTitleChain(11, '/m/Movies/Listed', '/m/Movies/Listed/Listed.mkv');
        $this->seedTitleChain(12, '/m/Movies/New', '/m/Movies/New/New.mkv');
        self::assertTrue($this->connection->exec("INSERT INTO libraries (id, name) VALUES (7, 'Movies')"));
        self::assertTrue($this->connection->exec('UPDATE media_files SET library_id = 7, file_mtime = 1000000'));
        $this->connection->exec("INSERT INTO mediaserver_files (media_file_id, connection_id, service, remote_file_id, created_at, updated_at) VALUES ({$this->fileId('Listed.mkv')}, 2, 'jellyfin', '2', '2026-10-10', '2026-10-10')");
        $files = array_map($this->fileId(...), ['Listed.mkv', 'New.mkv']);
        $this->scanRequests = ScanRequests::Off;
        $this->watchStatus = FolderWatchStatus::No;
        $this->walkedThrough = ['jf_main' => 1000000 - 3600 * 5];
        $this->walkedMarks = ['jf_main' => 'scan-1'];
        $this->libraryMarks = ['jf_main' => 'scan-2'];
        $service = $this->service();

        self::assertSame(1, $service->recordMisses($files, [MediaServerService::from('jellyfin')], false, $service->openScan(ScanFence::everyLibrary(), $files, true)));
        self::assertSame([[2, 'New.mkv']], $this->pendingRows());
        self::assertSame('scan-1', $this->connection->querySingle('SELECT library_mark FROM owed_media_server_reads'));
        self::assertCount(1, $service->due(libraryScans: true)->libraryRows, 'the next settle reads New.mkv');
    }

    /**
     * A first fill the server's state could not decide is decided at the next listing.
     * A file newer than the walk then waits on the walk's mark, so the settle after reads it
     * though the server's mark already holds the scan that listed it.
     */
    public function testALateFirstFillFileDecidedAtTheNextListingWaitsOnTheMarkTheWalkStored(): void
    {
        $this->enabledTypes = ['jellyfin'];
        $this->seedTitleChain(11, '/m/Movies/Listed', '/m/Movies/Listed/Listed.mkv');
        $this->seedTitleChain(12, '/m/Movies/New', '/m/Movies/New/New.mkv');
        self::assertTrue($this->connection->exec("INSERT INTO libraries (id, name) VALUES (7, 'Movies')"));
        self::assertTrue($this->connection->exec('UPDATE media_files SET library_id = 7, file_mtime = 1000000'));
        $this->connection->exec("INSERT INTO mediaserver_files (media_file_id, connection_id, service, remote_file_id, created_at, updated_at) VALUES ({$this->fileId('Listed.mkv')}, 2, 'jellyfin', '2', '2026-10-10', '2026-10-10')");
        $files = array_map($this->fileId(...), ['Listed.mkv', 'New.mkv']);
        $this->libraryMarks = ['jf_main' => 'scan-1'];
        $this->stateUnread = ['jf_main'];
        $service = $this->service();
        self::assertSame(1, $service->recordMisses($files, [MediaServerService::from('jellyfin')], false, $service->openScan(ScanFence::everyLibrary(), $files, true)));

        $this->stateUnread = [];
        $this->walkedThrough = ['jf_main' => 1000000 - 3600 * 5];
        $this->walkedMarks = ['jf_main' => 'scan-1'];
        $this->libraryMarks = ['jf_main' => 'scan-2'];
        self::assertSame([], $service->due(libraryScans: true)->libraryRows, 'the listing decides the row');
        self::assertSame(['scan-1', 0], [
            $this->connection->querySingle('SELECT library_mark FROM owed_media_server_reads'),
            (int) $this->connection->querySingle('SELECT first_fill FROM owed_media_server_reads'),
        ]);
        self::assertCount(1, $service->due(libraryScans: true)->libraryRows, 'the next settle reads New.mkv');
    }

    /**
     * SF3. A library mark that moves reads the row, but only a moved scan stamp counts a scan,
     * so a label the app wrote counts nothing. The second scan is the server's answer, and the
     * row's title is recorded as one the server does not hold.
     */
    public function testOnlyAMovedScanStampCountsALibraryScan(): void
    {
        $this->seedTitleChain(10, '/m/Movies/Ten', '/m/Movies/Ten/Ten.mkv');
        $this->watchStatus = FolderWatchStatus::No;
        $this->libraryMarks = ['plex_main' => 'changed-1|scan-1'];
        $this->scanStamps = ['plex_main' => 'scan-1'];
        $service = $this->service();
        self::assertSame(1, $service->recordMisses([$this->fileId('Ten.mkv')], [MediaServerService::from('plex')], false));

        $this->libraryMarks = ['plex_main' => 'changed-2|scan-1'];
        $batch = $service->due(libraryScans: true);
        self::assertCount(1, $batch->libraryRows, 'a moved mark reads the title');
        $service->settle($batch, self::READ);
        self::assertSame([0, 'changed-2|scan-1'], [
            (int) $this->connection->querySingle('SELECT reads FROM owed_media_server_reads'),
            $this->connection->querySingle('SELECT library_mark FROM owed_media_server_reads'),
        ], 'the label write counts no scan');

        $this->libraryMarks = ['plex_main' => 'changed-2|scan-2'];
        $this->scanStamps = ['plex_main' => 'scan-2'];
        $service->settle($service->due(libraryScans: true), self::READ);
        self::assertSame(1, (int) $this->connection->querySingle('SELECT reads FROM owed_media_server_reads'));

        $this->libraryMarks = ['plex_main' => 'changed-2|scan-3'];
        $this->scanStamps = ['plex_main' => 'scan-3'];
        $service->settle($service->due(libraryScans: true), self::READ);
        self::assertSame(0, $this->rowCount());
        self::assertSame([[1, 10]], $this->absences());
    }

    /**
     * SF3. A library row whose library never moves, as on a Jellyfin library that is never
     * scanned, ends at the age limit with a notice and the server's answer.
     */
    public function testALibraryRowThatNeverMovesEndsAtTheAgeLimit(): void
    {
        $this->seedTitleChain(10, '/m/Movies/Ten', '/m/Movies/Ten/Ten.mkv');
        $this->enabledTypes = ['jellyfin'];
        $this->watchStatus = FolderWatchStatus::No;
        $this->libraryMarks = ['jf_main' => 'probe-1|'];
        $this->scanStamps = ['jf_main' => ''];
        $this->testLogger = $this->createMock(LoggerInterface::class);
        $this->testLogger->expects(self::once())->method('notice')->with(
            NameMark::fromStars('Jellyfin gave no answer for 1 changed file of "/m/Movies/Ten" in 14 days, so the wait ended. *Scan & Update* reads it.'),
            'MediaServerOwedReads',
        );
        $service = $this->service();
        self::assertSame(1, $service->recordMisses([$this->fileId('Ten.mkv')], [MediaServerService::from('jellyfin')], false));
        self::assertSame([], $service->due(libraryScans: true)->libraryRows);
        self::assertSame(1, $this->rowCount());

        $this->connection->exec("UPDATE owed_media_server_reads SET owed_at = '" . DbClock::fromTimestamp(time() - 15 * 86_400) . "'");
        self::assertSame([], $service->due(libraryScans: true)->libraryRows);
        self::assertSame(0, $this->rowCount());
        self::assertSame([[2, 10]], $this->absences());
    }

    /** SF4. A recorded answer is deleted once the server lists the title. */
    public function testAnAnswerIsForgottenOnceTheServerListsTheTitle(): void
    {
        $this->seedTitleChain(20, '/m/Shows/Show', '/m/Shows/Show/S01E01.mkv');
        $this->connection->exec("INSERT INTO runtime.mediaserver_title_absences (connection_id, media_title_id, answered_at) VALUES (1, 20, '2026-10-10 00:00:00'), (2, 20, '2026-10-10 00:00:00')");
        $this->seedServerTitle(20, '2026-10-11 00:00:00');

        $this->service()->due(libraryScans: true);

        self::assertSame([[1, 20]], $this->absences(), 'Jellyfin lists the title now');
    }

    /**
     * A server that answered it did not hold a title and links it later, while listing none of
     * its files, found it at another folder. The title's files wait for that server's next scan
     * before the answer is forgotten. A link older than the answer, or a title the server lists
     * a file of, records nothing.
     */
    public function testATitleTheServerLinksAfterItsAnswerWaitsForItsFiles(): void
    {
        $this->seedSeries();
        $this->seedTitleChain(21, '/m/Shows/Older', '/m/Shows/Older/S01E01.mkv');
        $this->seedTitleChain(22, '/m/Shows/Listed', '/m/Shows/Listed/S01E01.mkv');
        $this->connection->exec("INSERT INTO runtime.mediaserver_title_absences (connection_id, media_title_id, answered_at) VALUES (2, 20, '2026-10-10 00:00:00'), (2, 21, '2026-10-10 00:00:00'), (2, 22, '2026-10-10 00:00:00')");
        $this->seedServerTitle(20, '2026-10-11 00:00:00');
        $this->seedServerTitle(21, '2026-10-09 00:00:00');
        $this->seedServerTitle(22, '2026-10-11 00:00:00');
        $listed = (int) $this->connection->querySingle("SELECT id FROM media_files WHERE file_path = '/m/Shows/Listed/S01E01.mkv'");
        $this->connection->exec("INSERT INTO mediaserver_files (media_file_id, connection_id, service, remote_file_id, created_at, updated_at) VALUES ({$listed}, 2, 'jellyfin', '1', '2026-10-11', '2026-10-11')");

        $this->service()->due(libraryScans: true);

        self::assertSame([[2, 'S01E01.mkv'], [2, 'S01E02.mkv']], $this->pendingRows());
        self::assertSame(0, (int) $this->connection->querySingle('SELECT COUNT(DISTINCT p.media_file_id) FROM owed_media_server_reads p JOIN media_files f ON f.id = p.media_file_id WHERE f.file_path NOT LIKE \'/m/Shows/Show/%\''));
        self::assertSame([], $this->absences());
    }

    /**
     * SF8. A library row whose answer cannot be read is left as it was, rather than counted as
     * a scan the server finished without listing its file.
     */
    public function testALibraryRowWhoseAnswerCannotBeReadWaitsAsItWas(): void
    {
        $this->seedTitleChain(10, '/m/Movies/Ten', '/m/Movies/Ten/Ten.mkv');
        $this->watchStatus = FolderWatchStatus::No;
        $this->libraryMarks = ['plex_main' => 'scan-1'];
        $service = $this->service();
        self::assertSame(1, $service->recordMisses([$this->fileId('Ten.mkv')], [MediaServerService::from('plex')], false));
        $this->connection->exec('UPDATE owed_media_server_reads SET reads = 1');
        $this->libraryMarks = ['plex_main' => 'scan-2'];
        $batch = $service->due(libraryScans: true);
        self::assertCount(1, $batch->libraryRows);

        self::assertTrue($this->connection->exec('ALTER TABLE mediaserver_files RENAME TO mediaserver_files_away'));
        $service->settle($batch, self::READ);
        self::assertTrue($this->connection->exec('ALTER TABLE mediaserver_files_away RENAME TO mediaserver_files'));

        self::assertSame([1, 'scan-1'], [
            (int) $this->connection->querySingle('SELECT reads FROM owed_media_server_reads'),
            $this->connection->querySingle('SELECT library_mark FROM owed_media_server_reads'),
        ]);
        self::assertSame([], $this->absences());
    }

    /**
     * SF1 and SF7. A first scan that dies before its settle leaves its library unrecorded. The
     * next scan owes every live file of it, reads its paths on every server, and still decides
     * it as a first fill, so a file a server that scanned the library left out is its answer,
     * not a wait. Once settled, the library owes nothing.
     */
    public function testAnInterruptedFirstFillIsSettledByTheNextScan(): void
    {
        $this->seedTitleChain(10, '/m/Movies/Ten', '/m/Movies/Ten/Ten.mkv');
        $this->seedTitleChain(11, '/m/Movies/Eleven', '/m/Movies/Eleven/Eleven.mkv');
        $this->seedTitleChain(12, '/m/Movies/Twelve', '/m/Movies/Twelve/Twelve.mkv');
        self::assertTrue($this->connection->exec("INSERT INTO libraries (id, name) VALUES (7, 'Movies')"));
        $this->servePath(7, '/m');
        self::assertTrue($this->connection->exec('UPDATE media_files SET library_id = 7'));
        $this->connection->exec("INSERT INTO mediaserver_files (media_file_id, connection_id, service, remote_file_id, created_at, updated_at) VALUES ({$this->fileId('Ten.mkv')}, 1, 'plex', '1', '2026-10-10', '2026-10-10')");
        $this->enabledTypes = ['plex'];
        $this->libraryMarks = ['plex_main' => 'scan-1'];
        $service = $this->service();

        $service->openScan(ScanFence::everyLibrary(), [$this->fileId('Ten.mkv'), $this->fileId('Eleven.mkv')], true);

        $fill = $service->openScan(ScanFence::everyLibrary(), [$this->fileId('Twelve.mkv')], true);
        self::assertEqualsCanonicalizing([$this->fileId('Ten.mkv'), $this->fileId('Eleven.mkv')], $fill->owedFor(1));
        self::assertSame(['/m'], $fill->scopePaths[1] ?? [], 'a library no scan settled is read from its root');
        self::assertSame(['plex_main' => ['/m']], $fill->scopePathsFor(MediaServerService::from('plex')), 'each server reads it on its own scope');
        self::assertFalse($fill->filledBefore(7, 1));
        $changed = [$this->fileId('Twelve.mkv')];
        self::assertSame(0, $service->recordMisses($changed, [MediaServerService::from('plex')], false, $fill), 'Plex scanned the library and left both out');
        $service->closeScan($fill, $changed);
        self::assertSame([[1, 11], [1, 12]], $this->absences());

        $next = $service->openScan(ScanFence::everyLibrary(), [], true);
        self::assertSame([[], []], [$next->owedFileIds, $next->scopePaths]);
        self::assertTrue($next->filledBefore(7, 1));
    }

    /**
     * FABLE-SCAN 1. A server whose pass read no server library over the library's folders, as a
     * wrong path mapping leaves it, keeps its first fill of the library open for three more scans,
     * and the fourth closes it with a warning that names the server and the library, while a
     * server that read the library closes its own fill at the first scan.
     */
    public function testAFirstFillWhosePassReadNoServerLibraryThereStaysOpenForThreeMoreScansAndThenWarns(): void
    {
        $this->seedTitleChain(10, '/m/Movies/Ten', '/m/Movies/Ten/Ten.mkv');
        self::assertTrue($this->connection->exec("INSERT INTO libraries (id, name) VALUES (7, 'Movies')"));
        $this->servePath(7, '/m');
        self::assertTrue($this->connection->exec('UPDATE media_files SET library_id = 7'));
        $warnings = [];
        $fills = $this->namedFills($warnings);
        $changed = [$this->fileId('Ten.mkv')];
        $read = ['plex_main' => ['/srv/elsewhere'], 'jf_main' => ['/m/Movies']];

        foreach ([1, 2, 3] as $scan) {
            $fill = $fills->open($scan === 1 ? $changed : [], true)
                ->afterReads(['plex_main', 'jf_main'], [], [MediaServerService::from('plex'), MediaServerService::from('jellyfin')], [], $read);
            $fills->close($fill, $scan === 1 ? $changed : []);
            self::assertSame([[7, 2]], $this->fillPairs(), sprintf('scan %d: Jellyfin read the library and Plex read none of it', $scan));
            self::assertSame([[7, 1, $scan]], $this->fillTries(), sprintf('scan %d counted for Plex alone', $scan));
            self::assertCount(0, $warnings, 'no warning before the fourth scan');
        }
        $fill = $fills->open([], true)
            ->afterReads(['plex_main', 'jf_main'], [], [MediaServerService::from('plex'), MediaServerService::from('jellyfin')], [], $read);
        $fills->close($fill, []);

        self::assertSame([[7, 1], [7, 2]], $this->fillPairs(), 'the fourth scan closes the fill');
        self::assertSame([], $this->fillTries());
        self::assertCount(1, $warnings);
        self::assertStringContainsString('Lab Plex', $warnings[0]);
        self::assertStringContainsString('"Movies"', $warnings[0]);
        self::assertStringContainsString('4 scans in a row', $warnings[0]);
    }

    /**
     * A scan whose pass reads a server library over the folders closes a fill that earlier scans
     * left open, and its count goes with it, so a later wrong mapping counts from one again.
     */
    public function testAFirstFillClosesOnceAPassReadsTheLibraryAndItsCountEnds(): void
    {
        $this->seedTitleChain(10, '/m/Movies/Ten', '/m/Movies/Ten/Ten.mkv');
        self::assertTrue($this->connection->exec("INSERT INTO libraries (id, name) VALUES (7, 'Movies')"));
        $this->servePath(7, '/m');
        self::assertTrue($this->connection->exec('UPDATE media_files SET library_id = 7'));
        $warnings = [];
        $fills = $this->namedFills($warnings);
        $changed = [$this->fileId('Ten.mkv')];
        $servers = [MediaServerService::from('plex'), MediaServerService::from('jellyfin')];

        $fills->close($fills->open($changed, true)->afterReads(['plex_main', 'jf_main'], [], $servers, [], ['plex_main' => [], 'jf_main' => []]), $changed);
        self::assertSame([], $this->fillPairs(), 'a server that lists no library reads nothing');
        self::assertSame([[7, 1, 1], [7, 2, 1]], $this->fillTries());

        $fills->close($fills->open([], true)->afterReads(['plex_main', 'jf_main'], [], $servers, [], ['plex_main' => ['/m'], 'jf_main' => [\App\MediaServer\Support\MediaServerSyncStats::EVERY_FOLDER]]), []);

        self::assertSame([[7, 1], [7, 2]], $this->fillPairs(), 'a library at the server\'s folder, or at the root of its disk, is read');
        self::assertSame([], $this->fillTries());
        self::assertSame([], $warnings);
    }

    /**
     * A server whose pass this process did not see, such as one a scan's lanes read, and a fill
     * taken before the reads, close as they did, because nothing says they read nothing.
     */
    public function testAFillWhosePassWasNotSeenClosesAsBefore(): void
    {
        $this->seedTitleChain(10, '/m/Movies/Ten', '/m/Movies/Ten/Ten.mkv');
        self::assertTrue($this->connection->exec("INSERT INTO libraries (id, name) VALUES (7, 'Movies')"));
        $this->servePath(7, '/m');
        self::assertTrue($this->connection->exec('UPDATE media_files SET library_id = 7'));
        $warnings = [];
        $fills = $this->namedFills($warnings);
        $changed = [$this->fileId('Ten.mkv')];

        $fills->close($fills->open($changed, true)->afterReads(['plex_main', 'jf_main'], [], [MediaServerService::from('plex'), MediaServerService::from('jellyfin')], [], ['jf_main' => []]), $changed);

        self::assertSame([[7, 1]], $this->fillPairs(), 'Plex was not seen, so its fill closes as before, and Jellyfin read nothing');
        self::assertSame([[7, 2, 1]], $this->fillTries());
    }

    /**
     * The fills with a logger that keeps each warning, Plex and Jellyfin named as the Connections
     * page names them, and the library 7 named Movies.
     *
     * @param list<string> $warnings
     * @param-out list<string> $warnings
     */
    private function namedFills(array &$warnings): MediaServerLibraryFills
    {
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($this->connection);
        $logger = self::createStub(LoggerInterface::class);
        $logger->method('warning')->willReturnCallback(static function (string $message) use (&$warnings): void {
            $warnings[] = $message;
        });
        $libraries = self::createStub(LibraryRepository::class);
        $libraries->method('loadNameMap')->willReturn([7 => 'Movies']);
        $registry = self::createStub(ConnectionRegistry::class);
        $registry->method('getConnection')->willReturnCallback(static fn(?string $key): ?Connection => match ($key) {
            'plex_main' => new Connection('plex_main', 'Lab Plex', 'plex', true, 'server.lab', 1, false, '', 'key', ''),
            'jf_main' => new Connection('jf_main', 'Lab Jellyfin', 'jellyfin', true, 'server.lab', 1, false, '', 'key', ''),
            default => null,
        });

        return new MediaServerLibraryFills(new MediaServerLibraryFillRepository($main, new SqliteRunnerFactory(), $logger), $libraries, new ResultHandler($logger), $logger, $registry);
    }

    /** @return list<array{int, int}> each fill record as library id and connection id */
    private function fillPairs(): array
    {
        $rows = [];
        $result = $this->connection->query('SELECT library_id, connection_id FROM runtime.mediaserver_library_fills ORDER BY library_id, connection_id');
        while ($result !== false && ($row = $result->fetchArray(SQLITE3_ASSOC)) !== false) {
            $rows[] = [RowCast::int($row['library_id'] ?? null), RowCast::int($row['connection_id'] ?? null)];
        }

        return $rows;
    }

    /** @return list<array{int, int, int}> each count of scans that read nothing, as library id, connection id, and count */
    private function fillTries(): array
    {
        $rows = [];
        $result = $this->connection->query('SELECT library_id, connection_id, tries FROM runtime.mediaserver_library_fill_tries ORDER BY library_id, connection_id');
        while ($result !== false && ($row = $result->fetchArray(SQLITE3_ASSOC)) !== false) {
            $rows[] = [RowCast::int($row['library_id'] ?? null), RowCast::int($row['connection_id'] ?? null), RowCast::int($row['tries'] ?? null)];
        }

        return $rows;
    }

    /**
     * SF1. The walk opens a settled library's row before it writes there, so a scan killed after
     * its walk added a file, and before its media-server phases, leaves the row open. The next
     * scan owes the files added since the last settle and reads their title folders, not the
     * library's root, and their misses wait as those of a library the servers had scanned
     * before. A later walk does not reopen the row, so its time stays.
     */
    public function testAScanKilledAfterItsWalkWroteOwesTheNextScanTheFilesItAdded(): void
    {
        $this->settledMoviesLibrary();
        $this->enabledTypes = ['plex'];
        $service = $this->service();

        self::assertSame([7 => [1, 2]], $this->fills()->openLibraryOf('/m/Movies/Eleven/Eleven.mkv'), 'the dead scan opens the rows before its write');
        $this->seedTitleChain(11, '/m/Movies/Eleven', '/m/Movies/Eleven/Eleven.mkv');
        $this->connection->exec("UPDATE media_files SET library_id = 7, created_at = '2026-11-02 00:00:00' WHERE filename = 'Eleven.mkv'");
        $openedAt = $this->connection->querySingle('SELECT open_since FROM runtime.mediaserver_library_fills WHERE library_id = 7');

        self::assertSame([], $this->fills()->openLibraryOf('/m/Movies/Twelve/Twelve.mkv'), 'the next walk finds the rows open and leaves their time');
        self::assertSame($openedAt, $this->connection->querySingle('SELECT open_since FROM runtime.mediaserver_library_fills WHERE library_id = 7'));
        $this->seedTitleChain(12, '/m/Movies/Twelve', '/m/Movies/Twelve/Twelve.mkv');
        $this->connection->exec("UPDATE media_files SET library_id = 7, created_at = '2026-11-03 00:00:00' WHERE filename = 'Twelve.mkv'");

        $fill = $service->openScan(ScanFence::everyLibrary(), [$this->fileId('Twelve.mkv')], true, []);
        self::assertSame([$this->fileId('Eleven.mkv')], $fill->owedFor(1), 'Ten was settled before');
        self::assertEqualsCanonicalizing(['/m/Movies/Eleven', '/m/Movies/Twelve'], $fill->scopePaths[1] ?? [], 'the title folders of the files added since the settle');
        self::assertTrue($fill->filledBefore(7, 1));
        $changed = [$this->fileId('Twelve.mkv')];
        self::assertSame(2, $service->recordMisses($changed, [MediaServerService::from('plex')], false, $fill));
        $service->closeScan($fill, $changed);
        self::assertNull($this->connection->querySingle('SELECT open_since FROM runtime.mediaserver_library_fills WHERE library_id = 7'));
    }

    /**
     * The next scan's progress bar reads, before its own walk opens anything, the libraries a
     * dead scan left owing, and the read writes nothing. A settled library, or one left open
     * with nothing added, owes no read.
     */
    public function testTheUnsettledLibrariesAreReadBeforeTheScanOpensAnyAndWriteNothing(): void
    {
        $this->settledMoviesLibrary();
        self::assertSame([], $this->fills()->unsettledScopePaths(), 'a settled library owes nothing');
        $this->fills()->openLibraryOf('/m/Movies/Ten/Ten.mkv');
        self::assertSame([], $this->fills()->unsettledScopePaths(), 'an open library with nothing added owes nothing');

        $this->seedTitleChain(11, '/m/Movies/Eleven', '/m/Movies/Eleven/Eleven.mkv');
        $this->connection->exec("UPDATE media_files SET library_id = 7, created_at = '2026-11-02 00:00:00' WHERE filename = 'Eleven.mkv'");
        $openedAt = $this->connection->querySingle('SELECT open_since FROM runtime.mediaserver_library_fills WHERE library_id = 7');

        self::assertSame(['plex_main' => ['/m/Movies/Eleven'], 'jf_main' => ['/m/Movies/Eleven']], $this->fills()->unsettledScopePaths(), 'the title folder of the file added, not the root, on each server');
        self::assertSame($openedAt, $this->connection->querySingle('SELECT open_since FROM runtime.mediaserver_library_fills WHERE library_id = 7'));
    }

    /**
     * The next scan's progress bar counts, before its own walk opens anything, the files each type
     * of media server will be asked about for the libraries a dead scan left owing, and the scan
     * owes each server those files. A settled library owes none.
     */
    public function testTheOwedFilesAreCountedAsTheScanWillOweThem(): void
    {
        $this->settledMoviesLibrary();
        self::assertSame([], $this->fills()->owedFileCounts(), 'a settled library owes nothing');
        $this->fills()->openLibraryOf('/m/Movies/Ten/Ten.mkv');
        foreach ([11, 12] as $id) {
            $this->seedTitleChain($id, '/m/Movies/T' . $id, '/m/Movies/T' . $id . '/T' . $id . '.mkv');
            $this->connection->exec("UPDATE media_files SET library_id = 7, created_at = '2026-11-02 00:00:00' WHERE filename = 'T{$id}.mkv'");
        }

        self::assertSame(['plex' => 2, 'jellyfin' => 2], $this->fills()->owedFileCounts());
        $fill = $this->service()->openScan(ScanFence::everyLibrary(), [], false);
        self::assertCount(2, $fill->owedFor(1));
        self::assertCount(2, $fill->owedFor(2));
    }

    /**
     * A rename, a move or a changed file gives the file a new row, so a dead scan's renamed file
     * is owed as an added one is. The superseded row is not.
     */
    public function testAFileADeadScanRenamedIsOwedAsAnAddedOne(): void
    {
        $this->settledMoviesLibrary();
        $this->enabledTypes = ['plex'];
        $this->fills()->openLibraryOf('/m/Movies/Ten/Ten.mkv');
        $this->connection->exec("UPDATE media_files SET deleted_at = '2026-11-02 00:00:00', deleted_reason = 'renamed' WHERE filename = 'Ten.mkv'");
        $this->connection->exec("INSERT INTO media_files (media_item_id, library_id, file_path, filename, file_extension, file_size, file_mtime, created_at)
            SELECT media_item_id, 7, '/m/Movies/Ten/Ten (2020).mkv', 'Ten (2020).mkv', 'mkv', file_size, file_mtime, '2026-11-02 00:00:00' FROM media_files WHERE filename = 'Ten.mkv'");

        $fill = $this->service()->openScan(ScanFence::everyLibrary(), [], true);

        self::assertSame([$this->fileId('Ten (2020).mkv')], $fill->owedFor(1));
    }

    /**
     * A library this scan's own walk opened was settled before the walk, so the scan owes
     * nothing of it beyond its own changes. A file added outside a scan since the settle, as an
     * app operation adds one, does not send the scan to read the whole library.
     */
    public function testALibraryTheWalkOpenedIsNotOwedByTheSameScan(): void
    {
        $this->settledMoviesLibrary();
        $this->seedTitleChain(11, '/m/Movies/Eleven', '/m/Movies/Eleven/Eleven.mkv');
        $this->connection->exec("UPDATE media_files SET library_id = 7, created_at = '2026-11-02 00:00:00' WHERE filename = 'Eleven.mkv'");
        $this->enabledTypes = ['plex'];
        $service = $this->service();

        $opened = $this->fills()->openLibraryOf('/m/Movies/Twelve/Twelve.mkv');
        $this->seedTitleChain(12, '/m/Movies/Twelve', '/m/Movies/Twelve/Twelve.mkv');
        $this->connection->exec("UPDATE media_files SET library_id = 7, created_at = '2026-11-03 00:00:00' WHERE filename = 'Twelve.mkv'");
        $fill = $service->openScan(ScanFence::everyLibrary(), [$this->fileId('Twelve.mkv')], true, $opened);

        self::assertSame([[], []], [$fill->owedFileIds, $fill->scopePaths]);
        $service->closeScan($fill, [$this->fileId('Twelve.mkv')]);
        self::assertNull($this->connection->querySingle('SELECT open_since FROM runtime.mediaserver_library_fills WHERE library_id = 7'));
    }

    /**
     * A row an earlier scan left open, whose library holds no file added since its settle, owes
     * nothing, and the next scan's settle closes it, so it is not read on every scan after.
     */
    public function testALibraryLeftOpenWithNothingAddedIsClosedAtTheNextSettle(): void
    {
        $this->settledMoviesLibrary();
        $this->fills()->openLibraryOf('/m/Movies/Ten/Ten.mkv');
        $service = $this->service();

        $fill = $service->openScan(ScanFence::everyLibrary(), [], true);
        self::assertSame([], $fill->owedFileIds);
        $service->closeScan($fill, []);

        self::assertNull($this->connection->querySingle('SELECT open_since FROM runtime.mediaserver_library_fills WHERE library_id = 7'));
    }

    /**
     * A scan opens only the library it writes into. Killed after writing there, it leaves that
     * library owing and every other library closed, so the next scan reads nothing of them.
     */
    public function testAScanKilledAfterWritingIntoOneLibraryLeavesOnlyThatLibraryOpen(): void
    {
        $this->settledMoviesLibrary();
        $this->seedTitleChain(30, '/s/Shows/Thirty', '/s/Shows/Thirty/S01E01.mkv');
        self::assertTrue($this->connection->exec("INSERT INTO libraries (id, name) VALUES (8, 'Shows')"));
        $this->servePath(8, '/s');
        $this->connection->exec("UPDATE media_files SET library_id = 8, created_at = '2026-10-01 00:00:00' WHERE filename = 'S01E01.mkv'");
        self::assertTrue($this->connection->exec("INSERT INTO runtime.mediaserver_library_fills (library_id, connection_id, filled_at) VALUES (8, 1, '2026-11-01 00:00:00'), (8, 2, '2026-11-01 00:00:00')"));

        self::assertSame([8 => [1, 2]], $this->fills()->openLibraryOf('/s/Shows/Thirty/S01E02.mkv'));
        $this->seedTitleChain(31, '/s/Shows/Thirty One', '/s/Shows/Thirty One/S01E01.mkv');
        $this->connection->exec("UPDATE media_files SET library_id = 8, created_at = '2026-11-02 00:00:00' WHERE file_path = '/s/Shows/Thirty One/S01E01.mkv'");

        self::assertSame([7 => false, 8 => true], $this->openRows());
        $fill = $this->service()->openScan(ScanFence::everyLibrary(), [], true);
        self::assertSame([(int) $this->connection->querySingle("SELECT id FROM media_files WHERE file_path = '/s/Shows/Thirty One/S01E01.mkv'")], $fill->owedFor(1));
        self::assertSame([1 => ['/s/Shows/Thirty One'], 2 => ['/s/Shows/Thirty One']], $fill->scopePaths);
    }

    /**
     * A file's library is the one whose path holds it, the longest when library paths nest, as
     * the file insert stamps it. A path no library holds opens nothing.
     */
    public function testTheOpenedLibraryIsTheOneWhosePathHoldsTheFile(): void
    {
        $this->settledMoviesLibrary();
        self::assertTrue($this->connection->exec("INSERT INTO libraries (id, name) VALUES (9, 'Kids')"));
        $this->servePath(9, '/m/Kids');
        self::assertTrue($this->connection->exec("INSERT INTO runtime.mediaserver_library_fills (library_id, connection_id, filled_at) VALUES (9, 1, '2026-11-01 00:00:00'), (9, 2, '2026-11-01 00:00:00')"));

        self::assertSame([], $this->fills()->openLibraryOf('/elsewhere/One.mkv'));
        self::assertSame([9 => [1, 2]], $this->fills()->openLibraryOf('/m/Kids/One/One.mkv'));
        self::assertSame([7 => false, 9 => true], $this->openRows(), 'the nested library, not its parent');
        self::assertSame([7 => [1, 2]], $this->fills()->openLibraryOf('/m/Movies/Two/Two.mkv'));
    }

    /**
     * A library no scan settled is read from its roots, and one an earlier scan left open from
     * the title folders of its added files, in one scan. Both go to the progress bar's estimate
     * the same way.
     */
    public function testAnUnsettledLibraryKeepsItsRootBesideAnOpenLibrarysTitleFolders(): void
    {
        $this->settledMoviesLibrary();
        $this->fills()->openLibraryOf('/m/Movies/Eleven/Eleven.mkv');
        $this->seedTitleChain(11, '/m/Movies/Eleven', '/m/Movies/Eleven/Eleven.mkv');
        $this->connection->exec("UPDATE media_files SET library_id = 7, created_at = '2026-11-02 00:00:00' WHERE filename = 'Eleven.mkv'");
        $this->seedTitleChain(30, '/s/Shows/Thirty', '/s/Shows/Thirty/S01E01.mkv');
        self::assertTrue($this->connection->exec("INSERT INTO libraries (id, name) VALUES (8, 'Shows')"));
        $this->servePath(8, '/s');
        $this->connection->exec("UPDATE media_files SET library_id = 8 WHERE filename = 'S01E01.mkv'");

        self::assertEqualsCanonicalizing(['/s', '/m/Movies/Eleven'], $this->fills()->unsettledScopePaths()['plex_main'] ?? []);
        self::assertEqualsCanonicalizing(['/s', '/m/Movies/Eleven'], $this->service()->openScan(ScanFence::everyLibrary(), [], true)->scopePaths[1] ?? []);
    }

    /**
     * Each server keeps its own record. A library settled with Plex before Jellyfin was added
     * is a first fill for Jellyfin alone: Jellyfin owes every live file and reads the library's
     * root on its own scope, Plex owes nothing, and the settle records Jellyfin's fill.
     */
    public function testAServerAddedAfterALibrarysFirstScanFillsItAlone(): void
    {
        $this->settledMoviesLibrary();
        $this->connection->exec('DELETE FROM runtime.mediaserver_library_fills WHERE connection_id = 2');
        $this->seedTitleChain(11, '/m/Movies/Eleven', '/m/Movies/Eleven/Eleven.mkv');
        $this->connection->exec("UPDATE media_files SET library_id = 7 WHERE filename = 'Eleven.mkv'");
        $this->connection->exec("INSERT INTO mediaserver_files (media_file_id, connection_id, service, remote_file_id, created_at, updated_at) VALUES ({$this->fileId('Ten.mkv')}, 2, 'jellyfin', '2', '2026-10-10', '2026-10-10')");
        $this->libraryMarks = ['plex_main' => 'scan-1', 'jf_main' => 'scan-1'];
        $service = $this->service();

        $fill = $service->openScan(ScanFence::everyLibrary(), [], true);

        self::assertSame([], $fill->owedFor(1), 'Plex settled the library before');
        self::assertEqualsCanonicalizing([$this->fileId('Ten.mkv'), $this->fileId('Eleven.mkv')], $fill->owedFor(2));
        self::assertSame([], $fill->scopePathsFor(MediaServerService::from('plex')));
        self::assertSame(['jf_main' => ['/m']], $fill->scopePathsFor(MediaServerService::from('jellyfin')));
        self::assertTrue($fill->filledBefore(7, 1));
        self::assertFalse($fill->filledBefore(7, 2), 'a first fill for Jellyfin');
        self::assertSame(0, $service->recordMisses([], [MediaServerService::from('plex'), MediaServerService::from('jellyfin')], false, $fill), 'Jellyfin lists Ten, so it scanned the library and Eleven is its answer');
        $service->closeScan($fill, []);

        self::assertSame(2, (int) $this->connection->querySingle('SELECT COUNT(*) FROM runtime.mediaserver_library_fills WHERE library_id = 7 AND open_since IS NULL'));
        self::assertSame([[], []], [$service->openScan(ScanFence::everyLibrary(), [], true)->owedFileIds, $service->openScan(ScanFence::everyLibrary(), [], true)->scopePaths], 'both servers have settled the library');
    }

    /**
     * A server whose read failed keeps its record as it was, so its first fill stays open for
     * the next scan, and records no miss for the files it owes.
     */
    public function testAServerWhoseReadFailedKeepsItsFirstFillOpen(): void
    {
        $this->settledMoviesLibrary();
        $this->connection->exec('DELETE FROM runtime.mediaserver_library_fills WHERE connection_id = 2');
        $this->libraryMarks = ['plex_main' => 'scan-1', 'jf_main' => 'scan-1'];
        $service = $this->service();
        $services = [MediaServerService::from('plex'), MediaServerService::from('jellyfin')];

        $fill = $service->openScan(ScanFence::everyLibrary(), [], true)->afterReads(['plex_main'], ['jf_main'], $services);
        self::assertSame([], $fill->owedFor(2));
        self::assertSame(0, $service->recordMisses([], $services, false, $fill));
        $service->closeScan($fill, []);

        self::assertSame(0, (int) $this->connection->querySingle('SELECT COUNT(*) FROM runtime.mediaserver_library_fills WHERE connection_id = 2'));
        self::assertSame([$this->fileId('Ten.mkv')], $service->openScan(ScanFence::everyLibrary(), [], true)->owedFor(2), 'the next scan owes Jellyfin the library again');
    }

    /**
     * A server whose pass failed a page in one library keeps the first fill of that library open
     * and closes the others it read, so the next scan owes it that library alone and not every
     * library it serves. The files of the failed library record no miss, because the pass did
     * not read them.
     */
    public function testAServerWhoseReadFailedInOneLibraryKeepsOnlyThatLibraryOpen(): void
    {
        $this->settledMoviesLibrary();
        $this->seedTitleChain(30, '/s/Music/Thirty', '/s/Music/Thirty/01.flac');
        self::assertTrue($this->connection->exec("INSERT INTO libraries (id, name) VALUES (8, 'Music')"));
        $this->servePath(8, '/s');
        $this->connection->exec("UPDATE media_files SET library_id = 8 WHERE filename = '01.flac'");
        $this->connection->exec('DELETE FROM runtime.mediaserver_library_fills WHERE connection_id = 2');
        $this->libraryMarks = ['plex_main' => 'scan-1', 'jf_main' => 'scan-1'];
        $service = $this->service();
        $services = [MediaServerService::from('plex'), MediaServerService::from('jellyfin')];

        $opened = $service->openScan(ScanFence::everyLibrary(), [], true);
        self::assertEqualsCanonicalizing([$this->fileId('Ten.mkv'), $this->fileId('01.flac')], $opened->owedFor(2));
        $fill = $opened->afterReads(['plex_main'], ['jf_main'], $services, ['jf_main' => ['/s/Music']]);
        self::assertSame([$this->fileId('Ten.mkv')], $fill->owedFor(2), 'the Music file was not read');
        $service->recordMisses([], $services, false, $fill);
        $service->closeScan($fill, []);

        self::assertSame([7], $this->filledWith(2), 'Movies closes and Music stays open');
        $next = $service->openScan(ScanFence::everyLibrary(), [], true);
        self::assertSame([$this->fileId('01.flac')], $next->owedFor(2), 'the next scan owes Jellyfin the Music library alone');
        self::assertSame(['jf_main' => ['/s']], $next->scopePathsFor(MediaServerService::from('jellyfin')));
    }

    /**
     * A failed page that lies in no library a walk placed it in, such as a server that refused
     * its list of libraries, keeps every library of the connection open, as does a failed page
     * whose library's paths the scan could not read.
     */
    public function testAFailedPageInNoKnownLibraryKeepsEveryLibraryOpen(): void
    {
        $this->settledMoviesLibrary();
        $this->connection->exec('DELETE FROM runtime.mediaserver_library_fills WHERE connection_id = 2');
        $this->libraryMarks = ['plex_main' => 'scan-1', 'jf_main' => 'scan-1'];
        $service = $this->service();
        $services = [MediaServerService::from('plex'), MediaServerService::from('jellyfin')];
        $opened = $service->openScan(ScanFence::everyLibrary(), [], true);

        self::assertSame([], $opened->afterReads(['plex_main'], ['jf_main'], $services)->owedFor(2), 'no folders were given');
        $unknownRoots = new MediaServerScanFill($opened->filledBefore, $opened->owedFileIds, $opened->scopePaths, true, served: $opened->served, fileLibraries: $opened->fileLibraries);
        self::assertSame([], $unknownRoots->afterReads(['plex_main'], ['jf_main'], $services, ['jf_main' => ['/m']])->owedFor(2), 'the paths of the libraries are not known');
        $service->closeScan($opened->afterReads(['plex_main'], ['jf_main'], $services), []);
        self::assertSame([], $this->filledWith(2));
    }

    /**
     * A forced pass, such as Get Latest from Jellyfin, that failed a page in Music records every
     * other library it covers as filled with that server, and leaves Music as it was. One whose
     * failed page lies in no library records nothing for that server.
     */
    public function testAForcedPassThatFailedInOneLibraryRecordsTheOthers(): void
    {
        self::assertTrue($this->connection->exec("INSERT INTO libraries (id, name) VALUES (7, 'Movies'), (8, 'Music')"));
        $this->servePath(7, '/m');
        $this->servePath(8, '/s');
        $libraries = self::createStub(LibraryRepository::class);
        $libraries->method('listLibrariesWithPaths')->willReturn(Result::successWithArray([
            ['id' => 7, 'paths' => [['path' => '/m']]],
            ['id' => 8, 'paths' => [['path' => '/s']]],
        ]));
        $logger = self::createStub(LoggerInterface::class);
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($this->connection);
        $fills = new MediaServerLibraryFills(new MediaServerLibraryFillRepository($main, new SqliteRunnerFactory(), $logger), $libraries, new ResultHandler($logger), $logger, self::createStub(\App\Connections\Registry\ConnectionRegistry::class));

        $fills->closeReadUnder(['plex_main'], ['jf_main'], ScanFence::everyLibrary());
        self::assertSame([[7, 8], []], [$this->filledWith(1), $this->filledWith(2)], 'no folder names the failed page');

        $fills->closeReadUnder([], ['jf_main'], ScanFence::everyLibrary(), ['jf_main' => ['/s/Music']]);
        self::assertSame([7], $this->filledWith(2));
    }

    /** @return list<int> the libraries whose record with the connection is closed */
    private function filledWith(int $connectionId): array
    {
        $ids = [];
        $result = $this->connection->query("SELECT library_id FROM runtime.mediaserver_library_fills WHERE connection_id = {$connectionId} AND open_since IS NULL ORDER BY library_id");
        while ($result !== false && ($row = $result->fetchArray(SQLITE3_ASSOC)) !== false) {
            $ids[] = RowCast::int($row['library_id'] ?? null);
        }

        return $ids;
    }

    /**
     * A server unchecked from every path of a library, turned off or removed no longer serves
     * it, and a taken fill forgets its record, so it fills the library again once it serves it
     * again. A dry run forgets nothing.
     */
    public function testARecordOfAServerThatNoLongerServesTheLibraryIsForgotten(): void
    {
        $this->settledMoviesLibrary();
        $this->connection->exec('DELETE FROM library_path_media_servers WHERE connection_id = 2');

        $this->service()->openScan(ScanFence::everyLibrary(), [], false);
        self::assertSame(2, (int) $this->connection->querySingle('SELECT COUNT(*) FROM runtime.mediaserver_library_fills'), 'a dry run');
        $this->service()->openScan(ScanFence::everyLibrary(), [], true);
        self::assertSame(1, (int) $this->connection->querySingle('SELECT connection_id FROM runtime.mediaserver_library_fills'));

        $this->connection->exec('UPDATE connections SET enabled = 0 WHERE id = 1');
        $this->service()->openScan(ScanFence::everyLibrary(), [], true);
        self::assertSame(0, (int) $this->connection->querySingle('SELECT COUNT(*) FROM runtime.mediaserver_library_fills'));
    }

    /** A save forgets the pairs it names and no other, and the served list names each server's libraries. */
    public function testForgetDeletesOnlyTheNamedPairs(): void
    {
        $this->settledMoviesLibrary();

        self::assertSame([1 => ['key' => 'plex_main', 'type' => 'plex', 'libraries' => [7 => '']], 2 => ['key' => 'jf_main', 'type' => 'jellyfin', 'libraries' => [7 => '']]], $this->fills()->served());
        $this->fills()->forget([2 => [7]]);

        self::assertSame(1, (int) $this->connection->querySingle('SELECT connection_id FROM runtime.mediaserver_library_fills'));
    }

    /**
     * As on a large library's sixth purge, a restart cut off the first scan after its walk of Shows, before
     * any media server phase, so Shows holds files, its path has started its first scan with no
     * stamp, and no server has a record of it. A trigger scan of one folder then reads only its
     * own titles on each server: it owes no file of the rest of Shows, adds no path to any
     * server's scope, lists each server's libraries only for its own file, and leaves the
     * first fill of Shows open for the scan that walks it.
     */
    public function testATriggerScanOfOneFolderLeavesAnUnfinishedFirstScansFillToTheScanThatWalksIt(): void
    {
        $this->firstScanCutOffAfterWalkingShows();
        $this->seedFile(30, '/s/Shows/Thirty/S01E02.mkv');
        $this->connection->exec("UPDATE media_files SET library_id = 8 WHERE file_path = '/s/Shows/Thirty/S01E02.mkv'");
        $this->libraryMarks = ['plex_main' => 'scan-1', 'jf_main' => 'scan-1'];
        $service = $this->service();
        $changed = [$this->fileAt('/s/Shows/Thirty/S01E02.mkv')];

        $fill = $service->openScan(ScanFence::everyLibrary(), $changed, true, [], ['/s/Shows/Thirty']);

        self::assertSame([[], []], [$fill->owedFor(1), $fill->owedFor(2)], 'no file of the walk the restart cut off is read');
        self::assertSame([[], []], [$fill->scopePathsFor(MediaServerService::from('plex')), $fill->scopePathsFor(MediaServerService::from('jellyfin'))], 'each server reads only the scan\'s own folder');
        self::assertSame(0, $service->recordMisses($changed, [MediaServerService::from('plex'), MediaServerService::from('jellyfin')], false, $fill));
        self::assertSame([], $this->libraryListings, 'a file of a library outside the servers\' folders asks no listing');
        $service->closeScan($fill, $changed);

        self::assertSame(0, (int) $this->connection->querySingle('SELECT COUNT(*) FROM runtime.mediaserver_library_fills WHERE library_id = 8'), 'the first fill of Shows stays open');
    }

    /**
     * After the trigger scan, the next full scan walks Shows and Movies to the end, so it reads
     * each server once over the root of Shows, owes each server every file of Shows it did not
     * change, and closes the fill of both libraries, which the scan after it then reads no more.
     */
    public function testTheNextFullScanReadsTheServersOnceAndClosesTheFill(): void
    {
        $this->firstScanCutOffAfterWalkingShows();
        $this->seedFile(30, '/s/Shows/Thirty/S01E02.mkv');
        $this->connection->exec("UPDATE media_files SET library_id = 8 WHERE file_path = '/s/Shows/Thirty/S01E02.mkv'");
        $service = $this->service();
        $trigger = [$this->fileAt('/s/Shows/Thirty/S01E02.mkv')];
        $service->closeScan($service->openScan(ScanFence::everyLibrary(), $trigger, true, [], ['/s/Shows/Thirty']), $trigger);
        $this->seedTitleChain(10, '/m/Movies/Ten', '/m/Movies/Ten/Ten.mkv');
        $this->connection->exec("UPDATE media_files SET library_id = 7 WHERE file_path = '/m/Movies/Ten/Ten.mkv'");
        $this->connection->exec("UPDATE library_paths SET first_scan_started_at = '2026-11-29 12:00:00' WHERE path = '/m'");
        $changed = [$this->fileAt('/m/Movies/Ten/Ten.mkv')];

        $fill = $service->openScan(ScanFence::everyLibrary(), $changed, true, [], ['/s', '/m']);

        $shows = [$this->fileAt('/s/Shows/Thirty/S01E01.mkv'), $this->fileAt('/s/Shows/Thirty One/S01E01.mkv'), $trigger[0]];
        self::assertEqualsCanonicalizing($shows, $fill->owedFor(1));
        self::assertEqualsCanonicalizing($shows, $fill->owedFor(2));
        self::assertSame([1 => ['/s'], 2 => ['/s']], $fill->scopePaths, 'one read of the root of Shows on each server');
        $service->closeScan($fill, $changed);

        self::assertSame(4, (int) $this->connection->querySingle('SELECT COUNT(*) FROM runtime.mediaserver_library_fills WHERE open_since IS NULL'), 'both libraries on both servers');
        $next = $service->openScan(ScanFence::everyLibrary(), [], true, [], ['/s', '/m']);
        self::assertSame([[], []], [$next->owedFileIds, $next->scopePaths]);
    }

    /**
     * A row the cut-off walk opened in a library the servers had settled waits the same way: a
     * trigger scan that does not walk the unfinished path leaves it open with its time, and the
     * scan that walks the path reads the title folders added since and closes it.
     */
    public function testARowTheCutOffWalkLeftOpenWaitsForTheScanThatWalksThePath(): void
    {
        $this->settledMoviesLibrary();
        $this->connection->exec("UPDATE library_paths SET first_scan_started_at = '2026-11-29 10:00:00' WHERE path = '/m'");
        $this->fills()->openLibraryOf('/m/Movies/Eleven/Eleven.mkv');
        $this->seedTitleChain(11, '/m/Movies/Eleven', '/m/Movies/Eleven/Eleven.mkv');
        $this->connection->exec("UPDATE media_files SET library_id = 7, created_at = '2026-11-02 00:00:00' WHERE filename = 'Eleven.mkv'");
        $openedAt = $this->connection->querySingle('SELECT open_since FROM runtime.mediaserver_library_fills WHERE library_id = 7 AND connection_id = 1');
        $this->seedFile(10, '/m/Movies/Ten/Ten.en.srt');
        $this->connection->exec("UPDATE media_files SET library_id = 7, created_at = '2026-11-03 00:00:00' WHERE filename = 'Ten.en.srt'");
        $service = $this->service();
        $changed = [$this->fileId('Ten.en.srt')];

        self::assertSame([], $this->fills()->unsettledScopePaths(['/m/Movies/Ten']), 'the progress bar prices no read of it either');
        $fill = $service->openScan(ScanFence::everyLibrary(), $changed, true, [], ['/m/Movies/Ten']);
        self::assertSame([[], []], [$fill->owedFileIds, $fill->scopePaths]);
        $service->closeScan($fill, $changed);
        self::assertSame([7 => true], $this->openRows());
        self::assertSame($openedAt, $this->connection->querySingle('SELECT open_since FROM runtime.mediaserver_library_fills WHERE library_id = 7 AND connection_id = 1'));

        $added = ['/m/Movies/Eleven', '/m/Movies/Ten'];
        self::assertSame(['plex_main' => $added, 'jf_main' => $added], $this->fills()->unsettledScopePaths(null), 'a scan of every library prices it');
        $full = $service->openScan(ScanFence::everyLibrary(), [], true, [], ['/m']);
        self::assertSame([1 => $added, 2 => $added], $full->scopePaths, 'the title folders of the files added since the settle');
        $service->closeScan($full, []);
        self::assertSame([7 => false], $this->openRows());
    }

    /**
     * A path whose first scan never started holds no file a server is owed, so it holds back no
     * fill, and a path whose first scan finished holds back none either. A walk below the
     * unfinished path does not finish it, so it does not take the fill up.
     */
    public function testOnlyAStartedFirstScanThatHasNotFinishedHoldsTheFillBack(): void
    {
        $this->firstScanCutOffAfterWalkingShows();
        $service = $this->service();

        self::assertSame([], $service->openScan(ScanFence::everyLibrary(), [], false, [], ['/s/Shows'])->scopePaths, 'a walk below the path');
        $this->connection->exec("UPDATE library_paths SET first_scanned_at = '2026-11-29 11:00:00' WHERE path = '/s'");
        self::assertSame([1 => ['/s'], 2 => ['/s']], $service->openScan(ScanFence::everyLibrary(), [], false)->scopePaths, 'a finished first scan');
        $this->connection->exec("UPDATE library_paths SET first_scanned_at = NULL, first_scan_started_at = NULL WHERE path = '/s'");
        self::assertSame([1 => ['/s'], 2 => ['/s']], $service->openScan(ScanFence::everyLibrary(), [], false)->scopePaths, 'a first scan that never started');
    }

    /**
     * Library 7 Movies at `/m`, which the cut-off first scan had not reached, and library 8 Shows
     * at `/s`, whose walk it finished before the restart, with two titles and no record on
     * either server, because the scan never reached its settle.
     */
    private function firstScanCutOffAfterWalkingShows(): void
    {
        self::assertTrue($this->connection->exec("INSERT INTO libraries (id, name) VALUES (7, 'Movies'), (8, 'Shows')"));
        $this->servePath(7, '/m');
        $this->servePath(8, '/s');
        $this->seedTitleChain(30, '/s/Shows/Thirty', '/s/Shows/Thirty/S01E01.mkv');
        $this->seedTitleChain(31, '/s/Shows/Thirty One', '/s/Shows/Thirty One/S01E01.mkv');
        self::assertTrue($this->connection->exec('UPDATE media_files SET library_id = 8'));
        self::assertTrue($this->connection->exec("UPDATE library_paths SET first_scan_started_at = '2026-11-29 10:00:00' WHERE path = '/s'"));
    }

    private function fileAt(string $path): int
    {
        return (int) $this->connection->querySingle("SELECT id FROM media_files WHERE file_path = '{$path}'");
    }

    /** @return array<int, bool> whether each library's row is open */
    private function openRows(): array
    {
        $rows = [];
        $result = $this->connection->query('SELECT library_id, open_since FROM runtime.mediaserver_library_fills ORDER BY library_id');
        while ($result !== false && ($row = $result->fetchArray(SQLITE3_ASSOC)) !== false) {
            $rows[RowCast::int($row['library_id'] ?? null)] = $row['open_since'] !== null;
        }

        return $rows;
    }

    /** Library 7 at `/m`, holding Ten, settled on 2026-11-01. */
    private function settledMoviesLibrary(): void
    {
        $this->seedTitleChain(10, '/m/Movies/Ten', '/m/Movies/Ten/Ten.mkv');
        self::assertTrue($this->connection->exec("INSERT INTO libraries (id, name) VALUES (7, 'Movies')"));
        $this->servePath(7, '/m');
        self::assertTrue($this->connection->exec("UPDATE media_files SET library_id = 7, created_at = '2026-10-01 00:00:00'"));
        self::assertTrue($this->connection->exec("INSERT INTO runtime.mediaserver_library_fills (library_id, connection_id, filled_at) VALUES (7, 1, '2026-11-01 00:00:00'), (7, 2, '2026-11-01 00:00:00')"));
    }

    private function fills(): MediaServerLibraryFills
    {
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($this->connection);
        $logger = self::createStub(LoggerInterface::class);

        return new MediaServerLibraryFills(
            new MediaServerLibraryFillRepository($main, new SqliteRunnerFactory(), $logger),
            self::createStub(LibraryRepository::class),
            new ResultHandler($logger),
            $logger,
            self::createStub(\App\Connections\Registry\ConnectionRegistry::class),
        );
    }

    /** The served paths name each live path of a library by the enabled server it names, and no removed path. */
    public function testTheServedPathsNameEachLivePathByItsServer(): void
    {
        $this->settledMoviesLibrary();
        $this->servePath(7, '/m/More Movies');
        self::assertTrue($this->connection->exec("INSERT INTO library_paths (library_id, path, deleted_at) VALUES (7, '/m/Gone', '2026-11-01 00:00:00')"));
        $goneId = $this->connection->lastInsertRowID();
        self::assertTrue($this->connection->exec("INSERT INTO library_path_media_servers (library_path_id, connection_id) VALUES ({$goneId}, 1)"));
        self::assertTrue($this->connection->exec("DELETE FROM library_path_media_servers WHERE connection_id = 2 AND library_path_id = (SELECT id FROM library_paths WHERE path = '/m/More Movies')"));

        $paths = $this->fills()->servedPaths();

        self::assertNotNull($paths);
        self::assertContains('/m/More Movies', $paths[1][7]);
        self::assertNotContains('/m/Gone', $paths[1][7]);
        self::assertNotContains('/m/More Movies', $paths[2][7]);
        self::assertCount(count($paths[1][7]) - 1, $paths[2][7]);
    }

    /** A live path of the library that names both media servers. */
    private function servePath(int $libraryId, string $path): void
    {
        self::assertTrue($this->connection->exec("INSERT INTO library_paths (library_id, path) VALUES ({$libraryId}, '{$path}')"));
        $pathId = $this->connection->lastInsertRowID();
        self::assertTrue($this->connection->exec("INSERT INTO library_path_media_servers (library_path_id, connection_id) VALUES ({$pathId}, 1), ({$pathId}, 2)"));
    }

    /** A dry run reads the record and writes nothing to it. */
    public function testADryRunLeavesTheRecordAsItWas(): void
    {
        $this->seedTitleChain(10, '/m/Movies/Ten', '/m/Movies/Ten/Ten.mkv');
        self::assertTrue($this->connection->exec("INSERT INTO libraries (id, name) VALUES (7, 'Movies')"));
        self::assertTrue($this->connection->exec('UPDATE media_files SET library_id = 7'));
        $service = $this->service();

        $fill = $service->openScan(ScanFence::everyLibrary(), [$this->fileId('Ten.mkv')], false);
        $service->closeScan($fill, [$this->fileId('Ten.mkv')]);

        self::assertSame(0, (int) $this->connection->querySingle('SELECT COUNT(*) FROM runtime.mediaserver_library_fills'));
    }

    /** @return list<array{int, int}> each recorded answer as connection id and title id */
    private function absences(): array
    {
        $rows = [];
        $result = $this->connection->query('SELECT connection_id, media_title_id FROM runtime.mediaserver_title_absences ORDER BY connection_id, media_title_id');
        while ($result !== false && ($row = $result->fetchArray(SQLITE3_ASSOC)) !== false) {
            $rows[] = [RowCast::int($row['connection_id'] ?? null), RowCast::int($row['media_title_id'] ?? null)];
        }

        return $rows;
    }

    private function service(): MediaServerOwedReads
    {
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($this->connection);
        $logger = $this->testLogger ?? self::createStub(LoggerInterface::class);

        $connections = [];
        foreach ($this->enabledTypes as $type) {
            $connections[$type][] = new Connection($type === 'plex' ? 'plex_main' : 'jf_main', ucfirst($type), $type, true, 'server.lab', 1, false, '', 'key', '', pathMappings: $this->pathMappings, scanRequests: $this->scanRequests);
        }
        if ($this->plexMusic) {
            $connections['plex'][] = new Connection('plex_music', 'Plex Music', 'plex', true, 'server.lab', 1, false, '', 'key', '', pathMappings: $this->pathMappings, scanRequests: $this->scanRequests);
        }
        $registry = self::createStub(ConnectionRegistry::class);
        $registry->method('getEnabledConnections')->willReturnCallback(
            static fn(?string $type = null): array => $type !== null ? $connections[$type] ?? [] : [],
        );
        $registry->method('buildConnectionBaseUrl')->willReturn('http://server.lab:1');
        $folders = new class implements ConnectionRootFolders {
            public function types(): array
            {
                return ['plex', 'jellyfin'];
            }

            public function request(string $type, string $baseUrl, #[\SensitiveParameter] string $apiKey): RootFolderRequest
            {
                return new RootFolderRequest($baseUrl . '/' . $type, [], $type);
            }

            public function read(array $decoded): Result
            {
                return Result::successWithArray(array_values(array_map(Cast::toString(...), $decoded)), 'read');
            }

            public function libraries(array $decoded): Result
            {
                return Result::successWithArray([], 'read');
            }
        };
        // Each type's folders as the server's answer, and a type with null as a server that never answers.
        $http = self::createStub(HttpClient::class);
        $http->method('get')->willReturnCallback(function (string $url): array {
            $roots = $this->folders[basename($url)] ?? null;

            return $roots === null
                ? ['ok' => false, 'status' => 0, 'body' => '', 'error' => 'unreachable', 'errno' => 7, 'content_type' => '']
                : ['ok' => true, 'status' => 200, 'body' => (string) json_encode($roots), 'error' => null, 'errno' => 0, 'content_type' => 'application/json'];
        });
        $paths = self::createStub(LibraryPathCache::class);
        $paths->method('getAll')->willReturn($this->pathsRead
            ? Result::successWithArray([['id' => 1, 'path' => '/m', 'media_type' => 'movie', 'title_depth' => 2, 'media_server_connection_ids' => $this->plexMusic ? [...$this->servedBy, 3] : $this->servedBy]])
            : Result::databaseFailure('no such table: library_path_media_servers'));

        $watch = self::createStub(\App\MediaServer\FolderWatchStatusStore::class);
        $watch->method('statuses')->willReturn(['plex_main' => $this->watchStatus, 'plex_music' => $this->watchStatus, 'jf_main' => $this->watchStatus]);

        return new MediaServerOwedReads(
            new MediaServerOwedReadRepository($main, new SqliteRunnerFactory(), $logger, new \App\Library\Owed\OwedWorkLedger($main, $logger, new SqliteRunnerFactory())),
            $this->readable = new \App\MediaServer\Sync\ReadableMediaServers(
                new MediaServerOwedReadRepository($main, new SqliteRunnerFactory(), $logger, new \App\Library\Owed\OwedWorkLedger($main, $logger, new SqliteRunnerFactory())),
                new MediaServerUnmatchedSyncRepository($main, new SqliteRunnerFactory(), $logger),
                $registry,
                $watch,
                new ResultHandler($logger),
            ),
            $paths,
            new ResultHandler($logger),
            $logger,
            $this->notifier ?? self::createStub(MediaServerNotifier::class),
            new MediaServerHeldFolders(
                $registry,
                new ConnectionRootFoldersRegistry(['plex' => $folders, 'jellyfin' => $folders]),
                new ConnectionHttp($http, $logger),
                new ResultHandler($logger),
            ),
            $this->librarySync(),
            new MediaServerLibraryFills(
                new MediaServerLibraryFillRepository($main, new SqliteRunnerFactory(), $logger),
                self::createStub(LibraryRepository::class),
                new ResultHandler($logger),
                $logger,
                self::createStub(\App\Connections\Registry\ConnectionRegistry::class),
            ),
            new MediaServerTitleAbsenceRepository($main, new SqliteRunnerFactory(), $logger),
            new \App\MediaServer\Notify\ServerFolderReadWait(
                new \App\Connections\Registry\ConnectionRepository($main, new SqliteRunnerFactory(), $logger, self::createStub(\App\Connections\Registry\ConnectionTypeChangePurge::class), self::createStub(\App\Connections\Registry\ConnectionDataClearRepository::class)),
                new ResultHandler($logger),
            ),
            new \App\MediaServer\Sync\RenamedSeriesEnds($this->renamedReads($main, $logger), $this->guard ?? self::quietGuard(), $this->publisher(), new ResultHandler($logger)),
        );
    }

    /** An episode guard that finds no mark to change. */
    private static function quietGuard(): \App\Library\EpisodeGuard\EpisodeGuard
    {
        $guard = self::createStub(\App\Library\EpisodeGuard\EpisodeGuard::class);
        $guard->method('check')->willReturn(Result::successWithInt(0));

        return $guard;
    }

    private function renamedReads(MainDatabase $main, LoggerInterface $logger): \App\Library\Owed\RenamedFileReads
    {
        return new \App\Library\Owed\RenamedFileReads($main, $logger, new SqliteRunnerFactory());
    }

    /** A publisher that keeps the payload of each live update in `$published`. */
    private function publisher(): \App\Realtime\Mercure\MercurePublisher
    {
        $publisher = self::createStub(\App\Realtime\Mercure\MercurePublisher::class);
        $publisher->method('publishEvent')->willReturnCallback(function (string $topic, \App\Realtime\Mercure\MercureEvent $event): Result {
            $this->published[] = $event->toArray();

            return Result::success();
        });

        return $publisher;
    }

    /** Renames a seeded file as a rename records it: the row it had ends in the second its new row begins, on one line. */
    private function rename(string $from, string $to): int
    {
        $now = DbClock::now();
        self::assertTrue($this->connection->exec("INSERT INTO media_files (media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at)
            SELECT media_item_id, replace(file_path, '{$from}', '{$to}'), '{$to}', file_extension, file_size, file_mtime, '{$now}' FROM media_files WHERE filename = '{$from}'"));
        self::assertTrue($this->connection->exec("UPDATE media_files SET deleted_at = '{$now}', deleted_reason = 'renamed' WHERE filename = '{$from}'"));

        return $this->fileId($to);
    }

    /** What the cell of the first connection says of title 10 after a rename. */
    private function saysNow(): string
    {
        return $this->updatingOn() === [1] ? 'Updating' : ($this->silentOn() === [1] ? 'Not read yet' : 'its count');
    }

    /**
     * The connections that gave no answer for the renamed files of title 10, each asked again later or no more.
     *
     * @return list<int>
     */
    private function silentOn(): array
    {
        $silent = $this->renamedSeriesReads()->unanswered([10])[10] ?? [];
        foreach ($silent as $read) {
            self::assertGreaterThan(time() - 5, $read['at'] ?? time(), 'Tabularr tries again.');
            self::assertLessThanOrEqual(time(), $read['renamed']);
        }
        $ids = array_keys($silent);
        sort($ids);

        return $ids;
    }

    /**
     * The connections that are read again for the renamed files of title 10.
     *
     * @return list<int>
     */
    private function updatingOn(): array
    {
        $ids = array_keys($this->renamedSeriesReads()->nextReads([10])[10] ?? []);
        sort($ids);

        return $ids;
    }

    private function renamedSeriesReads(): \App\MediaServer\Sync\RenamedSeriesReads
    {
        $logger = $this->testLogger ?? self::createStub(LoggerInterface::class);
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($this->connection);
        $this->service();
        self::assertNotNull($this->readable);

        return new \App\MediaServer\Sync\RenamedSeriesReads($this->renamedReads($main, $logger), $this->readable, new ResultHandler($logger));
    }

    /** A media-server sync whose only use here is the library marks of `$libraryMarks`. */
    private function librarySync(): MediaServerSync
    {
        $sync = self::createStub(MediaServerSync::class);
        $sync->method('libraryMarks')->willReturnCallback(function (Connection $connection, array $titlePaths): ?array {
            $this->libraryListings[] = $connection->id;
            $mark = $this->libraryMarks[$connection->id] ?? null;
            if ($mark === null) {
                return null;
            }
            $folder = $this->libraryFolder;
            $held = array_values(array_filter(array_map(Cast::toString(...), $titlePaths), static fn(string $path): bool => str_starts_with($path, $folder)));

            return $held === [] ? [] : ['lib-' . $connection->id => [
                'mark'            => $mark,
                'scan'            => $this->scanStamps[$connection->id] ?? $mark,
                'title_paths'     => $held,
                'walked_through'  => $this->walkedThrough[$connection->id] ?? null,
                'walked_mark'     => $this->walkedMarks[$connection->id] ?? $mark,
                'state_read'      => !in_array($connection->id, $this->stateUnread, true),
            ]];
        });

        return $sync;
    }

    /** Records the next follow-up as its titles, seconds until it starts, and summary. */
    private function follow(MediaServerOwedReads $service): void
    {
        $plan = $service->nextFollowUp();
        if ($plan !== null) {
            $this->followUps[] = [$plan->titlePaths, $plan->startsAt - time(), $plan->summary];
        }
    }

    /** Seeds title 20, a series with two episodes. */
    private function seedSeries(): void
    {
        $this->seedTitleChain(20, '/m/Shows/Show', '/m/Shows/Show/S01E01.mkv');
        $this->seedFile(20, '/m/Shows/Show/S01E02.mkv');
    }

    /** Writes the Jellyfin connection's title row for the title, as a read at `$at` does. */
    private function seedServerTitle(int $titleId, string $at, ?int $tvdbId = null): void
    {
        $tvdb = $tvdbId ?? 'NULL';
        $this->connection->exec("INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_id, tvdb_id, created_at, updated_at) VALUES ({$titleId}, 2, 'jellyfin', 'series-{$titleId}', {$tvdb}, '{$at}', '{$at}')");
    }

    private function seedFile(int $titleId, string $filePath): void
    {
        $filename = basename($filePath);
        $ext = pathinfo($filename, PATHINFO_EXTENSION);
        $this->connection->exec("INSERT INTO media_files (media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at) VALUES ((SELECT id FROM media_items WHERE media_title_id = {$titleId} LIMIT 1), '{$filePath}', '{$filename}', '{$ext}', 1, 1, '2026-10-10 00:00:00')");
    }

    private function fileId(string $filename): int
    {
        return (int) $this->connection->querySingle("SELECT id FROM media_files WHERE filename = '{$filename}'");
    }

    /**
     * Seeds that many movies, each with one video, and returns the file ids.
     *
     * @return list<int>
     */
    private function seedMovies(int $count): array
    {
        $ids = [];
        for ($n = 1; $n <= $count; $n++) {
            $this->seedTitleChain(100 + $n, "/m/Movies/Movie {$n}", "/m/Movies/Movie {$n}/Movie{$n}.mkv");
            $ids[] = $this->fileId("Movie{$n}.mkv");
        }

        return $ids;
    }

    /** The rows still on the clock, which wait on no library scan. */
    private function clockRowCount(): int
    {
        return (int) $this->connection->querySingle('SELECT COUNT(*) FROM owed_media_server_reads WHERE remote_library_id IS NULL');
    }

    private function rowCount(): int
    {
        return (int) $this->connection->querySingle('SELECT COUNT(*) FROM owed_media_server_reads');
    }

    private function setNextRead(string $filename, int $secondsFromNow): void
    {
        $this->connection->exec("UPDATE owed_media_server_reads SET next_read_at = '" . DbClock::fromTimestamp(time() + $secondsFromNow) . "' WHERE media_file_id = " . $this->fileId($filename));
    }

    /** How long until the one waiting row's next timed read, in seconds. */
    private function secondsToNextRead(): int
    {
        return (DbClock::parse(RowCast::string($this->connection->querySingle('SELECT next_read_at FROM owed_media_server_reads'))) ?? 0) - time();
    }

    private function makeEveryRowDue(): void
    {
        $this->connection->exec("UPDATE owed_media_server_reads SET next_read_at = '2000-01-01 00:00:00'");
    }

    /** @return list<array{int, string}> connection id and file name, in that order */
    private function pendingRows(): array
    {
        $rows = [];
        $result = $this->connection->query(
            'SELECT p.connection_id, f.filename FROM owed_media_server_reads p JOIN media_files f ON f.id = p.media_file_id ORDER BY p.connection_id, f.filename',
        );
        while ($result !== false && ($row = $result->fetchArray(SQLITE3_ASSOC)) !== false) {
            $rows[] = [RowCast::int($row['connection_id'] ?? null), RowCast::string($row['filename'] ?? null)];
        }

        return $rows;
    }
}
