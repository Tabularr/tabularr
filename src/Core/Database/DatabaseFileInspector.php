<?php

declare(strict_types=1);

namespace App\Core\Database;

use App\Config\SettingsRegistry;
use App\Core\Logging\BootError;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Platform\HostPlatform;
use App\Core\Utils\Cast;
use App\Core\Utils\Json;

/**
 * Says whether a SQLite file can be used, before the app opens it for writing.
 *
 * It opens the file read-only, reads the header and counts the tables. That touches the first
 * page and the schema pages, so it costs about a millisecond on any size of database and never
 * creates a missing file. A damaged page elsewhere passes, and `PRAGMA quick_check` in
 * Optimize Databases is what finds it.
 *
 * A file with no tables at schema version 0 is empty, whatever its size. An open that ends
 * before the schema is built leaves one of 4096 bytes, which holds nothing to lose.
 *
 * SQLite's result codes decide the state. A busy or locked file is usable, because another
 * process holding a write lock is normal and is not damage.
 */
final readonly class DatabaseFileInspector
{
    /** SQLite's primary result codes this class tells apart. */
    private const int SQLITE_BUSY = 5;
    private const int SQLITE_LOCKED = 6;
    private const int SQLITE_CORRUPT = 11;
    private const int SQLITE_NOTADB = 26;

    /** SQLite's open flag for a `file:` name with parameters, which PHP has no constant for. */
    private const int SQLITE_OPEN_URI = 0x40;

    /**
     * @param LoggerInterface|null $logger null for a tool that reads a database before the app
     *                                     starts, such as `tools/preview-server.php`, which has no log
     */
    public function __construct(private ?LoggerInterface $logger) {}

    public function inspect(string $path): DatabaseFileInspection
    {
        return $this->inspectFile($path, leavesNoTrace: false);
    }

    /**
     * Inspects the file without leaving a `-wal` or `-shm` beside it.
     *
     * A read-only open of a database in WAL mode creates both and cannot remove them. With no
     * `-wal` and no `-journal` there, nothing has the database open and the file is the whole
     * database, so SQLite is told that it does not change. A start uses {@see inspect()}, because another process
     * of the same start may be writing.
     */
    public function inspectWithoutTrace(string $path): DatabaseFileInspection
    {
        return $this->inspectFile($path, leavesNoTrace: true);
    }

    /**
     * The names of the file's tables, or null when SQLite cannot read them. The file may be
     * another program's, so it is read as one that does not change and nothing is left beside it.
     *
     * @return list<string>|null
     */
    public function tableNamesWithoutTrace(string $path): ?array
    {
        $size = @filesize($path);
        if ($size === false || $size === 0) {
            return $size === 0 && is_file($path) ? [] : null;
        }
        try {
            $db = new SqliteConnection(self::immutableUri($path), SQLITE3_OPEN_READONLY | self::SQLITE_OPEN_URI);
        } catch (\Exception $e) {
            $this->logFailedOpen($path, $e);

            return null;
        }
        try {
            $names = $db->querySingle("SELECT COALESCE(group_concat(name, char(10)), '') FROM sqlite_master WHERE type = 'table'");
            if ($names === false) {
                return null;
            }

            return $names === '' ? [] : explode("\n", Cast::toString($names));
        } finally {
            $db->close();
        }
    }

    /**
     * The folders of the libraries in use in the database at `$path`, for the checks a start makes
     * before it opens the database, or null when there is no database to read them from or it
     * cannot be read. A database a restore has parked to swap in is not read, because an open of
     * the outgoing file can keep the swap from renaming it.
     *
     * A database with no write-ahead log beside it is closed, so it is read as a file that does not
     * change, which leaves nothing beside it. A read-only open of it would create the log and its
     * index, and a command that only looks, such as `bin/restore-backup.php --list`, writes nothing.
     * A database with a log beside it may be open in another process, so it is read with locks.
     *
     * @return list<string>|null
     */
    public static function libraryPathsOf(string $path): ?array
    {
        $size = @filesize($path);
        if ($size === false || $size === 0 || is_file(SqliteFileSwap::pendingPath($path))) {
            return null;
        }
        try {
            $db = is_file($path . '-wal')
                ? new SqliteConnection($path, SQLITE3_OPEN_READONLY)
                : new SqliteConnection(self::immutableUri($path), SQLITE3_OPEN_READONLY | self::SQLITE_OPEN_URI);
        } catch (\Exception $e) {
            BootError::log(sprintf('This start skipped checking the library paths, because %s could not be read: %s', LogText::path($path), $e->getMessage()), 'boot', 'NOTICE');

            return null;
        }
        try {
            $db->busyTimeout(SettingsRegistry::DATABASE_STARTUP_BUSY_TIMEOUT_MS);
            $encoded = @$db->querySingle(
                "SELECT json_group_array(path) FROM (
                    SELECT DISTINCT lp.path FROM library_paths lp JOIN libraries l ON l.id = lp.library_id
                     WHERE lp.deleted_at IS NULL AND l.deleted_at IS NULL AND lp.path <> '' ORDER BY lp.path)",
            );
            $paths = is_string($encoded) ? Json::decodeValue($encoded, $problem) : null;
            if (!is_array($paths)) {
                return null;
            }

            return array_values(array_filter($paths, is_string(...)));
        } finally {
            $db->close();
        }
    }

    private function inspectFile(string $path, bool $leavesNoTrace): DatabaseFileInspection
    {
        if (is_dir($path)) {
            return new DatabaseFileInspection($path, DatabaseFileState::Unopenable, 'The path is a folder, not a file');
        }

        clearstatcache(true, $path);
        if (!file_exists($path)) {
            return new DatabaseFileInspection($path, DatabaseFileState::Missing);
        }

        // A main file with no bytes is never opened. SQLite deletes a write-ahead log beside
        // one, even on a read-only open, and that log may belong to a database that was moved.
        $size = @filesize($path);
        if ($size === false) {
            return new DatabaseFileInspection($path, DatabaseFileState::Unopenable, 'The size of the file could not be read');
        }
        if ($size === 0) {
            return new DatabaseFileInspection($path, DatabaseFileState::Empty);
        }

        if (!is_readable($path)) {
            return new DatabaseFileInspection($path, DatabaseFileState::Unopenable, 'This account cannot read the file');
        }

        return $this->probe($path, $leavesNoTrace && !is_file($path . '-wal') && !is_file($path . '-journal'));
    }

    /** Opens the file read-only, reads the header and counts the tables. */
    private function probe(string $path, bool $immutable): DatabaseFileInspection
    {
        try {
            $db = $immutable
                ? new SqliteConnection(self::immutableUri($path), SQLITE3_OPEN_READONLY | self::SQLITE_OPEN_URI)
                : new SqliteConnection($path, SQLITE3_OPEN_READONLY);
        } catch (\Exception $e) {
            $this->logFailedOpen($path, $e);

            return new DatabaseFileInspection($path, DatabaseFileState::Unopenable, self::withoutPrefix($e->getMessage()));
        }

        try {
            $db->busyTimeout(SettingsRegistry::DATABASE_STARTUP_BUSY_TIMEOUT_MS);
            $read = $this->read($db);
        } finally {
            $db->close();
        }

        if (isset($read['tables'])) {
            return $read['tables'] === 0 && $read['version'] === 0
                ? new DatabaseFileInspection($path, DatabaseFileState::Empty)
                : new DatabaseFileInspection($path, DatabaseFileState::Usable, schemaVersion: $read['version']);
        }

        ['code' => $code, 'message' => $message] = $read;

        return match ($code) {
            self::SQLITE_BUSY, self::SQLITE_LOCKED => new DatabaseFileInspection($path, DatabaseFileState::Usable, $message),
            self::SQLITE_NOTADB                    => new DatabaseFileInspection($path, DatabaseFileState::NotADatabase, $message),
            self::SQLITE_CORRUPT                   => new DatabaseFileInspection($path, DatabaseFileState::Damaged, $message),
            default                                => new DatabaseFileInspection($path, DatabaseFileState::Unopenable, $message),
        };
    }

    /**
     * The schema version and the number of tables, or the primary result code and message of
     * the first read that failed.
     *
     * @return array{version: int, tables: int}|array{code: int, message: string}
     */
    private function read(SqliteConnection $db): array
    {
        $values = [];
        foreach (['PRAGMA user_version', "SELECT COUNT(*) FROM sqlite_master WHERE type = 'table'"] as $sql) {
            $value = $db->querySingle($sql);
            if ($value === false) {
                // An extended result code carries its primary code in the low byte.
                return ['code' => $db->lastErrorCode() & 0xFF, 'message' => $db->lastErrorMsg()];
            }
            $values[] = Cast::toInt($value);
        }

        return ['version' => $values[0], 'tables' => $values[1]];
    }

    /** `$path` as a SQLite URI that names a file nothing writes to. */
    private static function immutableUri(string $path): string
    {
        $path = HostPlatform::current()->isWindows() ? strtr($path, '\\', '/') : $path;
        // A drive path needs a leading slash behind the empty host, and a relative path takes no
        // host, because SQLite would read its first folder as one.
        $path = preg_match('~^[A-Za-z]:/~', $path) === 1 ? '/' . $path : $path;

        return 'file:' . (str_starts_with($path, '/') ? '//' : '')
            . implode('/', array_map(rawurlencode(...), explode('/', $path))) . '?immutable=1';
    }

    /** Says at debug that a read-only open failed, when this inspector has a log. */
    private function logFailedOpen(string $path, \Exception $e): void
    {
        if ($this->logger !== null) {
            $this->logger->debug('Read-only open of ' . LogText::path($path) . ' failed: ' . $e->getMessage(), LogCategory::forClass(self::class));
        }
    }

    /** SQLite's message without the wrapper's "Unable to open database: " prefix. */
    private static function withoutPrefix(string $message): string
    {
        $prefix = 'Unable to open database: ';

        return str_starts_with($message, $prefix) ? substr($message, strlen($prefix)) : $message;
    }
}
