<?php

declare(strict_types=1);

namespace App\Core\Database;

use App\Config\SettingsRegistry;
use App\Core\Files\DirectoryWriteProbe;
use App\Core\Files\PrivateDataFile;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Platform\HostPlatform;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\UnicodeLower;

/**
 * The one place that opens and configures a SQLite connection.
 *
 * It keeps the busy timeout, the WAL journal mode, the synchronous level and the writability
 * probe identical everywhere. A per-caller `new SqliteConnection()` with its own busyTimeout
 * and PRAGMA sequence drifts: one busy timeout of 30 s beside another of 10 s makes one
 * caller give up under lock three times sooner.
 *
 * It also makes each database file it opens or attaches, with its `-wal` and `-shm`,
 * readable by the app's account alone, through {@see PrivateDataFile}.
 */
final class SqliteConnectionFactory
{
    public function __construct(
        private readonly PrivateDataFile $privateFiles = new PrivateDataFile(),
        private readonly DirectoryWriteProbe $writeProbe = new DirectoryWriteProbe(),
    ) {}

    /**
     * Opens a connection to $dbPath and applies the standard configuration.
     *
     * @param int $cacheSizeKib Passed to PRAGMA cache_size negated, following SQLite's KiB
     *                          convention. 0 leaves the default.
     * @param bool $foreignKeys Whether to enable foreign-key enforcement.
     * @param int $flags SQLite open flags, including whether a missing file can be created.
     */
    public function open(
        string $dbPath,
        LoggerInterface $logger,
        int $cacheSizeKib = 0,
        bool $foreignKeys = false,
        int $flags = SQLITE3_OPEN_READWRITE | SQLITE3_OPEN_CREATE,
    ): SqliteConnection {
        $db = new SqliteConnection($dbPath, $flags);
        // Before configure(), so the WAL it may create takes the database's mode.
        $this->privateFiles->restrictDatabase($dbPath);
        $this->configure($db, $logger, $cacheSizeKib, $foreignKeys);
        // The plan auditor attaches after configuration, so the connection is a plain
        // pass-through while the PRAGMAs run. From here every distinct statement is
        // EXPLAINed once and a planner-refused index warns on first execution.
        $db->setAuditor(new QueryPlanAuditor($logger));

        return $db;
    }

    /**
     * Applies the busy timeout and the standard PRAGMAs to an already-open connection.
     *
     * A PRAGMA failure is logged at error level and never throws, and the degraded
     * connection is returned so the caller can decide how to proceed.
     */
    public function configure(SqliteConnection $db, LoggerInterface $logger, int $cacheSizeKib = 0, bool $foreignKeys = false): void
    {
        $db->busyTimeout(SettingsRegistry::SQLITE_BUSY_TIMEOUT_MS);

        $this->applyWalJournalMode($db, $logger, 'main');

        if ($db->exec('PRAGMA synchronous = NORMAL;') === false) {
            $logger->error('PRAGMA synchronous failed: ' . $db->lastErrorMsg(), LogCategory::forClass(self::class));
        }
        if ($db->exec('PRAGMA journal_size_limit = ' . SettingsRegistry::SQLITE_WAL_JOURNAL_SIZE_LIMIT_BYTES . ';') === false) {
            $logger->error('PRAGMA journal_size_limit failed: ' . $db->lastErrorMsg(), LogCategory::forClass(self::class));
        }
        if ($foreignKeys && $db->exec('PRAGMA foreign_keys = ON;') === false) {
            $logger->error('PRAGMA foreign_keys failed: ' . $db->lastErrorMsg(), LogCategory::forClass(self::class));
        }
        if ($cacheSizeKib !== 0 && $db->exec('PRAGMA cache_size = -' . abs($cacheSizeKib) . ';') === false) {
            $logger->error('PRAGMA cache_size failed: ' . $db->lastErrorMsg(), LogCategory::forClass(self::class));
        }
        if (!$db->createCollation(NaturalCollation::NAME, NaturalCollation::compare(...))) {
            $logger->error('Registering the ' . NaturalCollation::NAME . ' collation failed: ' . $db->lastErrorMsg(), LogCategory::forClass(self::class));
        }
        if (!$db->createFunction('UNICODE_LOWER', UnicodeLower::lower(...), 1, SQLITE3_DETERMINISTIC)) {
            $logger->error('Registering the UNICODE_LOWER function failed: ' . $db->lastErrorMsg(), LogCategory::forClass(self::class));
        }
        // No `PRAGMA analysis_limit` here. Bounding ANALYZE is SQLite's general
        // recommendation, and on this schema it produces statistics that are wrong in the
        // direction that costs a query plan.
    }

    /**
     * Puts the connection into WAL, riding out a concurrent first-boot transition.
     *
     * It is the one PRAGMA in the sequence that can fail on a healthy install, and the one
     * the busy timeout cannot help with. Switching a database into WAL takes a brief
     * exclusive lock, and SQLite does not run the busy handler while acquiring it, so a
     * contended transition returns SQLITE_BUSY in microseconds however generous
     * {@see SettingsRegistry::SQLITE_BUSY_TIMEOUT_MS} is. Retrying is the only mechanism
     * available.
     *
     * The window is a fresh install. Once any connection completes the transition the mode
     * lives in the database header, every later connection reads it on open, and
     * re-asserting it is a no-op that cannot fail. A brand-new file has no header yet, and
     * the app opens the library database from every process that boots, so on a container
     * image running two FrankenPHP workers both make the transition on the same empty file
     * at the same moment. It reproduced 193 times in 200 with two threads racing one new
     * file, and the losing side fails with "database is locked" on the first boot of a fresh
     * Docker or rootless-Podman install.
     *
     * What matters is the mode rather than who set it. Losing the race is not a failure,
     * because the winner's header write leaves this connection in WAL. An exhausted retry
     * budget therefore re-reads the effective mode and stays silent when it says "wal". An
     * error line is reserved for a connection still in rollback-journal mode, which is a
     * durability and concurrency regression.
     *
     * $verifySchema has no default. The SET is unqualified, because that form covers main
     * and every attached database, present and future, which is what
     * {@see \App\Core\Database\RuntimeDatabase} relies on to put the ATTACHed runtime.db into
     * WAL. The read back is per-schema, and an unqualified read answers for `main` alone.
     * With main already in WAL and a rival holding a rollback-mode write on a brand-new
     * runtime.db, the unqualified SET fails, `PRAGMA journal_mode` answers "wal" for main,
     * and `PRAGMA runtime.journal_mode` answers "delete", so a caller verifying with the
     * unqualified read would report success on the failure this check exists to catch. The
     * method is public for that caller, because this class is the app's connection authority
     * and RuntimeDatabase configures an ATTACHed schema on a connection it did not open.
     *
     * @param string $verifySchema The attached-schema name whose journal mode decides the
     *                             outcome: 'main' for a plain connection, 'runtime' for the
     *                             ATTACHed runtime.db. It is an internal identifier and never
     *                             user input, quoted into a PRAGMA rather than bound.
     */
    public function applyWalJournalMode(SqliteConnection $db, LoggerInterface $logger, string $verifySchema): void
    {
        for ($attempt = 1; $attempt <= SettingsRegistry::SQLITE_WAL_MODE_ATTEMPTS; $attempt++) {
            if ($db->exec('PRAGMA journal_mode=WAL;') !== false) {
                if ($attempt > 1) {
                    $logger->debug(sprintf(
                        'journal_mode=WAL (%s) succeeded on attempt %d — another '
                        . 'process was making the same first-boot transition.',
                        $verifySchema,
                        $attempt,
                    ), LogCategory::forClass(self::class));
                }

                return;
            }

            $errorCode = $db->lastErrorCode();
            $errorMessage = $db->lastErrorMsg();
            $lastAttempt = $attempt >= SettingsRegistry::SQLITE_WAL_MODE_ATTEMPTS;

            if (!SqliteBusyRetry::isBusyOrLockedError($errorCode, $errorMessage) || $lastAttempt) {
                if ($this->activeJournalMode($db, $verifySchema) === 'wal') {
                    $logger->debug(sprintf(
                        'Another process won the first-boot journal_mode=WAL '
                        . 'transition; %s is in WAL through the header it wrote.',
                        $verifySchema,
                    ), LogCategory::forClass(self::class));

                    return;
                }

                $logger->error(sprintf(
                    'PRAGMA journal_mode=WAL failed after %s and %s '
                    . 'is not in WAL: %s',
                    CountFormatter::withNoun($attempt, 'attempt', 'attempts'),
                    $verifySchema,
                    $errorMessage,
                ), LogCategory::forClass(self::class));

                return;
            }

            usleep(SettingsRegistry::SQLITE_WAL_MODE_RETRY_DELAY_US * $attempt);
        }
    }

    /**
     * Every database ATTACHed to this connection, as schema name to file path.
     *
     * An ATTACH is per connection rather than per file. Nothing about it is recorded in the
     * database header, so a connection that closes and reopens comes back with `main` alone.
     * After a `close()` and `open()` on the same instance, a query against the previously
     * attached schema answers `no such table: runtime.events` for the life of the process.
     * Code that reopens a connection owes it the attachments it had, and this method and
     * {@see reattachSchemas()} are the pair that makes that possible.
     *
     * `main` and `temp` are excluded because neither is an ATTACH. `main` is the file the
     * connection was opened on, and SQLite creates `temp` on demand.
     *
     * It returns null rather than an empty array when the connection could not be asked at
     * all, because an already-closed one throws rather than answering. The two answers call
     * for opposite decisions about a previously captured list.
     *
     * @return array<string, string>|null Schema name => file path in attach order, or null
     *                                    when the connection could not be asked.
     */
    public function attachedSchemas(SqliteConnection $db, LoggerInterface $logger): ?array
    {
        $schemas = [];
        try {
            $list = $db->query('PRAGMA database_list');
        } catch (\Throwable $throwable) {
            $logger->debug(
                'Could not read the attached schemas — the connection is not usable: '
                . $throwable->getMessage(),
                LogCategory::forClass(self::class),
            );

            return null;
        }
        if ($list === false) {
            return $schemas;
        }

        while ($row = $list->fetchArray(SQLITE3_ASSOC)) {
            $name = is_scalar($row['name'] ?? null) ? (string) $row['name'] : '';
            $file = is_scalar($row['file'] ?? null) ? (string) $row['file'] : '';
            if ($name === 'main' || $name === 'temp' || $name === '' || $file === '') {
                continue;
            }
            $schemas[$name] = $file;
        }
        $list->finalize();

        return $schemas;
    }

    /**
     * Re-ATTACHes the schemas captured by {@see attachedSchemas()} onto a reopened
     * connection, and restores the per-connection PRAGMAs each one needs.
     *
     * `journal_mode` and `synchronous` are per-connection settings for an attached database
     * as they are for `main`, so an attachment restored without them is back but writing
     * under different durability and concurrency rules than the connection had a moment
     * earlier. That difference shows up as a performance change rather than an error.
     *
     * A failure is logged and skipped rather than thrown, because a reopen is already a
     * recovery step and losing one attachment is not a reason to lose the connection.
     *
     * @param array<string, string> $schemas Schema name => file path, from {@see attachedSchemas()}.
     */
    public function reattachSchemas(SqliteConnection $db, array $schemas, LoggerInterface $logger): void
    {
        foreach ($schemas as $name => $path) {
            // ATTACH takes an expression for the file name, so the path is bound and only
            // the schema name, which is an identifier, is interpolated.
            $attach = $db->prepare('ATTACH DATABASE :path AS ' . SqlIdentifier::quote($name));
            if ($attach !== false) {
                $attach->bindValue(':path', $path, SQLITE3_TEXT);
            }
            if ($attach === false || $attach->execute() === false) {
                $logger->error(sprintf(
                    'Failed to re-ATTACH "%s" (%s) after reopening the connection: %s',
                    LogText::name($name),
                    LogText::path($path),
                    $db->lastErrorMsg(),
                ), LogCategory::forClass(self::class));
                continue;
            }

            $this->restrictToOwner($path);
            $this->applyWalJournalMode($db, $logger, $name);
            // Qualified, because an unqualified PRAGMA sets `main` and leaves the attachment at
            // the FULL it opens with.
            if ($db->exec('PRAGMA ' . SqlIdentifier::quote($name) . '.synchronous=NORMAL') === false) {
                $logger->error(sprintf(
                    'PRAGMA synchronous on re-attached "%s" failed: %s',
                    LogText::name($name),
                    $db->lastErrorMsg(),
                ), LogCategory::forClass(self::class));
            }
        }
    }

    /** Makes an attached database and its `-wal` and `-shm` readable by the app's account alone. */
    public function restrictToOwner(string $dbPath): void
    {
        $this->privateFiles->restrictDatabase($dbPath);
    }

    /**
     * The journal mode $schema is operating in, lower-cased, or `''` when it cannot be read.
     *
     * It is a plain read that takes no lock and cannot fail the way setting the mode can. It
     * is qualified, and {@see applyWalJournalMode()} says what an unqualified read answers
     * when an attached database is the one at issue.
     */
    private function activeJournalMode(SqliteConnection $db, string $schema): string
    {
        $mode = $db->querySingle('PRAGMA ' . SqlIdentifier::quote($schema) . '.journal_mode');

        return is_string($mode) ? strtolower($mode) : '';
    }

    /**
     * A writability probe that changes no database file.
     *
     * A folder is_writable() refuses is asked again by a write of {@see DirectoryWriteProbe},
     * because is_writable() answers no for a folder on a Windows share that takes writes.
     *
     * It checks the filesystem permissions that govern a WAL write: the process must be able
     * to write the database file, its containing directory, so it can create and checkpoint
     * the -wal and -shm sidecars, and any existing sidecar. A `CREATE TEMP TABLE` write would
     * land in the per-connection temp database rather than the main file or its WAL, so it
     * cannot detect a read-only main database. This catches the cross-user ownership problem
     * where the files belong to the web-server user and a CLI user cannot write them.
     *
     * @return bool True when the connection can be expected to write successfully.
     */
    public function probeWritable(string $dbPath, LoggerInterface $logger): bool
    {
        $problems = [];

        $dir = dirname($dbPath);
        if (!is_dir($dir) || (!is_writable($dir) && !$this->writeProbe->probe($dir)->isWritable())) {
            $problems[] = 'directory ' . $dir;
        }
        foreach (['', '-wal', '-shm'] as $suffix) {
            if (is_file($dbPath . $suffix) && $this->refusesWrites($dbPath . $suffix)) {
                $problems[] = basename($dbPath . $suffix);
            }
        }

        if ($problems === []) {
            return true;
        }

        $uid = function_exists('posix_geteuid') ? (string) posix_geteuid() : 'n/a';
        $logger->warning(sprintf(
            '%s is not writable by this process (euid=%s): %s. In WAL mode the DB file, '
            . 'its folder, and the -wal/-shm sidecars must all be writable. Check cross-user file ownership.',
            LogText::name(basename($dbPath)),
            $uid,
            implode(', ', $problems),
        ), LogCategory::forClass(self::class));

        return false;
    }

    /**
     * Whether a database file refuses writes.
     *
     * is_writable() answers no for a file on a Windows share that takes writes, so on Windows a
     * no is checked by opening the file for writing. Elsewhere its answer stands, because the
     * kernel gives it for the mount, and closing a handle there drops this process's SQLite locks.
     */
    private function refusesWrites(string $path): bool
    {
        if (is_writable($path)) {
            return false;
        }

        return !HostPlatform::current()->isWindows() || !$this->writeProbe->opensForWriting($path);
    }
}
