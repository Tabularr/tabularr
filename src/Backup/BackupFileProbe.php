<?php

declare(strict_types=1);

namespace App\Backup;

use App\Config\SettingsRegistry;
use App\Core\Database\DatabaseFileInspector;
use App\Core\Database\Migration\SchemaMigrator;
use App\Core\Utils\GzipFile;

/**
 * Says whether a file in the backup directory holds this app's database.
 *
 * The directory is free text, so another program's `.db` files can lie in it, and retention
 * deletes files. A name proves nothing, because a person names a backup as they like and
 * another program may stamp its own files `backup_20260101_120000.db`. The tables inside
 * decide: {@see BackupStaging::OWN_TABLES}, which every schema this app ever had holds.
 */
readonly class BackupFileProbe
{
    /**
     * The inflated bytes of an archive read before it counts as another program's. `VACUUM INTO`
     * writes every table's schema row before any row of data, so this app's are in the first
     * few hundred kilobytes.
     */
    private const int SCHEMA_READ_BYTES = 2_097_152;

    /** The start of every name the app gives a backup, with the time stamp that ends it. */
    private const string GENERATED_NAME = '/^(?:backup|pre_restore|pre_update)_(?:.*_)?\d{8}_\d{6}/';

    /** The bytes of a SQLite database header, which hold its schema version. */
    private const int HEADER_BYTES = 100;

    /** Where the header keeps `PRAGMA user_version`, as four bytes, most significant first. */
    private const int USER_VERSION_OFFSET = 60;

    public function __construct(private DatabaseFileInspector $inspector) {}

    /** True when it is this app's, false when it is not, and null when the file cannot be read. */
    public function isOwn(string $path): ?bool
    {
        if (str_ends_with($path, GzipFile::SUFFIX)) {
            return self::streamHoldsOwnTables($path, "\x1f\x8b", gzopen(...));
        }
        $tables = $this->inspector->tableNamesWithoutTrace($path);

        // A damaged file of this app still counts, and its schema rows may be readable.
        return $tables === null
            ? self::streamHoldsOwnTables($path, "SQLite format 3\0", fopen(...))
            : array_diff(BackupStaging::OWN_TABLES, $tables) === [];
    }

    /**
     * Whether a list that only offers files keeps this one: this app's, one that cannot be judged,
     * and a damaged one that its rows or its name still give away. A file that reads whole and
     * holds other tables is another program's, whatever it is called.
     */
    public function mayBeOwn(string $path): bool
    {
        if ($this->isOwn($path) !== false) {
            return true;
        }
        $isArchive = str_ends_with($path, GzipFile::SUFFIX);
        // A false answer on an archive that inflates read its schema rows.
        $readsWhole = $isArchive
            ? @file_get_contents($path, false, null, 0, 2) === "\x1f\x8b"
            : ($this->inspector->tableNamesWithoutTrace($path) ?? []) !== [];
        if ($readsWhole) {
            return false;
        }

        return preg_match(self::GENERATED_NAME, basename($path)) === 1
            || (!$isArchive && self::streamHoldsOwnTables($path, '', fopen(...)) === true);
    }

    /**
     * Why Restore would refuse the file for its schema version, as a clause that follows
     * "because", or null when the version is one Restore takes.
     *
     * It reads the version from the database header, the four bytes at offset 60, so it costs
     * one small read even for an archive, which inflates only its first bytes. Retention asks it
     * of every backup it counts, which is why it reads no table and runs no check of the pages.
     * {@see BackupStaging::schemaRefusal()} and {@see BackupStaging::contentRefusal()} refuse the
     * same versions when a restore reads the whole file.
     */
    public function versionRefusal(string $path): ?string
    {
        $header = self::header($path);
        if ($header === null || strlen($header) < self::HEADER_BYTES || !str_starts_with($header, "SQLite format 3\0")) {
            return 'it cannot be read as a database';
        }
        /** @var array{version: int} $fields */
        $fields = unpack('Nversion', substr($header, self::USER_VERSION_OFFSET, 4));
        $version = $fields['version'];
        if ($version === 0) {
            return 'it has no schema version';
        }
        if ($version < SchemaMigrator::MIN_SUPPORTED_VERSION) {
            return 'its schema v' . $version . ' is older than the oldest schema this version of Tabularr updates, v' . SchemaMigrator::MIN_SUPPORTED_VERSION;
        }
        if ($version > SchemaMigrator::SCHEMA_VERSION) {
            return 'its schema v' . $version . ' comes from a newer version of Tabularr, and this version reads schemas up to v' . SchemaMigrator::SCHEMA_VERSION;
        }

        return null;
    }

    /**
     * The schema version the header of a database file holds, or null when the file cannot be
     * read as a database. It opens no connection, so it leaves no `-wal` or `-shm` beside the file.
     */
    public static function schemaVersion(string $path): ?int
    {
        $header = self::header($path);
        if ($header === null || strlen($header) < self::HEADER_BYTES || !str_starts_with($header, "SQLite format 3\0")) {
            return null;
        }
        /** @var array{version: int} $fields */
        $fields = unpack('Nversion', substr($header, self::USER_VERSION_OFFSET, 4));

        return $fields['version'];
    }

    /** The first {@see HEADER_BYTES} of the database a file holds, inflated when it is an archive, or null when they cannot be read. */
    private static function header(string $path): ?string
    {
        if (!str_ends_with($path, GzipFile::SUFFIX)) {
            $bytes = @file_get_contents($path, false, null, 0, self::HEADER_BYTES);

            return is_string($bytes) ? $bytes : null;
        }
        if (@file_get_contents($path, false, null, 0, 2) !== "\x1f\x8b") {
            return null;
        }
        $handle = @gzopen($path, 'rb');
        if ($handle === false) {
            return null;
        }
        $bytes = @gzread($handle, self::HEADER_BYTES);
        gzclose($handle);

        return is_string($bytes) ? $bytes : null;
    }

    /**
     * Looks for each table's `sqlite_master` row in the raw bytes. Its type, name, and table
     * name stand side by side in the record, as in `tableapp_settingsapp_settings`.
     *
     * @param \Closure(string, string): (resource|false) $open
     */
    private static function streamHoldsOwnTables(string $path, string $magic, \Closure $open): ?bool
    {
        $head = @file_get_contents($path, false, null, 0, strlen($magic));
        $size = @filesize($path);
        // A read that fails after a good open answers fewer bytes rather than false.
        if ($head === false || $size === false || strlen($head) < min($size, strlen($magic))) {
            return null;
        }
        if ($head !== $magic) {
            return false;
        }
        $handle = @$open($path, 'rb');
        if ($handle === false) {
            return null;
        }

        $missing = array_map(static fn(string $table): string => 'table' . $table . $table, BackupStaging::OWN_TABLES);
        $overlap = max(array_map(strlen(...), $missing));
        $tail = '';
        $read = 0;
        while ($missing !== [] && $read < self::SCHEMA_READ_BYTES && !feof($handle)) {
            $chunk = @fread($handle, SettingsRegistry::ARCHIVE_CHUNK_BYTES);
            if ($chunk === false || ($chunk === '' && !feof($handle))) {
                fclose($handle);

                return null;
            }
            $read += strlen($chunk);
            $window = $tail . $chunk;
            $missing = array_filter($missing, static fn(string $row): bool => !str_contains($window, $row));
            $tail = substr($window, -$overlap);
        }
        $ended = $read < self::SCHEMA_READ_BYTES;
        fclose($handle);
        if ($missing === []) {
            return true;
        }

        // An archive that ends early was cut off, so what it held past the cut is unknown.
        return $ended && $read !== self::wholeLength($path, $size) ? null : false;
    }

    /** The bytes the whole file holds once read: an archive's last four say, modulo 2^32. */
    private static function wholeLength(string $path, int $size): int
    {
        if (!str_ends_with($path, GzipFile::SUFFIX)) {
            return $size;
        }
        $trailer = (string) @file_get_contents($path, false, null, max(0, $size - 4), 4);
        /** @var array{size: int}|false $fields */
        $fields = strlen($trailer) === 4 ? unpack('Vsize', $trailer) : false;

        return $fields === false ? -1 : $fields['size'];
    }
}
