<?php

declare(strict_types=1);

namespace App\Core\Database;

use App\Config\AppDataRoot;
use App\Core\Database\Migration\MigrationLock;
use App\Core\Database\Migration\RuntimeSchemaMigrator;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;

/**
 * Manages the secondary runtime.db SQLite database, attached to the main connection as
 * schema "runtime".
 *
 * The placement rule decides what lives here: data the app produces at runtime and can lose
 * without losing user data goes in runtime.db, and user data or configuration goes in the
 * main database. `task_presets` therefore stays in the main database, where it is durable
 * and backed up.
 *
 * The single shared main connection attaches runtime.db as `runtime`. There are no
 * cross-database foreign keys, because SQLite cannot enforce them across attached files, so
 * those columns are logical references.
 *
 * A write pair spanning the two databases is not crash-atomic. `jobs` lives in the main
 * library database, `runtime.job_files` and `runtime.job_logs` live in the attached
 * runtime.db, and both are WAL. One SQLite transaction spanning two attached WAL databases
 * is atomic per file rather than across files, because on COMMIT SQLite writes each
 * database's WAL frame in turn, so a crash between those writes can leave a `jobs` row whose
 * `runtime.job_files` rows are missing, or the reverse. Any write pair that spans the main
 * and `runtime.` schemas is therefore crash-tolerant, either idempotent on re-run or covered
 * by a reconcile sweep. The two pairs today are the job create and job-file insert, healed
 * by
 * {@see \App\Tasks\Jobs\TaskJobLifecycleRepository::reconcileOrphanedActiveJobs()},
 * and markFinished with finalizeUnresolvedJobFiles, where
 * {@see \App\Tasks\Jobs\TaskJobLifecycleRepository::finalizeUnresolvedJobFiles()}
 * re-runs idempotently. A new pair gets its own reconcile path.
 *
 * {@see \App\Core\Database\Migration\SchemaMigrator} calls {@see ensureAttached()} in its
 * migrate() step, so there is one entry point for all schema work. The runtime schema is
 * {@see \App\Core\Database\Schema\RuntimeSchema}, and {@see RuntimeSchemaMigrator} walks
 * runtime.db to it through its own versioned steps.
 */
class RuntimeDatabase
{
    public const string DB_FILE_NAME = AppDataRoot::RUNTIME_DATABASE;

    public const string SCHEMA_ALIAS = 'runtime';

    private readonly string $dbDir;
    private readonly SqliteConnectionFactory $connectionFactory;

    /** @var \WeakMap<SqliteConnection, array{identity: ?array{dev: int, ino: int}, ready: bool}> */
    private readonly \WeakMap $attachments;

    /** Free space the runtime schema walks of this process added to runtime.db. */
    private int $upgradeFreedBytes = 0;

    public function __construct(
        private readonly LoggerInterface           $logger,
        string                    $dbDir,
        ?SqliteConnectionFactory  $connectionFactory = null,
    ) {
        $this->dbDir = rtrim($dbDir, '/\\');
        // A stateless dependency-free utility, default-constructed as MainDatabase does, so a
        // `new RuntimeDatabase($logger, $dir)` call site needs no collaborator.
        $this->connectionFactory = $connectionFactory ?? new SqliteConnectionFactory();
        $this->attachments = new \WeakMap();
    }

    /**
     * Where runtime.db lives, which is the path {@see ensureAttached()} attaches.
     *
     * This class owns that path, so anything that looks at the file itself, such as the
     * storage report on Settings, Database, asks here rather than re-joining a directory
     * with a copied filename.
     */
    public function getDatabasePath(): string
    {
        return $this->dbDir . '/' . self::DB_FILE_NAME;
    }

    /**
     * Attaches runtime.db to the given main connection and brings its schema current.
     *
     * It is idempotent and safe to call repeatedly, because an attached schema is detected
     * rather than attached twice and the schema work is gated by `PRAGMA runtime.user_version`.
     *
     * @return Result<null> Success or a database failure.
     */
    public function ensureAttached(SqliteConnection $main): Result
    {
        if (!isset($this->attachments[$main])) {
            $this->attachments[$main] = ['identity' => $this->fileIdentity(), 'ready' => false];
        }

        // The ATTACH runs between the two holds of the lock, because it waits out the busy
        // timeout while another connection holds runtime.db, and a lock held across that wait
        // would make the workers that start at the same time wait for it one after another,
        // so the last of several would wait several busy timeouts. Making the file and the
        // schema work stay under the lock, because two workers must not do either at once.
        $lock = new MigrationLock($this->getDatabasePath() . '.lock');
        if (!$lock->acquire()) {
            return Result::fileSystemFailure('Could not lock the runtime database attachment.');
        }
        try {
            $file = $this->ensureFile();
        } finally {
            $lock->release();
        }
        if ($file->isFailure()) {
            return $file;
        }

        $attached = $this->attachIfDetached($main);
        if ($attached->isFailure()) {
            return $attached;
        }

        $schemaLock = new MigrationLock($this->getDatabasePath() . '.lock');
        if (!$schemaLock->acquire()) {
            return Result::fileSystemFailure('Could not lock the runtime database attachment.');
        }
        try {
            return $this->prepareAttached($main);
        } finally {
            $schemaLock->release();
        }
    }

    /**
     * Makes the file, attaches it, and brings its schema current, all under the lock the
     * caller holds, which {@see reopenIfReplaced()} needs because it detached the old file.
     *
     * @return Result<null>
     */
    private function attachLocked(SqliteConnection $main): Result
    {
        $file = $this->ensureFile();
        if ($file->isFailure()) {
            return $file;
        }
        $attached = $this->attachIfDetached($main);
        if ($attached->isFailure()) {
            return $attached;
        }

        return $this->prepareAttached($main);
    }

    /**
     * Makes runtime.db and its folder when they do not exist, so the ATTACH finds a file.
     *
     * @return Result<null>
     */
    private function ensureFile(): Result
    {
        $dbPath = $this->getDatabasePath();

        // The directory for runtime.db has to exist, because an ATTACH does not create
        // one.
        $dbDir = dirname($dbPath);
        if (!is_dir($dbDir) && !mkdir($dbDir, 0755, true) && !is_dir($dbDir)) {
            return Result::fileSystemFailure(sprintf('Folder "%s" was not created', LogText::path($dbDir)));
        }

        if (!is_file($dbPath)) {
            foreach (['-wal', '-shm'] as $suffix) {
                $sidecar = $dbPath . $suffix;
                if (is_file($sidecar) && !@unlink($sidecar)) {
                    return Result::fileSystemFailure('Could not remove an orphaned runtime database sidecar: ' . $sidecar);
                }
            }
            // An ATTACH takes the open flags of its connection, and the main one does not
            // create files. SQLite reads a file of no bytes as a new database.
            if (!@touch($dbPath)) {
                return Result::fileSystemFailure('Could not create the runtime database: ' . LogText::path($dbPath));
            }
        }

        return Result::success('runtime.db exists.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Attaches runtime.db unless the connection carries it already, so a caller that reaches
     * this twice on one connection is a no-op rather than an ATTACH error.
     *
     * @return Result<null>
     */
    private function attachIfDetached(SqliteConnection $main): Result
    {
        if ($this->isAttached($main)) {
            return Result::success('runtime.db is attached.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }
        $dbPath = $this->getDatabasePath();
        // ATTACH takes an expression for the file name, so the path is bound.
        $attach = $main->prepare('ATTACH DATABASE :path AS runtime');
        if ($attach === false) {
            return Result::databaseFailure(
                'Failed to prepare the runtime.db ATTACH: ' . $main->lastErrorMsg(),
            )->withCategory(LogCategory::forClass(self::class));
        }
        $attach->bindValue(':path', $dbPath, SQLITE3_TEXT);
        // A lock held on runtime.db by another connection refuses the ATTACH as it refuses a
        // read, so the ATTACH is tried again under the same policy as a busy read, and like a
        // read it is not tried again once one try waited the whole busy timeout, because
        // three tries of production's 30 seconds kept a worker that started under a lock
        // waiting about 96 seconds.
        $attached = SqliteBusyRetry::executeStatementWithPolicy(
            $main,
            $attach,
            SqliteRetryPolicy::defaultRead(),
            function (int $attempt, int $attempts, int $delayUs, int $code, string $message): void {
                $this->logger->debug(
                    sprintf('runtime.db was locked (%s), so the ATTACH runs again in %d ms, try %d of %d.', $message, intdiv($delayUs, 1000), $attempt + 1, $attempts),
                    LogCategory::forClass(self::class),
                );
            },
        );
        if ($attached === false) {
            $code = $main->lastErrorCode();
            $message = $main->lastErrorMsg();
            $attach->close();
            // The schema is missing from the connection now, and every read of it fails with
            // "no such table". The connection adds this reason to those failures, so a lock
            // reads as a busy database and not as a generic error.
            if (SqliteBusyRetry::isBusyOrLockedError($code, $message)) {
                $main->recordAttachRefused(self::SCHEMA_ALIAS, 'runtime.db could not be attached: ' . $message);
            }
            return Result::databaseFailure(
                'Failed to ATTACH runtime.db: ' . $message,
            )->withCategory(LogCategory::forClass(self::class));
        }
        $attached->finalize();
        $attach->close();
        $this->attachments[$main] = ['identity' => $this->fileIdentity(), 'ready' => false];

        return Result::success('runtime.db attached.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Sets the attached runtime.db's PRAGMAs and brings its schema current, under the lock,
     * because the WAL switch and the schema walk must not run in two workers at once.
     *
     * @return Result<null>
     */
    private function prepareAttached(SqliteConnection $main): Result
    {
        $dbPath = $this->getDatabasePath();

        // Damage reported on the main connection may be in this file too.
        $main->recordAttached(self::SCHEMA_ALIAS, $dbPath);

        // Before the WAL switch below, so the WAL it may create takes the database's mode.
        $this->connectionFactory->restrictToOwner($dbPath);

        // Performance PRAGMAs on the attached database.
        //
        // Both statements name the runtime schema, because an unqualified PRAGMA sets main and
        // leaves the attachment at the FULL it opens with. The WAL one goes through the connection
        // authority, because it is the only PRAGMA here that can fail on a healthy install:
        // switching a brand-new database into WAL needs a brief exclusive lock, SQLite does not run
        // the busy handler while taking it, so busyTimeout() does not cover it and a first boot
        // opening runtime.db from two FrankenPHP workers has one of them lose. Losing is harmless,
        // because the winner's header write puts this connection in WAL, so the helper verifies the
        // resulting mode of the "runtime" schema rather than reporting the failed statement.
        // Passing 'runtime' matters: an unqualified read answers for main, which is already WAL,
        // and would report success whatever happened to runtime.db.
        $this->connectionFactory->applyWalJournalMode($main, $this->logger, self::SCHEMA_ALIAS);

        if ($main->exec('PRAGMA ' . SqlIdentifier::quote(self::SCHEMA_ALIAS) . '.synchronous=NORMAL') === false) {
            $this->logger->error('PRAGMA synchronous on runtime failed: ' . $main->lastErrorMsg(), LogCategory::forClass(self::class));
        }

        $migrated = (new RuntimeSchemaMigrator())->migrate($main, $this->logger);
        if ($migrated->isFailure()) {
            return $migrated;
        }
        $this->upgradeFreedBytes += $migrated->getValue();
        $staged = $this->moveStagedLibraryStatistics($main);
        if ($staged->isFailure()) {
            return $staged;
        }

        $this->removeRetiredMetadataCacheFiles($main);

        $this->attachments[$main] = ['identity' => $this->attachments[$main]['identity'], 'ready' => true];

        $this->logger->verbose('runtime.db attached and schema ensured: ' . LogText::path($dbPath), LogCategory::forClass(self::class));

        return Result::success('runtime.db attached.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * How much free space this process's runtime schema walks left inside runtime.db.
     *
     * {@see \App\Core\Database\Migration\SchemaMigrator::upgradeFreedBytes()} adds it to the
     * main file's, so a runtime-only upgrade can bring Optimize Databases forward too.
     */
    public function upgradeFreedBytes(): int
    {
        return $this->upgradeFreedBytes;
    }

    /** Whether a failed attachment prevents this connection from using runtime tables. */
    public function attachmentFailed(SqliteConnection $main): bool
    {
        return isset($this->attachments[$main]) && !$this->attachments[$main]['ready'];
    }

    /**
     * Reattaches a replaced runtime file at a boundary with no statements in flight.
     *
     * @return Result<bool>
     */
    public function reopenIfReplaced(SqliteConnection $main, ?SqliteRunnerFactory $runners = null): Result
    {
        if (!isset($this->attachments[$main])) {
            return Result::successWithBool(false, 'No runtime attachment is registered.');
        }
        $opened = $this->attachments[$main];
        $identity = $this->fileIdentity();
        if ($opened['ready'] && $identity !== null && $identity === $opened['identity']) {
            return Result::successWithBool(false, 'The runtime database is unchanged.');
        }

        $this->attachments[$main] = ['identity' => $opened['identity'], 'ready' => false];
        $lock = new MigrationLock($this->getDatabasePath() . '.lock');
        if (!$lock->acquire()) {
            return Result::fileSystemFailure('Could not lock the replacement runtime database.');
        }
        try {
            if ($opened['ready']) {
                $this->logger->warning('The runtime database was deleted or replaced; rebuilding its attachment.', LogCategory::forClass(self::class));
            }
            $runners?->forgetCachedStatements();
            if ($this->isAttached($main) && $main->exec('DETACH DATABASE runtime') === false) {
                return Result::databaseFailure('Could not detach the replaced runtime database: ' . $main->lastErrorMsg());
            }
            $main->recordDetached(self::SCHEMA_ALIAS);
            $attached = $this->attachLocked($main);
            if ($attached->isFailure()) {
                return $attached;
            }

            return Result::successWithBool(true, 'The runtime database attachment was rebuilt.');
        } finally {
            $lock->release();
        }
    }

    /**
     * Unknown file identity requires a conservative reattach rather than assumed equality.
     *
     * @return array{dev: int, ino: int}|null
     */
    protected function fileIdentity(): ?array
    {
        $path = $this->getDatabasePath();
        clearstatcache(true, $path);
        $stat = @stat($path);
        if ($stat === false || $stat['ino'] === 0) {
            return null;
        }

        return ['dev' => $stat['dev'], 'ino' => $stat['ino']];
    }

    /** Whether the connection currently carries the runtime schema. */
    private function isAttached(SqliteConnection $main): bool
    {
        $list = $main->query('PRAGMA database_list');
        if ($list === false) {
            $this->logger->error('Could not inspect database attachments: ' . $main->lastErrorMsg(), LogCategory::forClass(self::class));
            return false;
        }
        $attached = false;
        while ($row = $list->fetchArray(SQLITE3_ASSOC)) {
            if (($row['name'] ?? '') === self::SCHEMA_ALIAS) {
                $attached = true;
                break;
            }
        }
        $list->finalize();

        return $attached;
    }

    /** @return Result<null> */
    private function moveStagedLibraryStatistics(SqliteConnection $main): Result
    {
        $staging = (int) $main->querySingle(
            "SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name = 'library_statistics_staging'",
        );
        if ($staging === 0) {
            return Result::success('No staged statistics.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }
        if (!$main->exec('INSERT OR REPLACE INTO "runtime"."cache_library_statistics" (library_id, payload_json)
                SELECT library_id, payload_json FROM library_statistics_staging')) {
            return Result::databaseFailure('Could not move library statistics: ' . $main->lastErrorMsg())->withCategory(LogCategory::forClass(self::class));
        }
        if (!$main->exec('DROP TABLE library_statistics_staging')) {
            return Result::databaseFailure('Could not retire library statistics staging: ' . $main->lastErrorMsg())->withCategory(LogCategory::forClass(self::class));
        }

        return Result::success('Staged statistics moved.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /** Removes standalone metadata caches after their runtime replacement is available. */
    private function removeRetiredMetadataCacheFiles(SqliteConnection $main): void
    {
        $mkvPath = $this->dbDir . '/Cache_MKVMerge.db';
        $mkvMayBeRemoved = !is_file($mkvPath) || $this->importMkvMergeCache($main, $mkvPath);

        foreach (['Cache_Dopus.db', 'Cache_MediaInfo.db', 'Cache_MKVMerge.db'] as $fileName) {
            if ($fileName === 'Cache_MKVMerge.db' && !$mkvMayBeRemoved) {
                continue;
            }
            foreach (['', '-wal', '-shm'] as $suffix) {
                $path = $this->dbDir . '/' . $fileName . $suffix;
                if (is_file($path) && !@unlink($path)) {
                    $this->logger->warning('Could not remove retired metadata cache file: ' . LogText::path($path), LogCategory::forClass(self::class));
                }
            }
        }
    }

    /** Copies a legacy mkvmerge cache once before deleting its standalone file. */
    private function importMkvMergeCache(SqliteConnection $db, string $path): bool
    {
        $dbList = $db->query('PRAGMA database_list');
        if ($dbList === false) {
            $this->logger->warning('Could not inspect the legacy mkvmerge cache attachment: ' . $db->lastErrorMsg(), LogCategory::forClass(self::class));
            return false;
        }
        $alreadyAttached = false;
        while ($row = $dbList->fetchArray(SQLITE3_ASSOC)) {
            if (($row['name'] ?? '') === 'legacy_mkv') {
                $alreadyAttached = true;
                break;
            }
        }
        $dbList->finalize();
        // A failed detach leaves the alias occupied until a later attempt releases it.
        if ($alreadyAttached && $db->exec('DETACH DATABASE legacy_mkv') === false) {
            $this->logger->warning('Could not detach the legacy mkvmerge cache before retrying: ' . $db->lastErrorMsg(), LogCategory::forClass(self::class));
            return false;
        }

        $attach = $db->prepare('ATTACH DATABASE :path AS legacy_mkv');
        if ($attach === false) {
            $this->logger->warning('Could not prepare the legacy mkvmerge cache attach: ' . $db->lastErrorMsg(), LogCategory::forClass(self::class));
            return false;
        }
        $attach->bindValue(':path', $path, SQLITE3_TEXT);
        $attached = $attach->execute();
        if ($attached !== false) {
            $attached->finalize();
        }
        $attach->close();
        if ($attached === false) {
            $this->logger->warning('Could not attach the legacy mkvmerge cache: ' . $db->lastErrorMsg(), LogCategory::forClass(self::class));
            return false;
        }

        $copied = $db->exec('INSERT OR IGNORE INTO runtime.cache_mkvmerge_entries (path, modified, filesize, payload_json)
            SELECT path, modified, filesize, json FROM legacy_mkv.Cache_MKVMerge') !== false;
        $error = $db->lastErrorMsg();
        $detached = $db->exec('DETACH DATABASE legacy_mkv') !== false;
        if ($copied && !$detached) {
            $error = $db->lastErrorMsg();
        }
        if (!$copied || !$detached) {
            $this->logger->warning('Could not import the legacy mkvmerge cache: ' . $error, LogCategory::forClass(self::class));
        }

        return $copied && $detached;
    }

    /**
     * Reclaims disk space in the attached runtime.db by rebuilding it.
     *
     * A bare `VACUUM` on the main connection compacts the main database alone, so the
     * "runtime" schema is vacuumed explicitly. It blocks other connections for the duration,
     * so it runs from a background task rather than an HTTP request thread.
     *
     * @param SqliteConnection $main The shared main connection that has runtime.db attached.
     * @return Result<null>
     */
    public function vacuum(SqliteConnection $main): Result
    {
        $failure = WriteAheadLog::vacuum($main, self::SCHEMA_ALIAS);
        if ($failure !== null) {
            return Result::databaseFailure('VACUUM of runtime.db failed: ' . $failure)
                ->withCategory(LogCategory::forClass(self::class));
        }

        return Result::success('Runtime database optimization completed.', LogLevel::Verbose)->withCategory(LogCategory::forClass(self::class));
    }
}
