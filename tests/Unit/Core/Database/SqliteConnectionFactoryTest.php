<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database;

use App\Config\SettingsRegistry;
use App\Core\Database\NaturalCollation;
use App\Core\Database\RuntimeDatabase;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteConnectionFactory;
use App\Core\Files\PrivateDataFile;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Platform\HostPlatform;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Support\WalTransitionRefusingConnection;

/**
 * Pins the single connection authority: the busy timeout, the WAL journal mode,
 * synchronous=NORMAL, optional foreign-key / cache-size PRAGMAs, and the
 * filesystem writability probe. Runs against a real temp-file DB (WAL requires a
 * file-backed database, not :memory:).
 */
#[AllowMockObjectsWithoutExpectations]
final class SqliteConnectionFactoryTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private SqliteConnectionFactory $factory;

    /** @var LoggerInterface&\PHPUnit\Framework\MockObject\MockObject */
    private LoggerInterface $logger;

    private string $dir;
    private string $dbPath;

    /** A job_files lookup its index cannot fully seek, which the auditor always reports. */
    private const string SEEK_INCOMPLETE_SQL
        = 'SELECT id FROM "runtime"."job_files" WHERE job_id = :job_id AND media_file_id = :media_file_id';

    protected function setUp(): void
    {
        $this->factory = new SqliteConnectionFactory();
        $this->logger = $this->createMock(LoggerInterface::class);

        $base = $this->createTemporaryDirectory('sqlite_conn_factory');
        $this->dir = $base;
        $this->dbPath = $base . DIRECTORY_SEPARATOR . 'test.db';
    }

    protected function tearDown(): void
    {
        foreach (['', '-wal', '-shm'] as $suffix) {
            $f = $this->dbPath . $suffix;
            if (is_file($f)) {
                @chmod($f, 0777);
            }
        }
    }

    private function scalar(SqliteConnection $db, string $pragma): int|string|float|bool|null
    {
        $result = $db->querySingle($pragma);
        self::assertTrue(is_scalar($result) || $result === null);
        /** @var int|string|float|bool|null $result */
        return $result;
    }

    public function testOpenReturnsConfiguredConnection(): void
    {
        $db = $this->factory->open($this->dbPath, $this->logger);

        self::assertInstanceOf(SqliteConnection::class, $db);
        self::assertFileExists($this->dbPath);

        $db->close();
    }

    /**
     * The database is made the account's alone before configure() switches it to WAL, so the
     * WAL and shared-memory files SQLite then creates take its mode.
     */
    public function testOpenMakesTheDatabaseTheAccountsAloneBeforeItsWalExists(): void
    {
        $changes = [];
        $factory = new SqliteConnectionFactory(new PrivateDataFile(HostPlatform::Linux, static function (string $path, int $mode) use (&$changes): bool {
            $changes[] = [basename($path), $mode, is_file($path . '-wal')];

            return true;
        }));

        $db = $factory->open($this->dbPath, $this->logger);

        self::assertSame([['test.db', 0600, false]], $changes);
        self::assertSame('wal', strtolower((string) $this->scalar($db, 'PRAGMA journal_mode')));
        $db->close();
    }

    public function testAReattachedDatabaseIsTheAccountsAlone(): void
    {
        $changes = [];
        $factory = new SqliteConnectionFactory(new PrivateDataFile(HostPlatform::Linux, static function (string $path, int $mode) use (&$changes): bool {
            $changes[] = [basename($path), $mode];

            return true;
        }));
        $db = $factory->open($this->dbPath, $this->logger);
        $changes = [];

        $factory->reattachSchemas($db, ['sidecar' => $this->dir . DIRECTORY_SEPARATOR . 'sidecar.db'], $this->logger);

        self::assertSame([['sidecar.db', 0600]], $changes);
        $db->close();
    }

    /** A caller that refuses creation gets the existing cannot-open exception. */
    public function testOpenWithoutCreateRefusesAMissingDatabase(): void
    {
        $this->expectException(\Exception::class);
        $this->expectExceptionMessage('Unable to open database:');
        try {
            $db = $this->factory->open($this->dbPath, $this->logger, flags: SQLITE3_OPEN_READWRITE);
            $db->close();
        } finally {
            self::assertFileDoesNotExist($this->dbPath);
        }
    }

    /** A configured connection, a reopened one included, sorts digit runs by their value. */
    public function testTheNaturalCollationOrdersNumbersByValue(): void
    {
        $db = $this->factory->open($this->dbPath, $this->logger);
        self::assertTrue($db->exec(
            "CREATE TABLE names (v TEXT); INSERT INTO names VALUES ('E10.mkv'), ('e9.mkv'), ('E100.mkv'), ('E2.mkv'), ('E11.mkv')",
        ));
        $sorted = static function (SqliteConnection $db): array {
            $result = $db->query('SELECT v FROM names ORDER BY v COLLATE ' . NaturalCollation::NAME);
            self::assertNotFalse($result);
            $values = [];
            while (($row = $result->fetchArray(SQLITE3_NUM)) !== false) {
                $values[] = $row[0];
            }
            return $values;
        };

        self::assertSame(['E2.mkv', 'e9.mkv', 'E10.mkv', 'E11.mkv', 'E100.mkv'], $sorted($db));

        $db->close();
        $db->open($this->dbPath);
        $this->factory->configure($db, $this->logger);
        self::assertSame(['E2.mkv', 'e9.mkv', 'E10.mkv', 'E11.mkv', 'E100.mkv'], $sorted($db));

        $db->close();
    }

    public function testUnicodeLowerIsDeterministicAndRestoredAfterReopen(): void
    {
        $db = $this->factory->open($this->dbPath, $this->logger);
        self::assertSame('été', $db->querySingle("SELECT UNICODE_LOWER('ÉTÉ')"));
        self::assertSame('keep', $db->querySingle("SELECT UNICODE_LOWER('KEEP')"));
        self::assertSame('', $db->querySingle('SELECT UNICODE_LOWER(NULL)'));
        self::assertSame(SQLITE3_DETERMINISTIC, $db->querySingle("SELECT flags FROM pragma_function_list WHERE name = 'unicode_lower'"));
        $db->close();
        $db->open($this->dbPath);
        $this->factory->configure($db, $this->logger);
        self::assertSame('ωmega', $db->querySingle("SELECT UNICODE_LOWER('Ωmega')"));
        $db->close();
    }

    public function testUnicodeRegistrationFailureIsLogged(): void
    {
        $db = $this->createMock(SqliteConnection::class);
        $db->method('exec')->willReturn(true);
        $db->method('createCollation')->willReturn(true);
        $db->method('lastErrorMsg')->willReturn('registration refused');
        $db->expects($this->once())->method('createFunction')->with(
            'UNICODE_LOWER',
            $this->callback(static fn(callable $lower): bool => $lower('ÉTÉ') === 'été'),
            1,
            SQLITE3_DETERMINISTIC,
        )->willReturn(false);
        $this->logger->expects($this->once())->method('error')->with(
            'Registering the UNICODE_LOWER function failed: registration refused',
            'SqliteConnectionFactory',
        );
        $this->factory->configure($db, $this->logger);
    }

    public function testJournalModeIsWal(): void
    {
        $db = $this->factory->open($this->dbPath, $this->logger);

        // journal_mode reports the *active* mode; WAL only sticks on a file-backed DB.
        self::assertSame('wal', strtolower((string) $this->scalar($db, 'PRAGMA journal_mode')));

        $db->close();
    }

    public function testBusyTimeoutIsThirtySeconds(): void
    {
        $db = $this->factory->open($this->dbPath, $this->logger);

        self::assertSame(30000, SettingsRegistry::SQLITE_BUSY_TIMEOUT_MS);
        self::assertSame(30000, (int) $this->scalar($db, 'PRAGMA busy_timeout'));

        $db->close();
    }

    public function testSynchronousIsNormal(): void
    {
        $db = $this->factory->open($this->dbPath, $this->logger);

        // NORMAL == 1 in the PRAGMA synchronous integer encoding.
        self::assertSame(1, (int) $this->scalar($db, 'PRAGMA synchronous'));

        $db->close();
    }

    /**
     * A re-attached schema gets its own synchronous=NORMAL. SQLite opens an attachment at
     * FULL, and an unqualified PRAGMA sets `main` only, which is already NORMAL.
     */
    public function testReattachedSchemaIsWalAndSynchronousNormal(): void
    {
        $db = $this->factory->open($this->dbPath, $this->logger);
        $sidecar = $this->dir . DIRECTORY_SEPARATOR . 'sidecar.db';

        $this->factory->reattachSchemas($db, ['sidecar' => $sidecar], $this->logger);

        self::assertSame('wal', strtolower((string) $this->scalar($db, 'PRAGMA "sidecar".journal_mode')));
        self::assertSame(1, (int) $this->scalar($db, 'PRAGMA "sidecar".synchronous'));

        $db->close();
    }

    public function testWalJournalRetentionIsBounded(): void
    {
        $db = $this->factory->open($this->dbPath, $this->logger);

        self::assertSame(64 * 1024 * 1024, SettingsRegistry::SQLITE_WAL_JOURNAL_SIZE_LIMIT_BYTES);
        self::assertSame(
            SettingsRegistry::SQLITE_WAL_JOURNAL_SIZE_LIMIT_BYTES,
            (int) $this->scalar($db, 'PRAGMA journal_size_limit'),
        );

        $db->close();
    }

    /**
     * `ANALYZE` on a connection this factory opened must record what is actually there.
     *
     * This pins the absence of `PRAGMA analysis_limit`, which was set here for a day and
     * is normally good advice. It caps how many rows ANALYZE reads per index so
     * re-analysis stays cheap. The catch is how it fails: for an index whose leading
     * column holds a single value across the table, the bounded sample cannot see past
     * its own budget and records `limit + 1` rows-per-value. `media_files(deleted_at)` is
     * exactly that shape. Every one of the live rows is NULL. So a 400-row budget
     * described a 137K-row seek as a 401-row one and handed the planner a number that was
     * not merely stale but wrong in the direction that makes an index look attractive.
     *
     * Empty statistics and confidently wrong statistics produce the same bad plan, so
     * bounding this is not a speed/accuracy trade here. It forfeits the whole point of
     * `V60AnalyzePlannerStatistics`. Reproduced
     * at every size from 500 rows up, which is why this fixture can be small.
     */
    public function testAnalyzeRecordsTrueCardinalityForAConstantColumn(): void
    {
        $db = $this->factory->open($this->dbPath, $this->logger);

        $db->exec('CREATE TABLE live_rows (id INTEGER PRIMARY KEY, deleted_at TEXT)');
        $db->exec('CREATE INDEX idx_live_rows_deleted_at ON live_rows(deleted_at)');
        $db->exec('BEGIN');
        for ($i = 1; $i <= 2000; $i++) {
            $db->exec("INSERT INTO live_rows (id, deleted_at) VALUES ({$i}, NULL)");
        }
        $db->exec('COMMIT');
        $db->exec('ANALYZE');

        // "<rows> <rows-per-distinct-value>". Both are 2000 because deleted_at never varies.
        self::assertSame(
            '2000 2000',
            $this->scalar($db, "SELECT stat FROM sqlite_stat1 WHERE idx = 'idx_live_rows_deleted_at'"),
            'A bounded ANALYZE would claim ~401 rows per value and make a whole-table seek look selective.',
        );

        $db->close();
    }

    public function testForeignKeysOffByDefault(): void
    {
        $db = $this->factory->open($this->dbPath, $this->logger);

        self::assertSame(0, (int) $this->scalar($db, 'PRAGMA foreign_keys'));

        $db->close();
    }

    public function testForeignKeysEnabledWhenRequested(): void
    {
        $db = $this->factory->open($this->dbPath, $this->logger, 0, true);

        self::assertSame(1, (int) $this->scalar($db, 'PRAGMA foreign_keys'));

        $db->close();
    }

    public function testCacheSizeAppliedAsNegativeKib(): void
    {
        $db = $this->factory->open($this->dbPath, $this->logger, 2048);

        // SQLite stores a KiB budget as the negative of the requested value.
        self::assertSame(-2048, (int) $this->scalar($db, 'PRAGMA cache_size'));

        $db->close();
    }

    public function testCacheSizeUntouchedWhenZero(): void
    {
        // Establish the build's default cache_size from a raw connection.
        $raw = new SqliteConnection($this->dir . DIRECTORY_SEPARATOR . 'raw.db');
        $default = (int) $raw->querySingle('PRAGMA cache_size');
        $raw->close();
        @unlink($this->dir . DIRECTORY_SEPARATOR . 'raw.db');

        $db = $this->factory->open($this->dbPath, $this->logger, 0);

        // With cacheSizeKib=0 the factory must not touch the budget: it stays at default.
        self::assertSame($default, (int) $this->scalar($db, 'PRAGMA cache_size'));

        $db->close();
    }

    public function testProbeWritableTrueForWritableDirectory(): void
    {
        // The DB file may or may not exist yet; a writable dir is enough.
        self::assertTrue($this->factory->probeWritable($this->dbPath, $this->logger));
    }

    public function testProbeWritableTrueForExistingWritableFile(): void
    {
        $db = $this->factory->open($this->dbPath, $this->logger);
        $db->close();

        self::assertTrue($this->factory->probeWritable($this->dbPath, $this->logger));
    }

    public function testProbeWritableFalseWhenDirectoryMissing(): void
    {
        $missing = $this->dir . DIRECTORY_SEPARATOR . 'does_not_exist' . DIRECTORY_SEPARATOR . 'x.db';

        $this->logger->expects(self::once())->method('warning');

        self::assertFalse($this->factory->probeWritable($missing, $this->logger));
    }

    /** @return array<string, array{string}> */
    public static function readOnlyFiles(): array
    {
        return ['database' => [''], 'WAL' => ['-wal'], 'shared memory' => ['-shm']];
    }

    /** The writability probe names each read-only file and refuses the database. */
    #[DataProvider('readOnlyFiles')]
    public function testProbeRefusesAReadOnlyDatabaseOrSidecar(string $suffix): void
    {
        $path = $this->dbPath . $suffix;
        file_put_contents($path, '');
        chmod($path, 0444);
        clearstatcache(true, $path);
        $this->logger->expects(self::once())->method('warning')
            ->with(self::stringContains(': ' . basename($path) . '.'), 'SqliteConnectionFactory');

        try {
            self::assertFalse($this->factory->probeWritable($this->dbPath, $this->logger));
        } finally {
            chmod($path, 0777);
            clearstatcache(true, $path);
        }
    }

    /** @return array<string, array{string}> */
    public static function failingPragmas(): array
    {
        return [
            'synchronous' => ['synchronous'],
            'journal size' => ['journal_size_limit'],
            'foreign keys' => ['foreign_keys'],
            'cache size' => ['cache_size'],
        ];
    }

    /** Each failed configuration PRAGMA identifies its error in the log. */
    #[DataProvider('failingPragmas')]
    public function testConfigurationLogsEachPragmaFailure(string $pragma): void
    {
        $db = $this->getMockBuilder(SqliteConnection::class)
            ->setConstructorArgs([':memory:'])
            ->onlyMethods(['exec', 'lastErrorMsg'])->getMock();
        $db->method('exec')->willReturnCallback(
            static fn(string $sql): bool => !str_starts_with($sql, 'PRAGMA ' . $pragma . ' ='),
        );
        $db->method('lastErrorMsg')->willReturn('Injected pragma failure.');
        $this->logger->expects(self::once())->method('error')
            ->with('PRAGMA ' . $pragma . ' failed: Injected pragma failure.', 'SqliteConnectionFactory');

        try {
            $this->factory->configure($db, $this->logger, 2048, true);
        } finally {
            $db->close();
        }
    }

    // -- The first-boot WAL race ------------------------------------------------
    //
    // Switching a database into WAL takes a brief exclusive lock and SQLite does NOT run
    // the busy handler while taking it, so the busy timeout cannot cover this one
    // statement. On a fresh install every booting process opens the same brand-new file
    // and makes the transition at once - two FrankenPHP workers in a container hit it on
    // the first boot of a fresh data volume.

    /**
     * Put another connection in the state that makes the WAL transition fail: a write
     * transaction open on a database still in rollback-journal mode. Returned so the
     * caller can close it - the lock must outlive the call under test.
     */
    private function holdWriteLockInRollbackMode(): SqliteConnection
    {
        $holder = new SqliteConnection($this->dbPath);
        $holder->busyTimeout(1000);
        $holder->exec('BEGIN IMMEDIATE');
        $holder->exec('CREATE TABLE holder (x)');

        self::assertSame(
            'delete',
            strtolower((string) $this->scalar($holder, 'PRAGMA journal_mode')),
            'The holder must still be in rollback-journal mode, or the transition would not be contended.',
        );

        return $holder;
    }

    /**
     * The load-bearing assertion of this group.
     *
     * `SQLite3::exec()` reports failure twice - false, and a raw PHP warning - and every
     * `bin/*` entry point installs an error handler that turns an un-suppressed warning
     * into `BootError` + `exit(1)`. So before the `@` in configure(), this recoverable
     * race did not degrade a connection: it killed the task worker, the scheduler or a
     * scan outright. The web tier merely logged it, which is why it surfaced as one
     * harmless-looking "database is locked" line in a container's first-boot log.
     */
    public function testContendedWalTransitionRaisesNoPhpWarning(): void
    {
        $holder = $this->holdWriteLockInRollbackMode();

        // A faithful stand-in for bin/_cli_bootstrap.php's handler, down to the mask
        // check that IS how @-suppression reaches userland: PHP still calls the handler
        // for a suppressed diagnostic, it just zeroes error_reporting() for the duration.
        // Recording unconditionally would pass whether or not configure() suppresses.
        $captured = [];
        set_error_handler(
            static function (int $severity, string $message) use (&$captured): bool {
                if (!(error_reporting() & $severity)) {
                    return false;
                }
                // The real handler exit(1)s here, killing the worker.
                $captured[] = $severity . ': ' . $message;

                return true;
            },
        );
        $mask = error_reporting(E_ALL);

        try {
            $db = new SqliteConnection($this->dbPath);
            $this->factory->configure($db, $this->logger);
            $db->close();
        } finally {
            error_reporting($mask);
            // restore_error_handler(), NOT set_error_handler($previous): the latter PUSHES
            // another handler onto the stack instead of popping this one, and passing a
            // null $previous installs "no handler at all", which would leave PHPUnit's own
            // error handler disarmed for every test that runs after this one. Caught by the
            // suite reporting 20 fewer warnings than the baseline.
            restore_error_handler();
            $holder->exec('ROLLBACK');
            $holder->close();
        }

        self::assertSame([], $captured, 'A contended PRAGMA must not reach the CLI bootstrap error handler.');
    }

    /**
     * The suppression must not cost the diagnosis. A connection left in rollback-journal
     * mode is a real concurrency and durability regression, so it still gets an error
     * line - through the app's own logger, which is the only sanctioned channel.
     */
    public function testWalTransitionThatNeverSucceedsIsLoggedAsAnError(): void
    {
        $holder = $this->holdWriteLockInRollbackMode();

        $logged = [];
        $this->logger->method('error')->willReturnCallback(
            static function (string|array $message) use (&$logged): void {
                // configure() logs plain strings; an array here would be a change of contract.
                self::assertIsString($message);
                $logged[] = $message;
            },
        );

        $db = new SqliteConnection($this->dbPath);
        $this->factory->configure($db, $this->logger);
        $db->close();

        $holder->exec('ROLLBACK');
        $holder->close();

        $journalErrors = array_values(array_filter(
            $logged,
            static fn(string $m): bool => str_contains($m, 'journal_mode=WAL'),
        ));
        self::assertCount(1, $journalErrors, 'Everything logged: ' . implode(' | ', $logged));
        self::assertStringContainsString('is not in WAL', $journalErrors[0]);
    }

    /**
     * Losing the race is not a failure - the winner's header write puts THIS connection
     * in WAL too, which is why the outcome was always correct and nothing downstream
     * ever broke. What configure() must read is the resulting mode, not the failed
     * statement, so this case logs nothing at error level.
     */
    public function testWalTransitionLostToAnotherProcessIsNotAnError(): void
    {
        // Establish WAL on the file the way the winning process would have.
        $winner = $this->factory->open($this->dbPath, $this->logger);
        $winner->close();

        $loser = new WalTransitionRefusingConnection($this->dbPath);
        self::assertSame('wal', strtolower((string) $this->scalar($loser, 'PRAGMA journal_mode')));

        $this->logger->expects(self::never())->method('error');

        $this->factory->configure($loser, $this->logger);

        self::assertSame(
            SettingsRegistry::SQLITE_WAL_MODE_ATTEMPTS,
            $loser->walAttempts,
            'The retry budget is spent before the mode is consulted.',
        );

        $loser->close();
    }

    /**
     * The knobs exist because the busy timeout provably does not reach this statement.
     * Pinned so a future "the busy timeout already covers it" cleanup has to argue with
     * a test rather than with a comment.
     */
    public function testWalRetryBudgetIsBoundedAndIndependentOfTheBusyTimeout(): void
    {
        self::assertSame(5, SettingsRegistry::SQLITE_WAL_MODE_ATTEMPTS);
        self::assertSame(20000, SettingsRegistry::SQLITE_WAL_MODE_RETRY_DELAY_US);

        // Worst case 20+40+60+80 = 200ms - two orders of magnitude under the busy timeout,
        // because what is being waited for is one 4 KiB header write, not a busy database.
        $worstCaseUs = 0;
        for ($attempt = 1; $attempt < SettingsRegistry::SQLITE_WAL_MODE_ATTEMPTS; $attempt++) {
            $worstCaseUs += SettingsRegistry::SQLITE_WAL_MODE_RETRY_DELAY_US * $attempt;
        }
        self::assertSame(200000, $worstCaseUs);
        self::assertLessThan(SettingsRegistry::SQLITE_BUSY_TIMEOUT_MS * 1000, $worstCaseUs);
    }

    public function testOpenedConnectionAuditsAPreparedStatement(): void
    {
        [$db, $logger, $before] = $this->openAudited();

        $db->prepare(self::SEEK_INCOMPLETE_SQL);

        $warnings = array_slice($logger->messagesAt(LogLevel::Notice), $before);
        self::assertCount(1, $warnings);
        self::assertStringContainsString('seek-incomplete', $warnings[0]);
        $db->close();
    }

    public function testOpenedConnectionAuditsAQuery(): void
    {
        [$db, $logger, $before] = $this->openAudited();

        $db->query('SELECT id FROM "runtime"."job_files" WHERE job_id = 1 AND media_file_id = 2');

        $warnings = array_slice($logger->messagesAt(LogLevel::Notice), $before);
        self::assertCount(1, $warnings);
        self::assertStringContainsString('seek-incomplete', $warnings[0]);
        $db->close();
    }

    public function testOpenedConnectionAuditsEachStatementOnce(): void
    {
        [$db, $logger, $before] = $this->openAudited();

        self::assertNotFalse($db->prepare(self::SEEK_INCOMPLETE_SQL));
        self::assertNotFalse($db->prepare(self::SEEK_INCOMPLETE_SQL));

        self::assertCount(1, array_slice($logger->messagesAt(LogLevel::Notice), $before));
        $db->close();
    }

    public function testOpenedConnectionDoesNotAuditExec(): void
    {
        [$db, $logger, $before] = $this->openAudited();

        // exec() carries DDL, PRAGMAs and multi-statement text that EXPLAIN cannot analyze.
        $db->exec('SELECT raw_output FROM "runtime"."job_files"');

        self::assertSame([], array_slice($logger->messagesAt(LogLevel::Notice), $before));
        $db->close();
    }

    /**
     * A connection from open() with runtime.db attached, its logger, and the number of
     * notices attaching left in that logger, the level a blocking plan finding logs at.
     *
     * @return array{SqliteConnection, SpyLogger, int}
     */
    private function openAudited(): array
    {
        $logger = new SpyLogger();
        $db = $this->factory->open($this->dbPath, $logger);
        self::assertTrue((new RuntimeDatabase($logger, $this->dir))->ensureAttached($db)->isSuccess());

        return [$db, $logger, count($logger->messagesAt(LogLevel::Notice))];
    }
}
