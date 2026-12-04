<?php

declare(strict_types=1);

namespace Tests\Unit\MediaManager;

use App\Config\Config;
use App\Config\SettingsRegistry;
use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionRegistry;
use App\Connections\Servarr\Updates\ServarrCommandProcessor;
use App\Connections\Servarr\Updates\ServarrFileRenameProcessor;
use App\Connections\Servarr\Updates\ServarrProcessor;
use App\Core\Cache\VersionedCache;
use App\Core\Database\Schema\RuntimeSchema;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\RowCast;
use App\Library\Identity\MediaIdentityRepository;
use App\MediaManager\MediaManagerLibraryRescan;
use App\MediaManager\MediaManagerLibraryRescans;
use App\MediaManager\MediaManagerRescanRequest;
use App\MediaManager\MediaManagerTitleRescan;
use App\MediaManager\MediaManagerTitleRescans;
use App\MediaManager\Models\MediaManagerTitle;
use App\MediaManager\Repositories\MediaManagerOwedReadRepository;
use App\MediaManager\Repositories\MediaManagerSatelliteRepository;
use App\MediaManager\UnlistedFileRescans;
use PHPUnit\Framework\TestCase;
use Tests\Support\MediaManager\MediaManagerPorts;
use Tests\Support\MediaServerSatelliteDatabase;

/**
 * A title a media manager holds whose changed file it did not list stays owed a read, and is
 * rescanned once per read where the connection allows it. The rows are real rows over a
 * migrated main database with an attached runtime database, so the joins against
 * `mediamanager_titles` and `mediamanager_files` are the shipped ones.
 */
final class UnlistedFileRescansTest extends TestCase
{
    use MediaServerSatelliteDatabase;

    private SqliteConnection $connection;

    /** @var \ArrayObject<int, list<string>> */
    private \ArrayObject $queued;

    /** @var \ArrayObject<int, string> */
    private \ArrayObject $libraryRescans;

    private bool $queueFails = false;

    /** The `tasks.default_check_file_use` setting. */
    private bool $checkFileUse = false;

    /** The move the media manager reports running, empty for none, or null when its queue cannot be read. */
    private ?string $runningMove = '';

    /** @var list<string> Title paths the file use check finds in use. */
    private array $inUse = [];

    /** @var list<string> Title paths the file use check was asked about, in order. */
    private array $checked = [];

    protected function setUp(): void
    {
        $this->setUpSatelliteDatabase();
        $this->connection = $this->db();
        $this->queued = new \ArrayObject();
        $this->libraryRescans = new \ArrayObject();
        $this->attachRuntime($this->connection);
        $this->connection->exec("INSERT INTO connections (id, config_key, name, type) VALUES
            (1, 'radarr_main', 'Radarr', 'radarr'), (2, 'sonarr_main', 'Sonarr', 'sonarr'),
            (3, 'lidarr_main', 'Lidarr', 'lidarr'), (4, 'radarr_quiet', 'Quiet Radarr', 'radarr')");
    }

    /**
     * Only a live video of a title the media manager holds by an id, with no file row from
     * it, on a connection whose Rescan on file change is on, is asked about. A listed file,
     * a title it does not hold or holds with no id, a sidecar, a connection with the switch
     * off and a file no longer live are not. A Lidarr album with an unlisted file is asked
     * the same as a Sonarr or Radarr title.
     */
    public function testATitleTheMediaManagerHoldsWithAnUnlistedChangedFileIsRescanned(): void
    {
        $changed = [
            $this->title(10, '/m/Movies/Ten (2020)', 'Ten.mkv', connectionId: 1),
            $this->title(11, '/m/Series/Show (2021)', 'Show S01E01.mkv', connectionId: 2),
            $this->title(12, '/m/Movies/Listed (2022)', 'Listed.mkv', connectionId: 1, listed: true),
            $this->title(13, '/m/Movies/Unknown (2023)', 'Unknown.mkv'),
            $this->title(14, '/m/Movies/No Id (2024)', 'NoId.mkv', connectionId: 1, remoteId: null),
            $this->title(15, '/m/Movies/Subs (2025)', 'Subs.en.srt', connectionId: 1),
            $this->title(16, '/m/Music/Artist/Album', '01 Song.flac', connectionId: 3),
            $this->title(17, '/m/Movies/Quiet (2026)', 'Quiet.mkv', connectionId: 4),
            $this->title(18, '/m/Movies/Gone (2027)', 'Gone.mkv', connectionId: 1),
        ];
        $this->connection->exec("UPDATE media_files SET deleted_at = '2026-10-10 00:00:00' WHERE filename = 'Gone.mkv'");

        $asked = $this->service()->request($changed, ['sonarr', 'radarr', 'lidarr']);

        self::assertSame(3, $asked);
        self::assertSame(
            [['/m/Movies/Ten (2020)', '/m/Music/Artist/Album', '/m/Series/Show (2021)']],
            $this->queued->getArrayCopy(),
        );
    }

    /**
     * The lookup counts the changed files it checked, because a first scan changes every file
     * and production's lookup ran 3 h 17 min under another step's row.
     */
    public function testTheLookupCountsTheChangedFilesItChecked(): void
    {
        $changed = [$this->title(10, '/m/Movies/Ten (2020)', 'Ten.mkv', connectionId: 1)];
        $progress = new \Tests\Support\RecordingWorkProgress();

        $this->service()->request($changed, ['radarr'], $progress);

        self::assertSame([[0, 1], [1, 1]], $progress->counts);
    }

    /** Only the media managers whose read the scan ran are asked about. */
    public function testOnlyTheMediaManagersTheScanReadAreAsked(): void
    {
        $changed = [
            $this->title(10, '/m/Movies/Ten (2020)', 'Ten.mkv', connectionId: 1),
            $this->title(11, '/m/Series/Show (2021)', 'Show S01E01.mkv', connectionId: 2),
        ];

        self::assertSame(1, $this->service()->request($changed, ['sonarr']));
        self::assertSame([['/m/Series/Show (2021)']], $this->queued->getArrayCopy());

        self::assertSame(0, $this->service()->request($changed, ['lidarr']));
        self::assertSame(0, $this->service()->request([], ['radarr']));
        self::assertCount(1, $this->queued);
    }

    /** More titles than the cap queues another run for the rest, chained until all are asked. */
    public function testMoreTitlesThanTheCapAsksInChainedBatches(): void
    {
        $changed = [];
        $expectedPaths = [];
        for ($n = 1; $n <= SettingsRegistry::MEDIAMANAGER_UNLISTED_RESCAN_CAP + 1; $n++) {
            $changed[] = $this->title(100 + $n, "/m/Movies/Movie {$n}", "Movie{$n}.mkv", connectionId: 1);
            $expectedPaths[] = "/m/Movies/Movie {$n}";
        }
        sort($expectedPaths);

        $asked = $this->service()->request($changed, ['radarr']);

        self::assertSame(SettingsRegistry::MEDIAMANAGER_UNLISTED_RESCAN_CAP + 1, $asked);
        $batches = $this->queued->getArrayCopy();
        self::assertCount(2, $batches, 'one run per 25 titles, chained');
        self::assertCount(SettingsRegistry::MEDIAMANAGER_UNLISTED_RESCAN_CAP, $batches[0]);
        self::assertCount(1, $batches[1]);
        $askedPaths = array_merge($batches[0], $batches[1]);
        sort($askedPaths);
        self::assertSame($expectedPaths, $askedPaths);
    }

    /**
     * SF6: under every Scan Requests setting the title stays owed a read, so a later plain scan
     * reads it again, and only All Changes sends the rescan command.
     */
    public function testOnlyAllChangesRequestsAnUnlistedFileRescanAndEverySettingKeepsTheReadOwed(): void
    {
        $file = $this->title(10, '/m/Movies/Ten (2020)', 'Ten.mkv', connectionId: 1);
        foreach (\App\Connections\Registry\ScanRequests::cases() as $choice) {
            $this->queued->exchangeArray([]);
            $this->connection->exec('DELETE FROM runtime.mediamanager_owed_reads');
            self::assertSame($choice === \App\Connections\Registry\ScanRequests::All ? 1 : 0, $this->service($choice)->request([$file], ['radarr']));
            self::assertCount($choice === \App\Connections\Registry\ScanRequests::All ? 1 : 0, $this->queued);
            self::assertSame(['/m/Movies/Ten (2020)'], $this->owedPaths(), $choice->value . ' keeps the read owed');
        }
    }

    /**
     * A title is asked once per read that misses its file: not again on the next scan, again
     * after a later read still misses it, and never once a rescan finished.
     */
    public function testATitleIsAskedOncePerReadAndNeverAfterARescanFinished(): void
    {
        $file = $this->title(10, '/m/Movies/Ten (2020)', 'Ten.mkv', connectionId: 1);
        $owed = $this->owedReadRepository();

        self::assertSame(1, $this->service()->request([$file], ['radarr']));
        self::assertSame(0, $this->service()->request([], ['radarr']), 'no read since the ask');

        self::assertSame([], $owed->settleReads([10], '2099-01-01 00:00:00')->getValue()->dropped);
        self::assertSame(1, $this->service()->request([], ['radarr']), 'a later read still misses the file');

        self::assertTrue($owed->markRescanned(['/m/Movies/Ten (2020)'], '2099-01-01 00:00:01')->isSuccess());
        self::assertSame([], $owed->settleReads([10], '2099-01-01 06:00:00')->getValue()->dropped);
        self::assertSame(0, $this->service()->request([], ['radarr']), 'the rescan finished');
        self::assertCount(2, $this->queued);
    }

    /** A rescan the queue refused is asked again on the next scan without waiting for a read. */
    public function testARefusedQueueAsksAgainOnTheNextScan(): void
    {
        $file = $this->title(10, '/m/Movies/Ten (2020)', 'Ten.mkv', connectionId: 1);
        $this->queueFails = true;
        self::assertSame(0, $this->service()->request([$file], ['radarr']));

        $this->queueFails = false;
        self::assertSame(1, $this->service()->request([], ['radarr']));
        self::assertSame([['/m/Movies/Ten (2020)']], $this->queued->getArrayCopy());
    }

    /**
     * SF11: more titles to ask than one run, past the share of what the connection holds,
     * sends one rescan of its library instead of a chain, and the titles are not asked again.
     * Below the share the chain stands.
     */
    public function testManyUnlistedTitlesOfOneConnectionAskForOneLibraryRescan(): void
    {
        $cap = SettingsRegistry::MEDIAMANAGER_UNLISTED_RESCAN_CAP;
        $changed = [];
        for ($n = 1; $n <= $cap + 1; $n++) {
            $changed[] = $this->title(100 + $n, "/m/Movies/Movie {$n}", "Movie{$n}.mkv", connectionId: 1);
        }

        self::assertSame($cap + 1, $this->service(libraryRescan: true)->request($changed, ['radarr']));
        self::assertSame(['radarr_main'], $this->libraryRescans->getArrayCopy());
        self::assertCount(0, $this->queued);
        self::assertSame([], $this->owedReadRepository()->settleReads(range(101, 101 + $cap))->getValue()->dropped);
        self::assertSame(0, $this->service(libraryRescan: true)->request([], ['radarr']), 'the library rescan counts as finished');
        self::assertCount($cap + 1, $this->owedPaths(), 'the owed reads read the titles after it');

        // The same titles in a library four times larger stay under the share and are chained.
        $this->connection->exec('DELETE FROM runtime.mediamanager_owed_reads');
        $this->libraryRescans->exchangeArray([]);
        for ($n = 1; $n <= 3 * ($cap + 1); $n++) {
            $this->connection->exec("INSERT INTO media_titles (id, title, title_path, created_at, updated_at) VALUES (" . (1000 + $n) . ", 'Held {$n}', '/m/Movies/Held {$n}', '2026-10-10', '2026-10-10')");
            $this->connection->exec("INSERT INTO mediamanager_titles (media_title_id, connection_id, service, remote_id, created_at, updated_at) VALUES (" . (1000 + $n) . ", 1, 'radarr', '7', '2026-10-10', '2026-10-10')");
        }
        self::assertSame($cap + 1, $this->service(libraryRescan: true)->request($changed, ['radarr']));
        self::assertSame([], $this->libraryRescans->getArrayCopy());
        self::assertCount(2, $this->queued);
    }

    /** @return iterable<string, array{?string, list<string>, string}> */
    public static function libraryRescanHolds(): iterable
    {
        yield 'Radarr is moving a film' => ['MoveMovie', [], 'it is running MoveMovie'];
        yield 'its command queue cannot be read' => [null, [], 'its command queue could not be read'];
        yield 'a title to ask holds a file in use' => ['', ['/m/Movies/Movie 15'], '/m/Movies/Movie 15/Arriving.mkv is in use'];
    }

    /**
     * A rescan of the whole library beside a move to another filesystem records the files the
     * move is still copying, as the R32 lab measured on Radarr. With Skip Files in Use on, the
     * titles are asked in the usual chained runs instead, which hold a title in use. The
     * command queue is read before any title is walked.
     *
     * @param list<string> $inUse
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('libraryRescanHolds')]
    public function testAMoveOrAFileInUseAsksEachTitleRatherThanTheWholeLibrary(?string $move, array $inUse, string $because): void
    {
        $this->checkFileUse = true;
        $this->runningMove = $move;
        $this->inUse = $inUse;
        $cap = SettingsRegistry::MEDIAMANAGER_UNLISTED_RESCAN_CAP;
        $changed = [];
        for ($n = 1; $n <= $cap + 1; $n++) {
            $changed[] = $this->title(100 + $n, "/m/Movies/Movie {$n}", "Movie{$n}.mkv", connectionId: 1);
        }
        $logger = new \Tests\Support\Logging\SpyLogger();

        self::assertSame($cap + 1, $this->service(libraryRescan: true, logger: $logger)->request($changed, ['radarr']));

        self::assertSame([], $this->libraryRescans->getArrayCopy());
        self::assertSame([$cap, 1], array_map(count(...), $this->queued->getArrayCopy()));
        $walked = $move === '' ? array_slice($this->owedPaths(), 0, (int) array_search('/m/Movies/Movie 15', $this->owedPaths(), true) + 1) : [];
        self::assertSame($walked, $this->checked, 'the queue is read before any title is walked, and the walk stops at the first title in use');
        self::assertStringContainsString('rather than its whole library, because ' . $because . '.', implode("\n", $logger->messagesAt(\App\Core\Models\LogLevel::Verbose)));
    }

    /** With no move and nothing in use, or with Skip Files in Use off, the whole library is rescanned. */
    public function testTheWholeLibraryIsRescannedWhenNothingIsMovingOrTheCheckIsOff(): void
    {
        $cap = SettingsRegistry::MEDIAMANAGER_UNLISTED_RESCAN_CAP;
        $changed = [];
        for ($n = 1; $n <= $cap + 1; $n++) {
            $changed[] = $this->title(100 + $n, "/m/Movies/Movie {$n}", "Movie{$n}.mkv", connectionId: 1);
        }
        $this->checkFileUse = true;
        self::assertSame($cap + 1, $this->service(libraryRescan: true)->request($changed, ['radarr']));
        self::assertSame(['radarr_main'], $this->libraryRescans->getArrayCopy());
        self::assertCount($cap + 1, $this->checked);

        $this->connection->exec('DELETE FROM runtime.mediamanager_owed_reads');
        $this->libraryRescans->exchangeArray([]);
        $this->checked = [];
        $this->checkFileUse = false;
        $this->runningMove = 'MoveMovie';
        self::assertSame($cap + 1, $this->service(libraryRescan: true)->request($changed, ['radarr']));
        self::assertSame(['radarr_main'], $this->libraryRescans->getArrayCopy());
        self::assertSame([], $this->checked);
    }

    /**
     * Seeds a title with one changed file a rescan could list, and the media manager's record
     * of it, and returns the file id.
     */
    private function title(int $titleId, string $titlePath, string $filename, ?int $connectionId = null, ?string $remoteId = '5', bool $listed = false): int
    {
        $this->seedTitleChain($titleId, $titlePath, $titlePath . '/' . $filename);
        $fileId = (int) $this->connection->querySingle("SELECT id FROM media_files WHERE filename = '{$filename}'");
        if ($connectionId === null) {
            return $fileId;
        }

        $service = RowCast::string($this->connection->querySingle("SELECT type FROM connections WHERE id = {$connectionId}"));
        $remote = $remoteId === null ? 'NULL' : "'{$remoteId}'";
        $this->connection->exec("INSERT INTO mediamanager_titles (media_title_id, connection_id, service, remote_id, created_at, updated_at) VALUES ({$titleId}, {$connectionId}, '{$service}', {$remote}, '2026-10-10', '2026-10-10')");
        // A movie is a movie title, and an episode or track sits at an entry the manager lists.
        if ($service === 'radarr') {
            $this->connection->exec("UPDATE media_titles SET kind = 'movie' WHERE id = {$titleId}");
        } else {
            $this->connection->exec("INSERT INTO media_entry_items (media_entry_id, media_item_id, media_title_id, position, created_at) SELECT e.id, i.id, {$titleId}, 1, '2026-10-10' FROM media_entries e JOIN media_items i ON i.media_title_id = e.media_title_id WHERE e.media_title_id = {$titleId}");
            $this->connection->exec("INSERT INTO mediamanager_entries (media_entry_id, connection_id, service, created_at, updated_at) SELECT id, {$connectionId}, '{$service}', '2026-10-10', '2026-10-10' FROM media_entries WHERE media_title_id = {$titleId}");
        }
        if ($listed) {
            $this->connection->exec("INSERT INTO mediamanager_files (media_file_id, connection_id, service, remote_file_id, created_at, updated_at) VALUES ({$fileId}, {$connectionId}, '{$service}', '9', '2026-10-10', '2026-10-10')");
        }

        return $fileId;
    }

    /** Attaches the test's runtime database file and creates the owed reads in it. */
    private function attachRuntime(SqliteConnection $db): void
    {
        if ((int) $db->querySingle("SELECT count(*) FROM pragma_database_list WHERE name = 'runtime'") === 0) {
            $statement = $db->prepare('ATTACH DATABASE :file AS runtime');
            self::assertNotFalse($statement);
            $statement->bindValue(':file', $this->satelliteDbDir . '/runtime.db', SQLITE3_TEXT);
            self::assertNotFalse($statement->execute());
            $statement->close();
        }
        foreach (RuntimeSchema::mediaManagerOwedReadStatements() as $sql) {
            self::assertTrue($db->exec($sql));
        }
    }

    private function owedReadRepository(): MediaManagerOwedReadRepository
    {
        $main = $this->mainDatabase();
        $this->attachRuntime($main->getDb());

        return new MediaManagerOwedReadRepository($main, self::createStub(LoggerInterface::class), new SqliteRunnerFactory());
    }

    /** @return list<string> */
    private function owedPaths(): array
    {
        $paths = [];
        $rows = $this->connection->query('SELECT title_path FROM runtime.mediamanager_owed_reads ORDER BY title_path');
        self::assertNotFalse($rows);
        while (($row = $rows->fetchArray(SQLITE3_NUM)) !== false) {
            $paths[] = RowCast::string($row[0]);
        }

        return $paths;
    }

    private function service(\App\Connections\Registry\ScanRequests $choice = \App\Connections\Registry\ScanRequests::All, bool $libraryRescan = false, ?LoggerInterface $logger = null): UnlistedFileRescans
    {
        $logger ??= self::createStub(LoggerInterface::class);
        $cache = self::createStub(VersionedCache::class);
        $cache->method('get')->willReturnCallback(static fn(string $ns, string $key, callable $loader): mixed => $loader());
        $main = $this->mainDatabase();
        $this->attachRuntime($main->getDb());
        $satellites = new MediaManagerSatelliteRepository(
            $main,
            $logger,
            new SqliteRunnerFactory(),
            $cache,
            new MediaIdentityRepository($main, $logger, new SqliteRunnerFactory()),
            resultHandler: new \App\Core\Utils\ResultHandler($logger),
        );

        $connections = [
            'radarr_main'  => new Connection('radarr_main', 'Radarr', 'radarr', true, 'radarr.lab', 7878, false, '', 'key', '', [], $choice),
            'sonarr_main'  => new Connection('sonarr_main', 'Sonarr', 'sonarr', true, 'sonarr.lab', 8989, false, '', 'key', '', [], \App\Connections\Registry\ScanRequests::All),
            'lidarr_main'  => new Connection('lidarr_main', 'Lidarr', 'lidarr', true, 'lidarr.lab', 8686, false, '', 'key', '', [], \App\Connections\Registry\ScanRequests::All),
            'radarr_quiet' => new Connection('radarr_quiet', 'Quiet Radarr', 'radarr', true, 'radarr2.lab', 7879, false, '', 'key', '', [], \App\Connections\Registry\ScanRequests::Off),
        ];
        $config = self::createStub(Config::class);
        $config->method('settingBool')->willReturnCallback(fn(string $key): bool => $key === 'tasks.default_check_file_use' && $this->checkFileUse);
        $registry = self::createStub(ConnectionRegistry::class);
        $registry->method('getConnection')->willReturnCallback(static fn(?string $id): ?Connection => $connections[$id ?? ''] ?? null);

        $firstInUse = function (string $titlePath): ?string {
            $this->checked[] = $titlePath;
            return in_array($titlePath, $this->inUse, true) ? $titlePath . '/Arriving.mkv' : null;
        };
        $request = new class ($this->queued, $this->queueFails, $firstInUse) implements MediaManagerRescanRequest {
            /**
             * @param \ArrayObject<int, list<string>> $queued
             * @param \Closure(string): ?string $firstInUse
             */
            public function __construct(private readonly \ArrayObject $queued, private readonly bool $fails, private readonly \Closure $firstInUse) {}

            public function firstInUse(string $titlePath): ?string
            {
                return ($this->firstInUse)($titlePath);
            }

            public function queueRescan(array $titlePaths): Result
            {
                if ($this->fails) {
                    return Result::databaseFailure('the queue refused');
                }
                $this->queued[] = $titlePaths;
                return Result::success('queued');
            }
        };
        $library = new class ($this->libraryRescans, $this->runningMove) implements MediaManagerLibraryRescan {
            /** @param \ArrayObject<int, string> $sent */
            public function __construct(private readonly \ArrayObject $sent, private readonly ?string $move) {}

            public function runningMove(Connection $connection): Result
            {
                return $this->move === null ? Result::commandFailure('the queue could not be read') : Result::successWithString($this->move);
            }

            public function types(): array
            {
                return ['sonarr', 'radarr'];
            }

            public function rescanLibrary(Connection $connection): Result
            {
                $this->sent[] = $connection->id;
                return Result::successWithString('movies');
            }
        };

        $lidarrRescan = new class implements MediaManagerTitleRescan {
            public function types(): array
            {
                return ['lidarr'];
            }

            public function resolveTitle(string $titlePath): Result
            {
                return Result::noOp('not used by this test');
            }

            public function rescanAndWait(MediaManagerTitle $title): Result
            {
                return Result::noOp('not used by this test');
            }
        };
        $rescans = new MediaManagerTitleRescans(array_merge(
            MediaManagerPorts::keyed(MediaManagerPorts::servarrCommands(
                self::createStub(ServarrProcessor::class),
                self::createStub(ServarrCommandProcessor::class),
                self::createStub(ServarrFileRenameProcessor::class),
            )),
            MediaManagerPorts::keyed($lidarrRescan),
        ));

        return new UnlistedFileRescans(
            $satellites,
            new MediaManagerOwedReadRepository($main, $logger, new SqliteRunnerFactory()),
            $registry,
            $rescans,
            new MediaManagerLibraryRescans($libraryRescan ? MediaManagerPorts::keyed($library) : []),
            $request,
            new ResultHandler($logger),
            $logger,
            $config,
        );
    }
}
