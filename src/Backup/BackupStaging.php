<?php

declare(strict_types=1);

namespace App\Backup;

use App\Config\SettingsRegistry;
use App\Core\Database\Migration\SchemaMigrator;
use App\Core\Database\SqlIdentifier;
use App\Core\Database\SqliteConnection;
use App\Core\Files\PhpErrorMessage;
use App\Core\Files\PrivateDataFile;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\ByteFormatter;
use App\Core\Utils\Cast;
use App\Core\Utils\GzipFile;
use App\Core\Utils\NameMark;
use App\Library\Libraries\Location\MediaLocationMoveRepository;

/**
 * Builds a backup into a staging file beside the database and judges whether it may become it.
 *
 * {@see BackupService::restoreBackup()} and {@see Recovery\DatabaseRecovery} both restore
 * through it, so a restore from Settings, Backups and a recovery from the startup page refuse
 * the same files for the same reasons.
 */
final readonly class BackupStaging
{
    /**
     * The tables that make a SQLite file this app's. `media_files` alone is a plausible name for
     * somebody else's schema, and `app_settings` makes the pair specific to this app. Both are in
     * every version of the schema.
     */
    public const array OWN_TABLES = ['media_files', 'app_settings'];

    /**
     * The columns of tabularr.db that hold a path or a file name beyond
     * {@see MediaLocationMoveRepository::PATH_COLUMNS}, which a library move does not rewrite,
     * because they name no file under a library or name one by its name alone. A restore reads
     * them for the NUL byte too, because a path in any of them reaches the disk or a script.
     */
    public const array OTHER_PATH_COLUMNS = [
        ['media_files', 'filename'],
        ['media_file_trash_entries', 'filename'],
        ['job_path_locks', 'path'],
        ['scan_owed_folders', 'folder'],
        ['job_held_folders', 'folder'],
        ['job_held_folders', 'folder_key'],
        ['job_plan_entries', 'path_key'],
        ['job_plan_entries', 'to_folder_key'],
        ['scan_owed_work_items', 'subject_path'],
        ['media_title_folder_choices', 'folder_name'],
        ['metadataprovider_title_choices', 'not_on_provider_folder'],
        ['nfo_files', 'root_name'],
        ['nfo_entries', 'original_file_name'],
        ['nfo_titles', 'original_file_name'],
        ['script_tasks', 'file_name'],
        ['system_backups', 'backup_path'],
        ['system_backups', 'config_source_path'],
    ];

    /**
     * The JSON columns of tabularr.db that hold paths beyond
     * {@see MediaLocationMoveRepository::JSON_COLUMNS}, read for the byte as JSON writes it. The
     * settings snapshot of a backup is one, because a restore writes its libraries into the tables.
     */
    public const array OTHER_JSON_PATH_COLUMNS = [
        ['jobs', 'target_paths_json'],
        ['job_inputs', 'target_paths_json'],
        ['api_tokens', 'path_mappings_json'],
        ['notification_targets', 'path_mappings_json'],
        ['system_backups', 'config_json'],
    ];

    public function __construct(
        private LoggerInterface $logger,
        private PrivateDataFile $privateFiles = new PrivateDataFile(),
        private int $minInflateLimitBytes = SettingsRegistry::BACKUP_INFLATE_MIN_LIMIT_BYTES,
        private BackupRoom $room = new BackupRoom(),
    ) {}

    /**
     * Build the incoming database at `$stagingPath`: inflate a `.gz` archive straight
     * into it, or copy a plain `.db` backup across. An archive that inflates further than
     * any backup does is refused, because it would fill the disk the database is on.
     *
     * The backup file itself is never moved or linked. It stays a backup, because
     * restoring from it must be repeatable and a hard link would make the app's later
     * writes to the live database land in the archive too.
     *
     * @return Result<null>
     */
    public function materialiseSource(string $backupPath, string $stagingPath): Result
    {
        $isArchive = str_ends_with($backupPath, GzipFile::SUFFIX);
        // Asked before a byte is written, so a disk without room for the copy is refused before it fills.
        $noRoom = $this->noRoomRefusal($backupPath, $stagingPath, $isArchive ? GzipFile::inflatedSize($backupPath) : (int) @filesize($backupPath));
        if ($noRoom !== null) {
            return $noRoom;
        }
        if ($isArchive) {
            $limit = max($this->minInflateLimitBytes, SettingsRegistry::BACKUP_INFLATE_MAX_TIMES_ARCHIVE * (int) @filesize($backupPath));
            if (!GzipFile::decompress($backupPath, $stagingPath, maxBytes: $limit, pastLimit: $pastLimit, writeRefused: $writeRefused)) {
                if ($writeRefused) {
                    return $this->filledUpRefusal($backupPath, $stagingPath);
                }
                if ($pastLimit) {
                    return Result::invalidArgumentFailure(
                        LogText::name(basename($backupPath)) . ' was not restored, because it expands to more than '
                        . (new ByteFormatter())->format($limit) . '. A backup made by Tabularr expands to about five times '
                        . 'its size. Nothing was changed.',
                        LogLevel::Warning,
                    )->withCategory(LogCategory::forClass(self::class));
                }

                return Result::runtimeFailure(
                    LogText::name(basename($backupPath)) . ' was not restored, because it could not be unpacked. The file may be damaged or incomplete. Nothing was changed.',
                )->withCategory(LogCategory::forClass(self::class));
            }

            return Result::success('Backup expanded for restore.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        $this->privateFiles->createEmpty($stagingPath);
        if (!@copy($backupPath, $stagingPath)) {
            $reason = PhpErrorMessage::last('the system gave no reason');
            @unlink($stagingPath);
            $free = $this->room->freeBytes(dirname($stagingPath));
            if ($free !== null && $free < (int) @filesize($backupPath)) {
                return $this->filledUpRefusal($backupPath, $stagingPath);
            }

            return Result::fileSystemFailure(
                'Failed staging the backup beside the database (is there room on '
                . LogText::path(dirname($stagingPath)) . '?): ' . $reason,
            )->withCategory(LogCategory::forClass(self::class));
        }

        $this->foldInSidecarWal($backupPath, $stagingPath);

        return Result::success('Backup staged for restore.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The refusal of a restore whose copy beside the database needs more room than its disk
     * has, or null when the disk has room or does not say how much it has.
     *
     * @return Result<never>|null
     */
    private function noRoomRefusal(string $backupPath, string $stagingPath, ?int $neededBytes): ?Result
    {
        $lack = $neededBytes === null || $neededBytes < 1 ? null : $this->room->lack($neededBytes, dirname($stagingPath));
        if ($lack === null) {
            return null;
        }

        return Result::fileSystemFailure(
            LogText::name(basename($backupPath)) . ' was not restored, because the disk that holds the database is full. A restore first '
            . 'makes a copy of the backup of ' . $lack['needed'] . ' beside the database, and ' . $lack['disk'] . ' has '
            . $lack['free'] . ' free. Nothing was changed. Free up space on that disk and restore again.',
            LogLevel::Warning,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The refusal of a restore whose copy beside the database filled its disk, after the copy
     * it left was removed.
     *
     * @return Result<never>
     */
    private function filledUpRefusal(string $backupPath, string $stagingPath): Result
    {
        $free = $this->room->freeBytes(dirname($stagingPath));

        return Result::fileSystemFailure(
            LogText::name(basename($backupPath)) . ' was not restored, because the disk that holds the database filled up while the '
            . 'restore made a copy of the backup beside the database. ' . ucfirst($this->room->disk(dirname($stagingPath)))
            . ($free === null ? '' : ' has ' . (new ByteFormatter())->format($free) . ' free') . '. Nothing was changed. '
            . 'Free up space on that disk and restore again.',
            LogLevel::Warning,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The reason this staged file may not become the database, or null when it may.
     *
     * The schema gate is not enough on its own. A backup does not have to be one of ours.
     * Users copy `tabularr.db` out by hand, drop it in the backup directory and expect
     * Restore to take it, and it does, because the directory is what a backup is. See
     * {@see BackupService}. That costs every guarantee `VACUUM INTO` gives
     * for free.
     *
     * A torn copy is the first. A file copied out from under a running app can be
     * internally inconsistent in ways that surface later as a wrong answer rather than an
     * error. `PRAGMA quick_check` says so up front. It reads the whole file, which on a
     * 5.9 GB library is tens of seconds on top of a restore that already takes about a
     * minute, and that is the right trade for an operation the user performs rarely.
     *
     * A different application's database is the second. A random SQLite file reports
     * `user_version` 0, which passes the schema gate, because 0 is not newer than anything.
     * Restoring Sonarr's database over ours is one line of refusal rather than a boot into
     * SchemaMigrator against tables it has never seen.
     *
     * A database of this app from before the schema was versioned is the third. It holds this
     * app's tables and reads `user_version` 0 too, and {@see SchemaMigrator} leaves it at the
     * migration gate as too old, so it is refused here while the current database still stands.
     *
     * Both are checked on the staged copy, so what is judged is the bytes that would land,
     * including a WAL folded in by {@see materialiseSource()}. A refusal costs the staging
     * copy and nothing else, because the live database has not been touched at this point
     * and the caller releases the scratch.
     *
     * @return Result<never>|null
     */
    public function contentRefusal(string $backupPath, string $stagingPath): ?Result
    {
        $staged = null;

        try {
            $staged = new SqliteConnection($stagingPath, SQLITE3_OPEN_READONLY);
            $staged->enableExceptions(true);

            $tables = [];
            $rows = $staged->query("SELECT name FROM sqlite_master WHERE type = 'table'");
            if ($rows !== false) {
                while ($row = $rows->fetchArray(SQLITE3_ASSOC)) {
                    $tables[Cast::toString($row['name'] ?? '')] = true;
                }
                $rows->finalize();
            }

            $schemaVersion = $staged->querySingle('PRAGMA user_version');
            $integrity = $staged->querySingle('PRAGMA quick_check');
        } catch (\Throwable $e) {
            return Result::runtimeFailure(
                'The backup could not be read as a database (' . $e->getMessage()
                . '): ' . LogText::path($backupPath) . '. Nothing was changed.',
            )->withCategory(LogCategory::forClass(self::class));
        } finally {
            // A damaged backup throws before the close above, which is the case this guard
            // exists for. The handle would then outlive the call, and on Windows an open
            // handle refuses every later replace or delete of the file.
            $staged?->close();
        }

        foreach (self::OWN_TABLES as $table) {
            if (!isset($tables[$table])) {
                return Result::invalidArgumentFailure(
                    LogText::name(basename($backupPath)) . ' is a SQLite database, but not '
                    . 'one of Tabularr\'s (no "' . $table . '" table). Nothing was changed.',
                    LogLevel::Warning,
                )->withCategory(LogCategory::forClass(self::class));
            }
        }

        // A database from before the schema was versioned holds these tables and reads 0, which
        // schemaRefusal() passes as another program's file, and SchemaMigrator refuses it as too
        // old only once it is the database.
        if (Cast::toInt($schemaVersion) < 1) {
            return Result::invalidArgumentFailure(
                LogText::name(basename($backupPath)) . ' holds Tabularr\'s tables but has no schema version, as a database from before schema v'
                . SchemaMigrator::MIN_SUPPORTED_VERSION . ' does, and this version of Tabularr updates databases from schema v'
                . SchemaMigrator::MIN_SUPPORTED_VERSION . ' onward. Choose a backup taken at v'
                . SchemaMigrator::MIN_SUPPORTED_VERSION . ' or newer. Nothing was changed.',
                LogLevel::Warning,
            )->withCategory(LogCategory::forClass(self::class));
        }

        if (Cast::toString($integrity) !== 'ok') {
            return Result::invalidArgumentFailure(
                LogText::name(basename($backupPath)) . ' is damaged and was not restored ('
                . Cast::toString($integrity) . '). A copy taken while Tabularr was writing can end up like '
                . NameMark::fromStars('this; use a backup made from the *Backups* page. Nothing was changed.'),
                LogLevel::Warning,
            )->withCategory(LogCategory::forClass(self::class));
        }

        return $this->nulByteRefusal($backupPath, $stagingPath);
    }

    /**
     * Every column of tabularr.db a restore reads for a NUL byte, with whether it holds JSON, which
     * is read for the byte as JSON writes it. `app_settings` holds raw texts beside JSON, and no
     * path setting is stored there, so it is read for the escape alone.
     *
     * @return list<array{string, string, bool}>
     */
    public static function nulByteColumns(): array
    {
        $columns = [];
        foreach ([...MediaLocationMoveRepository::PATH_COLUMNS, ...self::OTHER_PATH_COLUMNS] as [$table, $column]) {
            if (!str_contains($table, '.')) {
                $columns[] = [$table, $column, false];
            }
        }
        foreach (MediaLocationMoveRepository::JSON_COLUMNS as [$table, , $column]) {
            $columns[] = [$table, $column, true];
        }
        foreach ([...self::OTHER_JSON_PATH_COLUMNS, ['app_settings', 'setting_value']] as [$table, $column]) {
            $columns[] = [$table, $column, true];
        }

        return $columns;
    }

    /**
     * The refusal of a backup that holds a path with a NUL byte, or null when it holds none.
     *
     * No file name can hold the byte, and Tabularr refuses such a path wherever it takes one in,
     * so neither database holds one and no read of a stored path checks for it, as docs/PATHS.md
     * "Names with a NUL byte" says. A restore takes in a whole database, and it cannot leave one
     * row out, because the identity chain keeps every row, so a backup that holds such a path is
     * refused whole. It is a backup written by hand, by another program, or before those checks.
     * The plain path columns of {@see nulByteColumns()} are read as bytes, and its JSON columns for
     * the byte as JSON writes it, `\u0000`. On a copy of more than 500,000 files the read of
     * `media_files.file_path` and `nfo_files.file_path`, the two largest, took about 10.5 seconds, beside the
     * tens of seconds of `quick_check`. A table or a column an older backup lacks is passed by.
     *
     * @return Result<never>|null
     */
    private function nulByteRefusal(string $backupPath, string $stagingPath): ?Result
    {
        $staged = null;
        $found = [];
        $total = 0;
        /** @var array<string, list<string>> $tableColumns */
        $tableColumns = [];

        try {
            $staged = new SqliteConnection($stagingPath, SQLITE3_OPEN_READONLY);
            $staged->enableExceptions(true);
            foreach (self::nulByteColumns() as [$table, $column, $json]) {
                $quotedTable = SqlIdentifier::quote($table);
                if (!isset($tableColumns[$table])) {
                    $tableColumns[$table] = [];
                    $info = $staged->query('PRAGMA table_info(' . $quotedTable . ')');
                    while ($info !== false && is_array($row = $info->fetchArray(SQLITE3_ASSOC))) {
                        $tableColumns[$table][] = Cast::toString($row['name'] ?? '');
                    }
                }
                if (!in_array($column, $tableColumns[$table], true)) {
                    continue;
                }
                $quotedColumn = SqlIdentifier::quote($column);
                // A JSON column holds the byte as the escape \u0000, and any other column holds the byte itself.
                $count = $json
                    ? self::countEscapedNulBytes($staged, $quotedTable, $quotedColumn)
                    : Cast::toInt($staged->querySingle('SELECT COUNT(*) FROM ' . $quotedTable . ' WHERE instr(CAST(' . $quotedColumn . " AS BLOB), x'00') > 0"));
                if ($count > 0) {
                    $found[] = number_format($count) . ' in ' . $table . '.' . $column;
                    $total += $count;
                }
            }
        } catch (\Throwable $e) {
            return Result::runtimeFailure(
                'The backup could not be read as a database (' . $e->getMessage()
                . '): ' . LogText::path($backupPath) . '. Nothing was changed.',
            )->withCategory(LogCategory::forClass(self::class));
        } finally {
            $staged?->close();
        }
        if ($found === []) {
            return null;
        }
        $last = array_pop($found);

        return Result::invalidArgumentFailure(
            LogText::name(basename($backupPath)) . ' holds ' . number_format($total) . ' paths or settings with a NUL byte, which no file name can hold: '
            . ($found === [] ? $last : implode(', ', $found) . ' and ' . $last)
            . '. It was not restored, so choose another backup. Nothing was changed.',
            LogLevel::Warning,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The rows of a JSON column whose text holds the escape of a NUL byte.
     *
     * SQL finds the rows whose text holds `\u0000` at all, which is none on a healthy database, and
     * each of those is read here, because the same six characters follow a literal backslash
     * written as `\\` too, and only {@see holdsEscapedNulByte()} tells the two apart.
     */
    private static function countEscapedNulBytes(SqliteConnection $staged, SqlIdentifier $quotedTable, SqlIdentifier $quotedColumn): int
    {
        $rows = $staged->query('SELECT ' . $quotedColumn . ' FROM ' . $quotedTable . ' WHERE instr(' . $quotedColumn . ", '\\u0000') > 0");
        $count = 0;
        while ($rows !== false && is_array($row = $rows->fetchArray(SQLITE3_NUM))) {
            if (self::holdsEscapedNulByte(Cast::toString($row[0] ?? ''))) {
                $count++;
            }
        }

        return $count;
    }

    /**
     * Whether JSON text holds the escape of a NUL byte.
     *
     * The backslash of a `\u0000` starts an escape only when an even number of backslashes stands
     * right before it, because each pair of them is one literal backslash. A path that holds a
     * backslash followed by the text u0000 is written as `\\u0000`, with one backslash before the
     * match, and holds no NUL byte.
     */
    private static function holdsEscapedNulByte(string $json): bool
    {
        $offset = 0;
        while (($at = strpos($json, '\u0000', $offset)) !== false) {
            $before = 0;
            while ($at - $before > 0 && $json[$at - $before - 1] === '\\') {
                $before++;
            }
            if ($before % 2 === 0) {
                return true;
            }
            $offset = $at + 1;
        }

        return false;
    }

    /**
     * The reason this backup may not be restored, or null when it may.
     *
     * A backup whose `PRAGMA user_version` is above `$newestSupported` was written by a newer
     * build, and SchemaMigrator walks only forward. A backup below
     * {@see SchemaMigrator::MIN_SUPPORTED_VERSION} is refused too, because the migrator
     * would refuse it after the swap. Any other older backup passes, and the migrator
     * brings it current at the next start.
     *
     * @param string $readablePath the backup as readable SQLite, which is the archive
     *                             itself when it is not compressed and otherwise the
     *                             inflated copy
     * @param int $newestSupported the newest schema the caller accepts, which is the live
     *                             database's `user_version` or this build's SCHEMA_VERSION
     * @return Result<never>|null
     */
    public function schemaRefusal(string $backupPath, string $readablePath, int $newestSupported): ?Result
    {
        $backupSchemaVersion = $this->readBackupSchemaVersion($readablePath);
        if ($backupSchemaVersion === null) {
            // Reported against the archive, not the staged copy: the staging path is an
            // implementation detail that no longer exists by the time anyone reads this.
            return Result::runtimeFailure(
                'Backup file is not a readable SQLite database: ' . LogText::path($backupPath),
            )->withCategory(LogCategory::forClass(self::class));
        }

        // A version of 0 is another program's file or a database from before the schema was
        // versioned, and contentRefusal() tells the two apart and refuses both.
        if ($backupSchemaVersion > 0 && $backupSchemaVersion < SchemaMigrator::MIN_SUPPORTED_VERSION) {
            return Result::invalidArgumentFailure(
                'The backup is at schema v' . $backupSchemaVersion . ', and this version of Tabularr updates databases from schema v'
                . SchemaMigrator::MIN_SUPPORTED_VERSION . ' onward. Choose a backup taken at v'
                . SchemaMigrator::MIN_SUPPORTED_VERSION . ' or newer.',
                LogLevel::Warning,
            )->withCategory(LogCategory::forClass(self::class));
        }

        if ($backupSchemaVersion > $newestSupported) {
            return Result::invalidArgumentFailure(
                'The backup was made by a newer version of Tabularr, at schema v' . $backupSchemaVersion
                . ', and this version reads schemas up to v' . $newestSupported . '. Update Tabularr before you restore it.',
                LogLevel::Warning,
            )->withCategory(LogCategory::forClass(self::class));
        }

        return null;
    }

    /**
     * If the backup arrived as a `.db` and a `-wal`, fold that WAL into the staged copy so
     * it is a complete single-file database.
     *
     * This is data recovery rather than the bug in disguise.
     * {@see \App\Core\Database\SqliteFileSwap} exists because a WAL applied to the wrong
     * database file truncates it back to that other database's size. This is the opposite
     * case, and the distinction is ownership. Here the WAL belongs to these bytes, sharing
     * their directory and basename and copied out with them, and checkpointing it is the only
     * way to see the rows it holds. Skipping it
     * does not leave them for later, because the swap takes only the `.db` and everything
     * committed but not checkpointed is gone.
     *
     * That shape is what a hand-made backup looks like. The app runs in WAL mode, so a user
     * who copies `tabularr.db` out of the databases directory while the app is up
     * copies a file whose most recent hours live in the sidecar next to it. A backup this
     * app writes never reaches this path, because `VACUUM INTO` emits one checkpointed
     * file.
     *
     * Every step is best effort. A WAL that cannot be copied or checkpointed leaves the
     * staged `.db` as it was, which is a valid if older database. {@see contentRefusal()}
     * then judges whatever this produced.
     */
    private function foldInSidecarWal(string $backupPath, string $stagingPath): void
    {
        $sourceWal = $backupPath . '-wal';
        if (!is_file($sourceWal) || @filesize($sourceWal) === 0) {
            return;
        }

        // SQLite derives the sidecar name from the main file's FULL name, so it has to be
        // `<staging>-wal` and nothing else for the connection below to find it.
        $stagedWal = $stagingPath . '-wal';
        $this->privateFiles->createEmpty($stagedWal);
        if (!@copy($sourceWal, $stagedWal)) {
            $this->logger->warning(
                basename($sourceWal) . ' could not be copied; restoring without the '
                . 'changes it holds.',
                LogCategory::forClass(self::class),
            );
            return;
        }

        $this->logger->verbose(
            'The backup has a write-ahead log beside it; folding it in so nothing '
            . 'committed to it is lost.',
            LogCategory::forClass(self::class),
        );

        $staged = null;

        try {
            $staged = new SqliteConnection($stagingPath);
            $staged->enableExceptions(true);
            // Leaving WAL mode checkpoints the log into the main file and removes it,
            // which is both of the things wanted here in one statement. The mode does not
            // stick, because SqliteConnectionFactory sets journal_mode=WAL on every open,
            // so the restored database is back in WAL mode once the app touches it.
            $staged->exec('PRAGMA journal_mode=DELETE');
        } catch (\Throwable $e) {
            // This is the adapter boundary. `SqliteConnection` throws here in exception mode,
            // and a failed fold is a warning rather than a failed restore.
            $this->logger->warning(
                'Could not fold in ' . basename($sourceWal) . ' (' . $e->getMessage()
                . '); restoring without the changes it holds.',
                LogCategory::forClass(self::class),
            );
        } finally {
            // A backup that cannot be opened throws before the checkpoint, and the handle
            // would otherwise outlive the call. On Windows an open handle refuses every
            // later replace or delete of the file.
            $staged?->close();
        }

        // `journal_mode=DELETE` checkpoints and removes the WAL on a clean close, but a
        // failure above can leave both sidecars behind, and one carried along beside the
        // staged file is renamed into a live database's neighborhood.
        foreach (['-wal', '-shm'] as $suffix) {
            if (is_file($stagingPath . $suffix)) {
                @unlink($stagingPath . $suffix);
            }
        }
    }

    /**
     * Read `PRAGMA user_version` from a backup file without touching the live connection.
     * It returns null when the file cannot be opened as SQLite. The `SqliteConnection`
     * constructor throws, and this read-only open is the adapter boundary where that
     * exception becomes a value.
     */
    private function readBackupSchemaVersion(string $backupPath): ?int
    {
        $backupDb = null;

        try {
            $backupDb = new SqliteConnection($backupPath, SQLITE3_OPEN_READONLY);
            // The open is lazy, and a non-SQLite file errors on first read, so the PRAGMA
            // belongs inside the same boundary and as an exception.
            $backupDb->enableExceptions(true);
            $version = $backupDb->querySingle('PRAGMA user_version');
        } catch (\Throwable $e) {
            $this->logger->warning('Could not read backup schema version: ' . $e->getMessage(), LogCategory::forClass(self::class));
            return null;
        } finally {
            // A torn backup throws on the PRAGMA, which is the case this read exists to
            // report. The handle would then outlive the call, and on Windows an open handle
            // refuses every later replace or delete of the file.
            $backupDb?->close();
        }

        return is_int($version) ? $version : null;
    }
}
