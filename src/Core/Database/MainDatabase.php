<?php

declare(strict_types=1);

namespace App\Core\Database;

use App\Config\AppDataRoot;
use App\Config\Cli\RunOptions;
use App\Config\Config;
use App\Config\SettingsRegistry;
use App\Core\Diagnostics\SqliteMemoryReleaser;
use App\Core\Diagnostics\SqlitePageCacheReporter;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\DurationFormatter;
use App\Core\Utils\MonotonicClock;

/**
 * The shared connection to the main database, `tabularr.db` under the database directory.
 *
 * Every repository captures {@see getDb()} once, so a reopen heals the same connection object
 * in place. runtime.db is ATTACHed to it as schema `runtime` by {@see RuntimeDatabase}.
 */
class MainDatabase implements MainConnection, SqlitePageCacheReporter, SqliteMemoryReleaser, ReplaceableDatabase, RecoverableConnection, PageCacheCeiling
{
    /** The file name under the database directory when no define names another. */
    public const string DEFAULT_FILE_NAME = AppDataRoot::MAIN_DATABASE;

    /** The `--define` key that names another file, as in `tabularr.db-file=custom.db`. */
    public const string FILE_NAME_DEFINE = 'tabularr.db-file';

    /** The environment variable that names the database file's whole path, overriding both. */
    public const string PATH_ENVIRONMENT_VARIABLE = 'TABULARR_DB_PATH';

    private readonly SqliteConnection $db;
    private readonly string $dbPath;

    private readonly SqliteConnectionFactory $connectionFactory;

    /**
     * The page-cache ceiling of this connection, so a reopen matches it. It is the one it opened
     * with until {@see holdPageCacheTo()} lowers it, and 0 leaves SQLite's own default.
     */
    private int $cacheSizeKib;

    /**
     * The database incarnation this connection was opened against.
     *
     * {@see reopenIfReplaced()} compares it, and a difference means a restore swapped the file
     * and everything this object hands out points at an inode nothing else can see.
     */
    private string $openedEpoch;

    /**
     * Schemas ATTACHed to this connection, captured by {@see close()} so {@see reopen()}
     * can put them back.
     *
     * An ATTACH lives on the connection and nowhere else, so reopening loses every one of them,
     * and `runtime.db`, which carries `job_logs`, `job_files` and `events`, is always one of them
     * on a booted app. Without this a reopen trades a wedged connection for one that answers
     * `no such table: runtime.events` to everything for the life of the process.
     *
     * @var array<string, string> Schema name => file path.
     */
    private array $attachedSchemas = [];

    /** Monotonic time of the last wedge recovery, so a connection that cannot be healed does not thrash. */
    private ?float $lastWedgeRecoveryAt = null;

    private ?RuntimeDatabase $runtimeDatabase = null;

    /** True while the connection is closed because {@see reopen()} could not open the file. */
    private bool $reopenOwed = false;

    /** Registers the attachment owner after migration resolves the shared connection. */
    public function registerRuntimeDatabase(RuntimeDatabase $runtimeDatabase): void
    {
        $this->runtimeDatabase = $runtimeDatabase;
    }

    public function runtimeAttachmentFailed(): bool
    {
        return $this->reopenOwed || ($this->runtimeDatabase?->attachmentFailed($this->db) ?? false);
    }

    public function __construct(
        private readonly MonotonicClock $monotonicClock,
        Config                     $config,
        private readonly LoggerInterface            $logger,
        ?SqliteConnectionFactory   $connectionFactory = null,
        private readonly ?DatabaseEpoch     $databaseEpoch = null,
        private readonly ?SqliteRunnerFactory $sqliteRunnerFactory = null,
        private readonly ?MainDatabasePermit $permit = null,
    ) {
        // Asked before anything touches the file, so a process whose start was stopped leaves
        // it as it is. The container always supplies the permit. A direct caller, such as a
        // repository test, has none and builds its own database.
        $openFlags = $this->permit?->openFlags() ?? SQLITE3_OPEN_READWRITE | SQLITE3_OPEN_CREATE;

        // A stateless utility with no dependencies, so it is safe to default-construct when a
        // direct caller such as a repository unit test supplies none.
        $connectionFactory ??= new SqliteConnectionFactory();
        $this->connectionFactory = $connectionFactory;

        $dbPath = self::pathFor($config);
        $this->dbPath = $dbPath;

        $logger->debug('Opening database at: ' . LogText::path($dbPath), LogCategory::forClass(self::class));

        // A restore parked for this start is swapped in before the connection opens. Bootstrap
        // does it, with the backup of the outgoing database, and gives this class its permit. So
        // this is the swap for a caller that boots without Bootstrap. A swap that
        // failed logs at warning, and neither outcome is fatal by itself.
        $pending = $this->permit === null ? SqliteFileSwap::applyPending($dbPath) : null;
        if ($pending !== null) {
            $logger->log($pending->isFailure() ? LogLevel::Warning : LogLevel::Notice, $pending->getMessage());
        }

        // A file that is not there while a restore is still parked is different. A rollback
        // refused on a filesystem without hard links can leave the path free, with the outgoing
        // database under a recovery name the failure message gave. Creating a database there
        // would boot the app on an empty library over that copy, so the open goes ahead without
        // the create flag and fails the boot instead.
        if (!file_exists($dbPath)
            && (is_file(SqliteFileSwap::pendingPath($dbPath)) || is_file(SqliteFileSwap::journalPath($dbPath)))) {
            $openFlags = SQLITE3_OPEN_READWRITE;
        }

        // Writability is verified before any write is attempted, so a cross-user permission
        // problem on the file, the directory, the -wal or the -shm is caught and logged here
        // rather than surfacing later as a mid-request SQLITE_READONLY.
        $connectionFactory->probeWritable($dbPath, $logger);

        // SQLite's default cache_size is about 8 MB, far below the folder view's working set,
        // so its index is evicted between requests and every folder query re-reads it. The
        // ceiling is charged once per process that opens the library, which makes it the app's
        // largest single memory decision and therefore a setting.
        //
        // The environment outranks the setting, and only a spawning process sets it. A scan
        // enrichment lane runs indexed lookups over a changed-title scope rather than over the
        // folder view's working set, so sizing it for the whole library would triple the scan's
        // footprint for nothing.
        $cacheOverride = trim((string) getenv('SCRIPTS_LIBRARY_CACHE_MB'));
        $hasOverride = $cacheOverride !== '' && ctype_digit($cacheOverride);

        $cacheMb = $hasOverride ? (int) $cacheOverride : max(0, $config->getLibraryCacheSizeMb());
        if ($hasOverride) {
            $logger->debug('Page-cache ceiling overridden for this process: ' . $cacheMb . 'MB.', LogCategory::forClass(self::class));
        }

        $this->cacheSizeKib = $cacheMb * 1024;
        $this->openedEpoch = $databaseEpoch?->current() ?? '';

        $this->db = $connectionFactory->open(
            $dbPath,
            $logger,
            $this->cacheSizeKib,
            foreignKeys: true,
            flags: $openFlags,
        );

        // The runner factory is given the ability to un-wedge this connection, so a write that
        // fails on a stale read snapshot recovers rather than failing forever. It is registered
        // here rather than injected the other way round, because the factory is a container
        // singleton and this object owns the connection's lifecycle. Every runner built on this
        // connection is built after this line, by a repository that takes this object in its own
        // constructor.
        $this->sqliteRunnerFactory?->registerRecovery($this->db, $this, $dbPath);

        $logger->verbose('Database ready: ' . LogText::name(basename($dbPath)), LogCategory::forClass(self::class));
    }

    /**
     * The path this process opens: {@see PATH_ENVIRONMENT_VARIABLE} when set, otherwise
     * {@see fileName()} in the configured database directory. It opens nothing, so
     * {@see DatabaseStartupCheck} can inspect the file first.
     */
    public static function pathFor(Config $config): string
    {
        $overridePath = trim((string) getenv(self::PATH_ENVIRONMENT_VARIABLE));
        if ($overridePath !== '') {
            return $overridePath;
        }

        return self::configuredPathFor($config);
    }

    /**
     * {@see fileName()} in the configured database directory, the data root's own database,
     * which {@see PATH_ENVIRONMENT_VARIABLE} does not change.
     */
    public static function configuredPathFor(Config $config): string
    {
        return rtrim($config->getDbDir(), '/\\') . '/' . self::fileName($config->runOptions());
    }

    /**
     * The database file name, from the last `tabularr.db-file` define, or
     * {@see DEFAULT_FILE_NAME} when there is none or it is empty.
     */
    public static function fileName(RunOptions $runOptions): string
    {
        $fileName = '';
        foreach ($runOptions->getDefines() as $define) {
            $parts = explode('=', $define, 2);
            if (count($parts) === 2 && trim($parts[0]) === self::FILE_NAME_DEFINE) {
                $fileName = trim($parts[1]);
            }
        }

        return $fileName !== '' ? $fileName : self::DEFAULT_FILE_NAME;
    }

    /** The shared connection to the main database. */
    public function getDb(): SqliteConnection
    {
        return $this->db;
    }

    public function getDatabasePath(): string
    {
        return $this->dbPath;
    }

    /**
     * Closes the shared connection, invalidating every cached prepared statement with it.
     *
     * The cache sweep is not optional housekeeping. A `SqliteStatement` never works again once
     * its connection has been closed, not even after the connection is reopened, so a close that
     * left the caches populated would arm every repository in the process with statements that
     * throw.
     * Every call is paired with {@see reopen()}.
     *
     * The ATTACHed schemas are read off the live connection first, because that is the last
     * moment they can be. An attachment is per-connection state that leaves no trace in any file,
     * so once this returns there is nothing left to ask. {@see reopen()} consumes what is
     * captured here.
     */
    public function close(): void
    {
        // Null means the connection could not be asked, because it is already closed, which the
        // Windows restore path reaches legitimately: the handle is released before the file is
        // swapped and the boundary then calls this again. Keeping the previous capture is what
        // lets that second close and reopen still restore the attachments.
        $captured = $this->connectionFactory->attachedSchemas($this->db, $this->logger);
        if ($captured !== null) {
            $this->attachedSchemas = $captured;
        }

        $this->db->close();
        $this->sqliteRunnerFactory?->forgetCachedStatements();
    }

    /**
     * Opens the connection again, on whatever file is at the database path now.
     *
     * It reopens the same `SqliteConnection` object. A repository captures `getDb()` in its own
     * constructor and is a container singleton, so there are dozens of references to this exact
     * instance that nothing can rewrite. {@see SqliteConnection::open()} gives an already-closed
     * instance a new engine handle in place, which heals all of them at once. Assigning a new
     * connection here would fix this class and leave every repository holding the closed one
     * until the process restarts.
     *
     * It never creates the file. A database that is gone by now was there when this process
     * started, so an empty one in its place would hide the loss from the next start. The
     * connection then stays closed, every query on it throws, and the next boundary tries again.
     *
     * @return bool True when the connection is open again.
     */
    public function reopen(): bool
    {
        $this->close();
        try {
            $this->db->open($this->dbPath, SQLITE3_OPEN_READWRITE);
        } catch (\Exception $exception) {
            // Error the first time and debug at each later boundary that still finds no file.
            $message = sprintf(
                'The database at %s could not be opened again, and nothing was created in its place: %s',
                $this->dbPath,
                $exception->getMessage(),
            );
            $this->logger->log($this->reopenOwed ? LogLevel::Debug : LogLevel::Error, $message, LogCategory::forClass(self::class));
            $this->reopenOwed = true;

            return false;
        }
        $this->reopenOwed = false;
        $this->connectionFactory->configure($this->db, $this->logger, $this->cacheSizeKib, foreignKeys: true);

        // This puts back what the connection carried and the file does not.
        //
        // An ATTACH is per-connection, because nothing about it is written to any header, so a
        // reopened connection comes back with `main` alone. Measured, after a close() and an
        // open() on the same instance the previously attached schema answers `no such table:
        // runtime.events`. Everything runtime.db holds, the job logs, the job files and the event
        // stream, lives behind such an attachment on a booted app, so a reopen that skipped this
        // would swap one permanent failure for a broader one.
        $this->connectionFactory->reattachSchemas($this->db, $this->attachedSchemas, $this->logger);

        // It adopts the current incarnation, so reopenIfReplaced() does not perform this same
        // reopen again on the next request.
        $this->openedEpoch = $this->databaseEpoch?->current() ?? '';

        return true;
    }

    /**
     * Reopens a restored main database or a replaced runtime attachment and returns whether
     * either changed since this connection was opened.
     *
     * A restore swaps the file with `rename()`, which leaves the old inode to every process that
     * had it open, and {@see SqliteFileSwap} explains why that is the safe direction. It is safe
     * and stale. Without this, the worker thread that ran the restore, the other worker thread,
     * the scheduler and the watcher would all go on reading a database nobody can see,
     * indefinitely, and the app would look healthy while showing the pre-restore library.
     *
     * It reopens the same `SqliteConnection` object. A repository captures `getDb()` in its own
     * constructor and is a container singleton, so there are dozens of references to this exact
     * object that nothing can rewrite. {@see SqliteConnection::open()} gives an already-closed
     * instance a new engine handle in place, which heals every one of those references at once.
     * Assigning a new connection to `$this->db` would fix this class and leave every repository
     * on the closed one, which is what a plain `close()` does, until the process restarts.
     *
     * A prepared statement does not survive it. After the close it throws for good, whether or
     * not the connection is reopened. That is why the statement caches are swept through
     * {@see SqliteRunnerFactory::forgetCachedStatements()} while the connection is down, and why
     * nothing may hold a `SqliteStatement` across this call.
     *
     * It is called at the boundaries where a process already resets its per-unit-of-work state:
     * the top of a web request, and the top of a scheduler, watcher or worker loop iteration. It
     * is never called mid-transaction, because it closes a connection and an open transaction
     * would be rolled back under the code that opened it.
     */
    public function reopenIfReplaced(): bool
    {
        if ($this->reopenOwed) {
            return $this->reopen();
        }

        $this->endTransactionLeakedAcrossBoundary();

        $runtimeChanged = false;
        if ($this->runtimeDatabase !== null) {
            $runtime = $this->runtimeDatabase->reopenIfReplaced($this->db, $this->sqliteRunnerFactory);
            if ($runtime->isFailure()) {
                $this->logger->error($runtime->getMessage(), LogCategory::forClass(self::class));
            }
            // A failed rebuild still reports a change, and a restore is still checked below.
            $runtimeChanged = $runtime->isFailure() || $runtime->getValue() === true;
        }

        if ($this->databaseEpoch === null) {
            return $runtimeChanged;
        }

        $epoch = $this->databaseEpoch->current();
        if ($epoch === $this->openedEpoch) {
            return $runtimeChanged;
        }

        // Recorded before the work, so one bump costs one reopen. A reopen that fails is owed,
        // and each later boundary tries it once.
        $this->openedEpoch = $epoch;

        $this->logger->notice(
            'The database file was replaced by a restore; reopening '
            . LogText::name(basename($this->dbPath)) . '.',
            LogCategory::forClass(self::class),
        );

        if (!$this->reopen()) {
            return false;
        }
        $this->logger->debug('Reopened on the restored database.', LogCategory::forClass(self::class));

        return true;
    }

    /**
     * Proves that nothing is mid-transaction at the top of a unit of work, and ends a
     * transaction that outlived the code that started it.
     *
     * A transaction left open on a long-lived connection has no symptom and is permanent. In WAL
     * mode, the moment another process appends to the log the abandoned transaction's read
     * snapshot goes stale and every write attempted on this connection comes back saying the
     * database is locked, with no lock holder anywhere, `busy_timeout` powerless and a server
     * restart the only cure. A fresh NAS install produced 37 consecutive lock failures from one
     * worker while the background runner beside it wrote normally. See
     * {@see \App\Core\Database\StaleReadSnapshot}.
     *
     * Every transaction site in the app is written to end its own transaction on every path. This
     * is what measures that, at the five boundaries where a long-lived process starts a new unit
     * of work and nothing of its own is in flight.
     *
     * It costs 1.2 µs on a healthy connection, a `BEGIN` that takes no lock and is undone
     * immediately.
     *
     * It logs at error rather than warning and names the boundary, because reaching here means a
     * code path returned without committing or rolling back, which is a defect to find and fix.
     * Rolling it back is damage control rather than a substitute.
     */
    private function endTransactionLeakedAcrossBoundary(): void
    {
        if (StaleReadSnapshot::connectionIsInAutocommit($this->db, $this->logger)) {
            return;
        }

        $this->logger->error(
            'A transaction is still open at the start of a unit of work. Some path '
            . 'returned without committing or rolling back. Rolling it back: left open it '
            . 'would freeze this connection\'s read snapshot and fail every later write '
            . 'with "database is locked".',
            LogCategory::forClass(self::class),
        );

        if ($this->db->exec('ROLLBACK') === false) {
            $this->logger->error(
                'Rolling back the leaked transaction failed: ' . $this->db->lastErrorMsg(),
                LogCategory::forClass(self::class),
            );
        }
    }

    /**
     * {@inheritDoc}
     *
     * The in-process equivalent of the server restart that was previously the only cure. It
     * closes the connection, sweeping every cached statement with it, reopens the same object on
     * the same file, and puts its ATTACHed schemas back. It takes 0.14 ms to 0.30 ms, and the
     * reopened connection comes back in WAL because the mode lives in the file header.
     *
     * It refuses in two cases.
     *
     * | Case | Why it refuses |
     * |---|---|
     * | A transaction is open | A reopen rolls it back under the code that started it, which is worse than the write failure being recovered from. The caller establishes autocommit before asking, so reaching this branch means something changed underneath and refusing beats guessing. |
     * | Too soon since the last one | A connection wedged by something this cannot fix would otherwise close and reopen on every write, turning a failure into a storm. {@see SettingsRegistry::SQLITE_WEDGE_RECOVERY_MIN_INTERVAL_SECONDS} is the floor. |
     */
    public function recoverWedgedConnection(string $reason): bool
    {
        if (!StaleReadSnapshot::connectionIsInAutocommit($this->db, $this->logger)) {
            $this->logger->warning(
                'Declining to recover the wedged connection: a transaction is open on it, '
                . 'and reopening would roll it back under its owner. Reason given: ' . $reason,
                LogCategory::forClass(self::class),
            );

            return false;
        }

        $now = $this->monotonicClock->now();
        $sinceLast = $this->lastWedgeRecoveryAt === null ? 0.0 : $now - $this->lastWedgeRecoveryAt;
        if ($this->lastWedgeRecoveryAt !== null && $sinceLast < SettingsRegistry::SQLITE_WEDGE_RECOVERY_MIN_INTERVAL_SECONDS) {
            $this->logger->warning(sprintf(
                'Declining to recover the wedged connection: the last recovery was %s ago '
                . '(floor is %s). Reason given: %s',
                DurationFormatter::elapsed((int) $sinceLast),
                DurationFormatter::elapsed(SettingsRegistry::SQLITE_WEDGE_RECOVERY_MIN_INTERVAL_SECONDS),
                $reason,
            ), LogCategory::forClass(self::class));

            return false;
        }
        $this->lastWedgeRecoveryAt = $now;

        $this->logger->warning(
            'Reopening ' . LogText::name(basename($this->dbPath)) . ' in place: ' . $reason,
            LogCategory::forClass(self::class),
        );

        if (!$this->reopen()) {
            return false;
        }

        $this->logger->debug(
            'Connection reopened; cached statements dropped and attached schemas restored.',
            LogCategory::forClass(self::class),
        );

        return true;
    }

    /**
     * {@inheritDoc}
     *
     * It is read back off the live connection rather than returned from `$cacheSizeKib`,
     * because the breakdown has to show what this connection is configured with, so a PRAGMA that
     * failed at open time with no symptom shows up as the SQLite default rather than as the
     * intended value.
     *
     * A negative `cache_size` is SQLite's KiB convention, and a positive one is a count of pages,
     * which becomes bytes only once multiplied by `page_size`.
     */
    public function pageCacheCeilingBytes(): ?int
    {
        $cacheSize = $this->db->querySingle('PRAGMA cache_size');
        if (!is_int($cacheSize) && !is_string($cacheSize)) {
            return null;
        }

        $cacheSize = (int) $cacheSize;
        if ($cacheSize < 0) {
            return abs($cacheSize) * 1024;
        }
        if ($cacheSize === 0) {
            return null;
        }

        $pageSize = $this->db->querySingle('PRAGMA page_size');
        if (!is_int($pageSize) && !is_string($pageSize)) {
            return null;
        }

        return $cacheSize * (int) $pageSize;
    }

    public function pageCacheLabel(): string
    {
        return basename($this->dbPath);
    }

    /**
     * {@inheritDoc}
     *
     * `shrink_memory` is the only lever SQLite offers here, and it is all or nothing, because
     * there is no way to give back the transient part and keep the hot pages. Everything this
     * connection cached goes, so the next folder query pays the cold price measured in
     * {@see \App\Config\Config::getLibraryCacheSizeMb()}, about 0.15 s against about 0.07 s warm
     * on the 137k-file library, before the cache refills.
     *
     * That is why no web worker calls this on a timer. A person's Release Cached Memory calls it,
     * and so does the background runner once it has been idle for the idle window, because the
     * runner draws no folder view and its duties read few pages.
     */
    public function releaseCachedMemory(): bool
    {
        return $this->db->exec('PRAGMA shrink_memory') !== false;
    }

    /**
     * {@inheritDoc}
     *
     * Lowering `cache_size` makes SQLite free the cached pages above the new ceiling, and
     * `shrink_memory` then hands back what the connection holds besides, so the pages a boot read
     * do not stay behind. A ceiling of 0 is SQLite's own default of about 2 MB, which is already
     * lower than any held ceiling.
     */
    public function holdPageCacheTo(int $megabytes): bool
    {
        $kib = max(1, $megabytes) * 1024;
        if ($this->cacheSizeKib === 0 || $this->cacheSizeKib <= $kib) {
            return true;
        }
        if ($this->db->exec('PRAGMA cache_size = -' . $kib) === false) {
            $this->logger->warning('The library page cache could not be lowered to ' . $megabytes . ' MB: ' . $this->db->lastErrorMsg(), LogCategory::forClass(self::class));

            return false;
        }
        $this->cacheSizeKib = $kib;
        $this->db->exec('PRAGMA shrink_memory');
        $this->logger->debug('Library page cache held to ' . $megabytes . ' MB for this process.', LogCategory::forClass(self::class));

        return true;
    }

    /**
     * Reclaims disk space by rebuilding the database file. It blocks other connections to this
     * database for the duration.
     *
     * Only {@see \App\Tasks\System\DatabaseOptimizeSystemTask} calls it. It is never called
     * from a library add or remove, a scan, a purge or an HTTP request thread, because the
     * exclusive lock is what those moments cannot afford.
     *
     * @return Result<null>
     */
    public function vacuum(): Result
    {
        $failure = WriteAheadLog::vacuum($this->db, SqliteFreeSpace::MAIN_SCHEMA);
        if ($failure !== null) {
            return Result::databaseFailure('VACUUM failed: ' . $failure)->withCategory(LogCategory::forClass(self::class));
        }

        return Result::success('Main database optimization completed.', LogLevel::Verbose)->withCategory(LogCategory::forClass(self::class));
    }
}
