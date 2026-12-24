<?php

declare(strict_types=1);

namespace Tests\Unit\MediaManager;

use App\Config\SettingsRegistry;
use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionRegistry;
use App\Connections\Servarr\Updates\ServarrCommandProcessor;
use App\Connections\Servarr\Updates\ServarrFileRenameProcessor;
use App\Connections\Servarr\Updates\ServarrProcessor;
use App\Core\Cache\VersionedCache;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\RowCast;
use App\Library\Identity\MediaIdentityRepository;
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

    private bool $queueFails = false;

    /** @var list<string> Title paths the file use check finds in use. */
    private array $inUse = [];

    /** @var list<string> Title paths the file use check was asked about, in order. */
    private array $checked = [];

    protected function setUp(): void
    {
        $this->setUpSatelliteDatabase();
        $this->connection = $this->db();
        $this->queued = new \ArrayObject();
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
     * and a large library's lookup ran 3 h 17 min under another step's row.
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
            $this->connection->exec('DELETE FROM owed_media_manager_reads');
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
     * Titles past one run, even every title the connection holds, are asked title by title in
     * chained runs, and the connection is never asked on its own to rescan its whole library,
     * because a whole-library rescan reads every title where a few changed. Only the Rescan All
     * item of a connection's menu on the Connections page, whose name says so, rescans a whole
     * library.
     */
    public function testManyUnlistedTitlesOfOneConnectionAreAskedTitleByTitleNeverAsTheWholeLibrary(): void
    {
        $cap = SettingsRegistry::MEDIAMANAGER_UNLISTED_RESCAN_CAP;
        $changed = [];
        for ($n = 1; $n <= $cap + 1; $n++) {
            $changed[] = $this->title(100 + $n, "/m/Movies/Movie {$n}", "Movie{$n}.mkv", connectionId: 1);
        }

        self::assertSame($cap + 1, $this->service()->request($changed, ['radarr']));
        self::assertSame([$cap, 1], array_map(count(...), $this->queued->getArrayCopy()));
        self::assertSame(0, $this->service()->request([], ['radarr']), 'each title is asked once per read');
    }

    /** @return iterable<string, array{list<string>, int, list<int>}> */
    public static function chainedRuns(): iterable
    {
        $cap = SettingsRegistry::MEDIAMANAGER_UNLISTED_RESCAN_CAP;
        yield 'a title to ask holds a file in use' => [['/m/Movies/Movie 15'], $cap + 1, [$cap, 1]];
        yield 'exactly one run of titles' => [[], $cap, [$cap]];
        yield 'three runs of titles' => [[], 2 * $cap + 1, [$cap, $cap, 1]];
    }

    /**
     * However many titles a scan owes, each is asked in the chained runs, which hold a title in
     * use themselves, so the scan walks no title for a file in use before it queues them.
     *
     * @param list<string> $inUse
     * @param list<int> $runs the number of titles in each run queued
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('chainedRuns')]
    public function testEveryOwedTitleIsAskedInChainedRuns(array $inUse, int $titles, array $runs): void
    {
        $this->inUse = $inUse;
        $changed = [];
        for ($n = 1; $n <= $titles; $n++) {
            $changed[] = $this->title(100 + $n, "/m/Movies/Movie {$n}", "Movie{$n}.mkv", connectionId: 1);
        }

        self::assertSame($titles, $this->service()->request($changed, ['radarr']));

        self::assertSame($runs, array_map(count(...), $this->queued->getArrayCopy()));
        self::assertSame([], $this->checked, 'no title is walked for a file in use before the runs are queued');
    }

    /**
     * Titles of two media managers past one run are asked together in the chained runs, and
     * neither manager is asked to rescan its whole library.
     */
    public function testTitlesOfTwoMediaManagersAreAskedInChainedRunsNeverAsAWholeLibrary(): void
    {
        $cap = SettingsRegistry::MEDIAMANAGER_UNLISTED_RESCAN_CAP;
        $changed = [];
        for ($n = 1; $n <= $cap + 1; $n++) {
            $changed[] = $this->title(100 + $n, "/m/Movies/Movie {$n}", "Movie{$n}.mkv", connectionId: 1);
            $changed[] = $this->title(300 + $n, "/m/TV/Show {$n}", "Show{$n} - S01E01.mkv", connectionId: 2);
        }

        self::assertSame(2 * ($cap + 1), $this->service()->request($changed, ['radarr', 'sonarr']));
        self::assertSame([$cap, $cap, 2], array_map(count(...), $this->queued->getArrayCopy()));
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
        \Tests\Support\RuntimeOwedWorkViews::create($db);
    }

    private function owedReadRepository(): MediaManagerOwedReadRepository
    {
        $main = $this->mainDatabase();
        $this->attachRuntime($main->getDb());

        return new MediaManagerOwedReadRepository($main, self::createStub(LoggerInterface::class), new SqliteRunnerFactory(), new \App\Library\Owed\OwedWorkLedger($main, self::createStub(LoggerInterface::class), new SqliteRunnerFactory()));
    }

    /** @return list<string> */
    private function owedPaths(): array
    {
        $paths = [];
        $rows = $this->connection->query('SELECT title_path FROM owed_media_manager_reads ORDER BY title_path');
        self::assertNotFalse($rows);
        while (($row = $rows->fetchArray(SQLITE3_NUM)) !== false) {
            $paths[] = RowCast::string($row[0]);
        }

        return $paths;
    }

    private function service(\App\Connections\Registry\ScanRequests $choice = \App\Connections\Registry\ScanRequests::All, ?LoggerInterface $logger = null): UnlistedFileRescans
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
        $lidarrRescan = new class implements MediaManagerTitleRescan {
            public function types(): array
            {
                return ['lidarr'];
            }

            public function resolveTitle(string $titlePath): Result
            {
                return Result::noOp('not used by this test');
            }

            public function rescanAndWait(MediaManagerTitle $title, bool $mayAddTitles): Result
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
            new MediaManagerOwedReadRepository($main, $logger, new SqliteRunnerFactory(), new \App\Library\Owed\OwedWorkLedger($main, $logger, new SqliteRunnerFactory())),
            $registry,
            $rescans,
            $request,
            new ResultHandler($logger),
            $logger,
        );
    }
}
