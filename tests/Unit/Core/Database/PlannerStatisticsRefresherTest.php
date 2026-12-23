<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database;

use App\Core\Database\MainDatabase;
use App\Core\Database\PlannerStatisticsRefresher;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\Cast;
use App\Core\Utils\ResultHandler;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The refresher exists for two observable effects. A planner that had been told the `jobs` table
 * holds nine rows stops reading all of them, and a connection that is already open finds that
 * out without being restarted.
 *
 * Four fixture properties are load-bearing, each of them a mistake made while building this:
 *
 * - Five statuses, not three. `sqlite_stat1`'s second column is rows-per-distinct-value,
 * so 1000 rows over 3 statuses reads `1000 334 334` and `IN` over two of them estimates
 * 67% of the table. At which point a scan is the *correct* plan and no refresh can
 * change it. Five statuses give `1000 200 200`, an estimate of 40%, and the index wins.
 * - The query selects columns the index does not cover. A covering index is chosen
 * whatever the statistics say, which hides the effect entirely.
 * - Every `job_id` in the runtime fixture is distinct, so a seek there returns one row.
 * A value matching most of the table makes a scan correct, as above.
 * - Results are drained and finalized. An unfinalized `SQLite3Result` holds a read
 * transaction open, pinning the connection to a snapshot in which the refresh has not
 * happened. It then observes nothing, for a reason that has nothing to do with cookies.
 *
 * The connection under test is opened *after* the stale statistics are written, because
 * SQLite loads `sqlite_stat1` once and a connection that never saw the stale numbers cannot
 * demonstrate being freed from them.
 */
final class PlannerStatisticsRefresherTest extends TestCase
{
    use AssertsResults;
    use CreatesTemporaryDirectories;

    /**
     * The orphan sweep in the shape it ships, deliberately not index-covered. Its `+id` is
     * what lets SQLite before 3.46 take the index once the numbers are real.
     */
    private const string SWEEP_SQL = "SELECT id, status, worker_pid, updated_at
        FROM \"jobs\"
        WHERE status IN ('starting', 'running')
        ORDER BY +id ASC";

    /** A lookup in the ATTACHed runtime schema, whose cookie is separate from main's. */
    private const string RUNTIME_SQL = 'SELECT id, line FROM runtime.job_logs WHERE job_id = 421';

    private string $dir = '';
    private string $dbPath = '';
    private string $runtimePath = '';
    private ?SqliteConnection $db = null;
    private ?SqliteConnection $observer = null;

    protected function setUp(): void
    {
        $this->dir = $this->createTemporaryDirectory('plannerstats');
        $this->dbPath = $this->dir . '/library.db';
        $this->runtimePath = $this->dir . '/runtime.db';

        $this->seedDatabasesWithStaleStatistics();

        // Opened only now, so it loads the stale statistics the way a worker process would.
        $this->db = new SqliteConnection($this->dbPath, SQLITE3_OPEN_READWRITE);
        $this->db->busyTimeout(10000);
        $this->db->exec('ATTACH DATABASE \'' . $this->runtimePath . '\' AS runtime');
    }

    protected function tearDown(): void
    {
        $this->observer?->close();
        $this->observer = null;
        $this->db?->close();
        $this->db = null;

    }

    // the statistics themselves

    public function testStaleStatisticsMakeThePlannerScanAndTheRefreshStopsIt(): void
    {
        self::assertStringContainsString(
            'SCAN jobs',
            $this->planFor($this->db, self::SWEEP_SQL),
            'the fixture must start out planning a full scan, or it is not reproducing the defect',
        );

        $result = $this->createRefresher()->run();
        self::assertTrue($result->isSuccess(), 'refresh should succeed');

        $plan = $this->planFor($this->db, self::SWEEP_SQL);
        self::assertStringContainsString('idx_jobs_status', $plan, 'the index should now be used');
        self::assertStringNotContainsString('SCAN jobs', $plan, 'the full scan should be gone');
    }

    public function testReplacesTheStaleRowCountWithTheRealOne(): void
    {
        self::assertSame('9 9 1', $this->statFor('idx_jobs_status'), 'fixture precondition');

        $result = $this->createRefresher()->run();
        self::assertTrue($result->isSuccess());

        self::assertStringStartsWith('1000 ', $this->statFor('idx_jobs_status'));
    }

    /**
 * Pins the `analysis_limit = 0` reset. A bound ANALYZE records what it *sampled*. The
 * V60 defect. So with a 400-row cap on a 1000-row table the recorded per-value count is
 * the cap, not the truth. Deleting that line from the refresher fails this test.
 */
    public function testClearsAnInheritedAnalysisLimitSoTheCountsAreRealNotSampled(): void
    {
        $db = $this->db;
        self::assertInstanceOf(SqliteConnection::class, $db);
        $db->exec('PRAGMA analysis_limit = 400;');

        $result = $this->createRefresher()->run();
        self::assertTrue($result->isSuccess());

        // 1000 rows over 5 distinct statuses, all sharing one queued_at.
        self::assertSame(
            '1000 200 200',
            $this->statFor('idx_jobs_status'),
            'a sampled ANALYZE would record the 400-row cap here instead of the real counts',
        );
    }

    public function testCountsStatisticsRowsInAttachedSchemasToo(): void
    {
        $db = $this->db;
        self::assertInstanceOf(SqliteConnection::class, $db);

        $result = $this->createRefresher()->run();
        self::assertTrue($result->isSuccess());

        $mainRows = Cast::toInt($db->querySingle('SELECT count(*) FROM main.sqlite_stat1'));
        $runtimeRows = Cast::toInt($db->querySingle('SELECT count(*) FROM runtime.sqlite_stat1'));

        self::assertGreaterThan(0, $runtimeRows, 'the attached schema should have been analyzed');
        self::assertSame($mainRows + $runtimeRows, $result->getValue(), 'the count spans every attached schema');
    }

    /**
 * A read-only database fails at the cookie bump as well as at the ANALYZE, so asserting
 * only `isFailure()` cannot tell which step reported. And would still pass if the
 * per-table loop stopped aborting on failure. The message has to name the analyze.
 */
    public function testAnalyzeFailureIsReportedAsADatabaseFailureAndStopsTheLoop(): void
    {
        $this->db?->close();
        $this->db = new SqliteConnection($this->dbPath, SQLITE3_OPEN_READONLY);

        $result = $this->createRefresher()->run();

        self::assertTrue($result->isFailure(), 'a read-only database cannot be analyzed');
        self::assertStringNotContainsString(
            'schema cookie',
            $result->getMessage(),
            'the failing ANALYZE should be what is reported — reaching the cookie bump means the'
            . ' per-table loop carried on past a failure',
        );
    }

    /**
 * `temp` holds only this connection's own scratch objects, no other connection can see
 * it, and it dies with the connection. So it is skipped. Without a temp object in play
 * `temp` is not even in `database_list`, which is why this test creates one.
 */
    public function testSkipsTheTempSchema(): void
    {
        $db = $this->db;
        self::assertInstanceOf(SqliteConnection::class, $db);

        $db->exec('CREATE TEMP TABLE t_probe (a INTEGER)');
        $db->exec('CREATE INDEX temp.idx_t_probe ON t_probe(a)');
        for ($i = 1; $i <= 20; $i++) {
            $db->exec('INSERT INTO t_probe (a) VALUES (' . $i . ')');
        }
        self::assertGreaterThan(0, $this->schemaCount($db, 'temp'), 'temp must be attached for this test to mean anything');

        $result = $this->createRefresher()->run();
        self::assertTrue($result->isSuccess());

        self::assertSame(
            0,
            Cast::toInt($db->querySingle("SELECT count(*) FROM temp.sqlite_master WHERE name = 'sqlite_stat1'")),
            'temp should not have been analyzed',
        );
    }

    private function schemaCount(SqliteConnection $db, string $schema): int
    {
        $result = $db->query('PRAGMA database_list');
        self::assertNotFalse($result);

        $found = 0;
        while ($row = $result->fetchArray(SQLITE3_ASSOC)) {
            if (Cast::toString($row['name'] ?? '') === $schema) {
                $found++;
            }
        }
        $result->finalize();

        return $found;
    }

    // reaching connections that are already open

    /**
 * The reason the cookie bump exists: FrankenPHP workers never recycle, so without it the
 * web tier keeps its install-day plan until the next deploy.
 */
    public function testAConnectionOpenedBeforeTheRefreshRePlansWithoutReconnecting(): void
    {
        $observer = $this->openObserver();

        // A real statement, so it has loaded the stale statistics and holds a cached
        // prepared statement. The shape a long-lived worker connection is in.
        self::assertSame(1, $this->drain($observer, self::SWEEP_SQL));
        $cached = $observer->prepare(self::SWEEP_SQL);
        self::assertNotFalse($cached);
        $cached->execute();

        self::assertStringContainsString(
            'SCAN jobs',
            $this->planFor($observer, self::SWEEP_SQL),
            'the observer must start on the stale plan',
        );

        $result = $this->createRefresher()->run();
        self::assertTrue($result->isSuccess());

        // A real statement is what makes SQLite notice the cookie moved; EXPLAIN QUERY PLAN
        // alone does not.
        self::assertSame(1, $this->drain($observer, self::SWEEP_SQL));

        $plan = $this->planFor($observer, self::SWEEP_SQL);
        self::assertStringContainsString(
            'idx_jobs_status',
            $plan,
            'the already-open connection should have reloaded the refreshed statistics',
        );
        self::assertStringNotContainsString('SCAN jobs', $plan);

        // The statement prepared before the bump must survive the schema reload.
        $cached->reset();
        $rows = 0;
        $res = $cached->execute();
        self::assertNotFalse($res);
        while ($res->fetchArray(SQLITE3_ASSOC)) {
            $rows++;
        }
        $res->finalize();
        self::assertSame(1, $rows, 'a statement prepared before the bump still executes after it');
        $cached->close();
    }

    /**
 * A cookie is per schema, so `runtime.db`'s freshly written statistics reach an open
 * connection only if `runtime`'s own cookie moves. Bumping `main` does nothing for it.
 */
    public function testTheAttachedRuntimeSchemaRePlansForAnOpenConnectionToo(): void
    {
        $observer = $this->openObserver();
        self::assertSame(1, $this->drain($observer, self::RUNTIME_SQL));

        self::assertStringContainsString(
            'SCAN runtime.job_logs',
            $this->planFor($observer, self::RUNTIME_SQL),
            'the observer must start on the stale runtime plan',
        );

        $result = $this->createRefresher()->run();
        self::assertTrue($result->isSuccess());

        self::assertSame(1, $this->drain($observer, self::RUNTIME_SQL));

        $plan = $this->planFor($observer, self::RUNTIME_SQL);
        self::assertStringContainsString(
            'idx_job_logs_job',
            $plan,
            "runtime's own cookie must be bumped — main's does not carry it",
        );
        self::assertStringNotContainsString('SCAN runtime.job_logs', $plan);
    }

    public function testLeavesNoBumpTableBehindInAnySchema(): void
    {
        $db = $this->db;
        self::assertInstanceOf(SqliteConnection::class, $db);

        $result = $this->createRefresher()->run();
        self::assertTrue($result->isSuccess());

        foreach (['main', 'runtime'] as $schema) {
            self::assertSame(
                0,
                Cast::toInt($db->querySingle(
                    'SELECT count(*) FROM ' . $schema . ".sqlite_master WHERE name LIKE '__planner_stats_bump%'",
                )),
                "no bump table should survive in {$schema}",
            );
        }
    }

    public function testTheBumpActuallyMovesEverySchemaCookie(): void
    {
        $db = $this->db;
        self::assertInstanceOf(SqliteConnection::class, $db);

        $before = [
            'main' => Cast::toInt($db->querySingle('PRAGMA main.schema_version')),
            'runtime' => Cast::toInt($db->querySingle('PRAGMA runtime.schema_version')),
        ];

        $result = $this->createRefresher()->run();
        self::assertTrue($result->isSuccess());

        foreach ($before as $schema => $was) {
            self::assertGreaterThan(
                $was,
                Cast::toInt($db->querySingle('PRAGMA ' . $schema . '.schema_version')),
                "the {$schema} cookie should have moved",
            );
        }
    }

    // refreshing only what a scan outgrew

    /** `jobs` records 9 rows and holds 1,000, which is past ten times its count. */
    public function testATableGrownPastTheFactorIsAnalyzedAndTheCookieMoves(): void
    {
        $db = $this->db;
        self::assertInstanceOf(SqliteConnection::class, $db);
        $cookie = Cast::toInt($db->querySingle('PRAGMA main.schema_version'));
        $runtimeCookie = Cast::toInt($db->querySingle('PRAGMA runtime.schema_version'));

        $result = $this->createRefresher()->refreshOutgrown(100, 10);

        self::assertSame([true, ['jobs'], '1000 200 200'], [$result->isSuccess(), $result->getValue(), $this->statFor('idx_jobs_status')]);
        self::assertGreaterThan($cookie, Cast::toInt($db->querySingle('PRAGMA main.schema_version')));
        self::assertSame($runtimeCookie, Cast::toInt($db->querySingle('PRAGMA runtime.schema_version')), 'a scan writes main only');
    }

    public function testATableUnderTheMinimumOrTheFactorIsLeftAlone(): void
    {
        $db = $this->db;
        self::assertInstanceOf(SqliteConnection::class, $db);
        $cookie = Cast::toInt($db->querySingle('PRAGMA main.schema_version'));

        $underMinimum = self::assertSucceeded($this->createRefresher()->refreshOutgrown(2000, 10));
        $underFactor = self::assertSucceeded($this->createRefresher()->refreshOutgrown(100, 200));

        self::assertSame([[], []], [$underMinimum, $underFactor]);
        self::assertSame('9 9 1', $this->statFor('idx_jobs_status'));
        self::assertSame($cookie, Cast::toInt($db->querySingle('PRAGMA main.schema_version')), 'nothing analyzed, nothing to reload');
    }

    /**
     * A table with no `sqlite_stat1` row, as every table of a first scan has, qualifies at the
     * minimum. A WITHOUT ROWID table has no rowid to bound its count and is counted instead. A
     * virtual table records nothing, so analyzing it would repeat on every call.
     */
    public function testATableWithNoRecordedCountQualifiesAtTheMinimum(): void
    {
        $db = $this->db;
        self::assertInstanceOf(SqliteConnection::class, $db);
        $db->exec('CREATE TABLE plain (a INTEGER)');
        $db->exec('CREATE TABLE keyed (k INTEGER PRIMARY KEY, v TEXT) WITHOUT ROWID');
        $db->exec('CREATE TABLE small (a INTEGER)');
        $db->exec('CREATE VIRTUAL TABLE words USING fts5(body)');
        $db->exec('WITH RECURSIVE n(i) AS (SELECT 1 UNION ALL SELECT i + 1 FROM n WHERE i < 50)'
            . ' INSERT INTO plain SELECT i FROM n');
        $db->exec('INSERT INTO keyed SELECT a, \'v\' FROM plain');
        $db->exec('INSERT INTO small SELECT a FROM plain WHERE a < 5');
        $db->exec('INSERT INTO words SELECT \'w\' || a FROM plain');

        $analyzed = self::assertSucceeded($this->createRefresher()->refreshOutgrown(20, 200));

        self::assertSame(['keyed', 'plain', 'words_content', 'words_docsize'], $analyzed);
        self::assertSame(['50', '50 1'], [$this->tableStat('plain'), $this->tableStat('keyed')]);
        self::assertSame('', $this->tableStat('small'));
    }

    /**
     * `ANALYZE` of an empty table writes a zero count for its partial index. Neither refresh
     * keeps one, because the planner would take a scan of that index as free once rows arrive.
     */
    public function testNeitherRefreshKeepsTheZeroCountOfAnEmptyTable(): void
    {
        $db = $this->db;
        self::assertInstanceOf(SqliteConnection::class, $db);
        $db->exec('CREATE TABLE pending (id INTEGER PRIMARY KEY, name TEXT, gone TEXT)');
        $db->exec('CREATE INDEX idx_pending_name ON pending (name) WHERE gone IS NULL');
        $db->exec('ANALYZE main.pending');
        self::assertSame('0 0', $this->tableStat('pending'), 'fixture precondition');

        self::assertSame(['jobs'], self::assertSucceeded($this->createRefresher()->refreshOutgrown(100, 10)));
        self::assertSame('', $this->tableStat('pending'), 'the in-scan refresh forgets it');

        $db->exec('ANALYZE main.pending');
        self::assertSucceeded($this->createRefresher()->run());
        self::assertSame('', $this->tableStat('pending'), 'the full refresh forgets it');
        self::assertStringStartsWith('1000 ', $this->statFor('idx_jobs_status'));
    }

    /**
     * A scan's merge fills `media_titles`' MusicBrainz ids after the scan's statistics were
     * taken, and adds no row. Statistics that record every title under one value made the moved
     * pair query read the whole table once per title.
     */
    public function testAnIndexRecordedWhileItsColumnWasEmptyIsAnalyzedOnceTheColumnFills(): void
    {
        $db = $this->db;
        self::assertInstanceOf(SqliteConnection::class, $db);
        $this->createTitles($db);
        $db->exec('ANALYZE main.titles');
        self::assertSame('2000 2000', $this->statFor('idx_titles_group'), 'fixture precondition: taken while empty');
        self::assertSame(['jobs'], self::assertSucceeded($this->createRefresher()->refreshOutgrown(100, 10)), 'an empty column is no reason');
        self::assertStringContainsString('SCAN p', $this->planFor($db, self::SAME_GROUP_SQL), 'fixture precondition: the stale plan');

        $db->exec("UPDATE titles SET grp = 'g' || (id % 600) WHERE id <= 1800");

        self::assertSame(['titles'], self::assertSucceeded($this->createRefresher()->refreshOutgrown(100, 10)));
        self::assertSame('2000 4', $this->statFor('idx_titles_group'), '600 groups of three and 200 still empty');
        self::assertStringContainsString('USING INDEX idx_titles_group', $this->planFor($db, self::SAME_GROUP_SQL));
        self::assertSame([], self::assertSucceeded($this->createRefresher()->refreshOutgrown(100, 10)), 'a second call finds nothing');
    }

    /** A column that holds one value, or that a partial index covers, is not analyzed on every call. */
    public function testAnIndexWhoseColumnStillHoldsOneValueIsLeftAlone(): void
    {
        $db = $this->db;
        self::assertInstanceOf(SqliteConnection::class, $db);
        $this->createTitles($db);
        $db->exec("UPDATE titles SET kind = 'album'");
        $db->exec('CREATE INDEX idx_titles_kind ON titles (kind)');
        $db->exec('CREATE INDEX idx_titles_named ON titles (grp) WHERE kind IS NOT NULL');
        $db->exec('ANALYZE main.titles');
        self::assertSame(['jobs'], self::assertSucceeded($this->createRefresher()->refreshOutgrown(100, 10)));

        $db->exec("UPDATE titles SET kind = 'album', grp = NULL");

        self::assertSame([], self::assertSucceeded($this->createRefresher()->refreshOutgrown(100, 10)));
        self::assertSame('2000 2000', $this->statFor('idx_titles_kind'));
    }

    /** The moved pair query's shape: a self-join on a NOCASE index. */
    private const string SAME_GROUP_SQL = 'SELECT s.id, p.id FROM titles s
        JOIN titles p ON p.grp = s.grp COLLATE NOCASE AND p.kind = s.kind AND p.id <> s.id';

    /** 2,000 titles of one kind whose group id is not filled yet. */
    private function createTitles(SqliteConnection $db): void
    {
        $db->exec('CREATE TABLE titles (id INTEGER PRIMARY KEY, kind TEXT, grp TEXT)');
        $db->exec('CREATE INDEX idx_titles_group ON titles (grp COLLATE NOCASE)');
        $db->exec("WITH RECURSIVE n(i) AS (SELECT 1 UNION ALL SELECT i + 1 FROM n WHERE i < 2000) INSERT INTO titles (id, kind) SELECT i, 'album' FROM n");
    }

    public function testASecondCallAfterTheRefreshFindsNothingOutgrown(): void
    {
        $refresher = $this->createRefresher();

        self::assertSame(['jobs'], self::assertSucceeded($refresher->refreshOutgrown(100, 10)));
        self::assertSame([], self::assertSucceeded($refresher->refreshOutgrown(100, 10)));
    }

    private function tableStat(string $table): string
    {
        $db = $this->db;
        self::assertInstanceOf(SqliteConnection::class, $db);
        $stat = $db->querySingle("SELECT stat FROM sqlite_stat1 WHERE tbl = '" . $table . "' ORDER BY idx LIMIT 1");

        return is_string($stat) ? $stat : '';
    }

    // helpers

    /** A contended ANALYZE reports failure before statistics or schema cookies change. */
    public function testBusyAnalyzeStopsBeforeChangingStatisticsOrCookies(): void
    {
        $db = $this->db;
        if ($db === null) {
            self::fail('The fixture connection is closed.');
        }
        $db->busyTimeout(0);
        $cookie = $db->querySingle('PRAGMA schema_version');
        $holder = new SqliteConnection($this->dbPath);
        $holder->exec('BEGIN IMMEDIATE');
        try {
            $result = $this->createRefresher()->run();
            self::assertSame([
                true, 'PlannerStatisticsRefresher', 'executeWrite failed (5): database is locked',
                '9 9 1', $cookie,
            ], [
                $result->isDatabaseFailure(), $result->getCategory(), $result->getMessage(),
                $this->statFor('idx_jobs_status'), $db->querySingle('PRAGMA schema_version'),
            ]);
        } finally {
            $holder->exec('ROLLBACK');
            $holder->close();
        }
    }

    /** A released write lock lets ANALYZE refresh both attached schemas on its retry. */
    public function testBusyAnalyzeRefreshesAfterTheLockIsReleased(): void
    {
        $db = $this->db;
        if ($db === null) {
            self::fail('The fixture connection is closed.');
        }
        $db->busyTimeout(0);
        $holder = new SqliteConnection($this->dbPath);
        $holder->exec('BEGIN IMMEDIATE');
        $retries = [];
        $logger = self::createStub(LoggerInterface::class);
        $logger->method('debug')->willReturnCallback(
            static function (string|array $message, ?string $category) use ($holder, &$retries): void {
                $retries[] = [$message, $category];
                if (count($retries) === 1) {
                    $holder->exec('ROLLBACK');
                }
            },
        );
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($db);
        $refresher = new PlannerStatisticsRefresher($main, new SqliteRunnerFactory(), $logger, new ResultHandler($logger));
        try {
            $result = $refresher->run();
            self::assertCount(2, $retries);
            self::assertSame([
                true, '1000 200 200', '1000 1',
                ['analyzeTable busy/locked (attempt 1/5). Retrying in 100ms. Error: (5) database is locked', 'PlannerStatisticsRefresher'],
            ], [
                $result->isSuccess(), $this->statFor('idx_jobs_status'),
                $db->querySingle("SELECT stat FROM runtime.sqlite_stat1 WHERE idx = 'idx_job_logs_job'"), $retries[0],
            ]);
            self::assertSame('PlannerStatisticsRefresher', $retries[1][1]);
            self::assertIsString($retries[1][0]);
            // Either table can be the one that took longest, because each took only as long as the computer let it.
            self::assertMatchesRegularExpression(
                '/^Refreshed query-planner statistics: 2 index rows from 2 tables in \d+ ms \(longest single lock hold \d+ ms on (main\.jobs|runtime\.job_logs)\); bumped the schema cookie of 2 schemas\.$/',
                $retries[1][0],
            );
        } finally {
            $holder->close();
        }
    }

    private function openObserver(): SqliteConnection
    {
        $observer = new SqliteConnection($this->dbPath, SQLITE3_OPEN_READWRITE);
        $observer->busyTimeout(10000);
        $observer->exec('ATTACH DATABASE \'' . $this->runtimePath . '\' AS runtime');
        $this->observer = $observer;

        return $observer;
    }

    private function createRefresher(): PlannerStatisticsRefresher
    {
        $libraryDb = self::createStub(MainDatabase::class);
        $libraryDb->method('getDb')->willReturn($this->db);

        return new PlannerStatisticsRefresher(
            $libraryDb,
            new SqliteRunnerFactory(),
            self::createStub(LoggerInterface::class),
            self::createStub(ResultHandler::class),
        );
    }

    /** Runs a statement to completion and frees it. See the class docblock. */
    private function drain(SqliteConnection $db, string $sql): int
    {
        $result = $db->query($sql);
        self::assertNotFalse($result);

        $rows = 0;
        while ($result->fetchArray(SQLITE3_ASSOC)) {
            $rows++;
        }
        $result->finalize();

        return $rows;
    }

    private function planFor(?SqliteConnection $db, string $sql): string
    {
        self::assertInstanceOf(SqliteConnection::class, $db);

        $result = $db->query('EXPLAIN QUERY PLAN ' . $sql);
        self::assertNotFalse($result);

        $parts = [];
        while ($row = $result->fetchArray(SQLITE3_ASSOC)) {
            $parts[] = Cast::toString($row['detail'] ?? '');
        }
        $result->finalize();

        return implode(' | ', $parts);
    }

    private function statFor(string $index): string
    {
        $db = $this->db;
        self::assertInstanceOf(SqliteConnection::class, $db);

        $stat = $db->querySingle("SELECT stat FROM sqlite_stat1 WHERE idx = '" . $index . "'");

        return is_string($stat) ? $stat : '';
    }

    private function seedDatabasesWithStaleStatistics(): void
    {
        $db = new SqliteConnection($this->dbPath);
        $db->exec('PRAGMA journal_mode=WAL;');
        $db->exec('CREATE TABLE jobs (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            status TEXT NOT NULL DEFAULT \'queued\',
            worker_pid INTEGER, worker_start_mark TEXT NOT NULL DEFAULT \'\',
            queued_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at TEXT
        )');
        $db->exec('CREATE INDEX idx_jobs_status ON jobs(status, queued_at)');

        // Distributed the way the live table is: one status holding almost every row, but
        // five distinct values. See the class docblock for why three would break this.
        $statuses = array_merge(
            array_fill(0, 990, 'completed'),
            array_fill(0, 4, 'completed_with_errors'),
            array_fill(0, 3, 'failed'),
            array_fill(0, 2, 'canceled'),
            ['starting'],
        );

        $db->exec('BEGIN');
        $insert = $db->prepare('INSERT INTO jobs (status, worker_pid, queued_at, updated_at)
            VALUES (:status, 0, \'2026-09-03 00:00:00\', \'2026-09-03 00:00:00\')');
        self::assertNotFalse($insert);
        foreach ($statuses as $status) {
            $insert->bindValue(':status', $status, SQLITE3_TEXT);
            $insert->execute();
            $insert->reset();
        }
        $insert->close();
        $db->exec('COMMIT');

        $db->exec('ANALYZE');
        $db->exec("UPDATE sqlite_stat1 SET stat = '9 9 1' WHERE idx = 'idx_jobs_status'");
        $db->close();

        $runtime = new SqliteConnection($this->runtimePath);
        $runtime->exec('PRAGMA journal_mode=WAL;');
        $runtime->exec('CREATE TABLE job_logs (id INTEGER PRIMARY KEY, job_id INTEGER, line TEXT)');
        $runtime->exec('CREATE INDEX idx_job_logs_job ON job_logs(job_id)');
        $runtime->exec('BEGIN');
        $insert = $runtime->prepare('INSERT INTO job_logs (id, job_id, line) VALUES (:id, :job, :line)');
        self::assertNotFalse($insert);
        for ($i = 1; $i <= 1000; $i++) {
            $insert->bindValue(':id', $i, SQLITE3_INTEGER);
            $insert->bindValue(':job', $i, SQLITE3_INTEGER);   // distinct, so a seek returns one row
            $insert->bindValue(':line', str_repeat('x', 200), SQLITE3_TEXT);
            $insert->execute();
            $insert->reset();
        }
        $insert->close();
        $runtime->exec('COMMIT');
        $runtime->exec('ANALYZE');
        $runtime->exec("UPDATE sqlite_stat1 SET stat = '9 9' WHERE idx = 'idx_job_logs_job'");
        $runtime->close();
    }
}
