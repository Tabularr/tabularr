<?php

declare(strict_types=1);

namespace App\Core\Database;

/**
 * How many bytes a SQLite database holds that hold nothing.
 *
 * SQLite never shortens a file on its own. A dropped or rebuilt table's pages go on the
 * freelist, later writes reuse them, and only `VACUUM` hands them back to the filesystem.
 * `auto_vacuum` is 0 on both of this app's databases, which is what makes that true, and
 * switching it would need a full `VACUUM` anyway.
 *
 * That is why a rebuilding migration makes the file grow. V72 moved a 2,250-byte column out
 * of `mediainfo_video_tracks` and repacked the table, and the reference library's file went from
 * 5.86 GB to 7.43 GB with 355,604 free pages, 1.46 GB, inside it. Nothing leaked. A user
 * reading `filesize()` alone cannot tell that from a leak, so Settings, Database reports
 * this figure beside the size and Optimize Databases returns it.
 *
 * The figure is `freelist_count * page_size` on a connection the caller already holds. Both
 * pragmas are header reads that scan no page, so this costs nothing worth measuring and
 * never opens the file a second time.
 */
final class SqliteFreeSpace
{
    /** The main database of a connection, which is the schema every caller starts from. */
    public const string MAIN_SCHEMA = 'main';

    /**
     * The schemas that may be asked about.
     *
     * A PRAGMA's schema prefix is an identifier rather than a value, so it cannot be bound
     * and arrives in the statement text. This app attaches exactly one sibling, so an
     * allowlist is the whole answer and there is no escaping rule to get wrong.
     */
    private const array SCHEMAS = [self::MAIN_SCHEMA, RuntimeDatabase::SCHEMA_ALIAS];

    /**
     * Free pages in the schema, or null when the connection could not answer.
     *
     * Null covers an unknown schema name and a sibling that is not attached to this
     * connection, which is a legitimate state rather than an error. The migrator attaches
     * `runtime`, so a process that has not booted that far holds `main` and nothing else.
     */
    public static function pages(SqliteConnection $db, string $schema = self::MAIN_SCHEMA): ?int
    {
        if (!in_array($schema, self::SCHEMAS, true)) {
            return null;
        }

        $free = self::pragma($db, $schema, 'freelist_count');

        return $free === null ? null : max(0, $free);
    }

    /**
     * Free pages in the schema as bytes, or null when the connection could not answer.
     *
     * The page size is read per schema rather than assumed, because an attached database
     * carries its own and a file created elsewhere, such as a restored backup, need not
     * match the one beside it.
     */
    public static function bytes(SqliteConnection $db, string $schema = self::MAIN_SCHEMA): ?int
    {
        $pages = self::pages($db, $schema);
        if ($pages === null) {
            return null;
        }

        $pageSize = self::pragma($db, $schema, 'page_size');
        if ($pageSize === null || $pageSize <= 0) {
            return null;
        }

        return $pages * $pageSize;
    }

    /** The size of the schema's file in bytes, its free pages included, or null when the connection could not answer. */
    public static function fileBytes(SqliteConnection $db, string $schema = self::MAIN_SCHEMA): ?int
    {
        if (!in_array($schema, self::SCHEMAS, true)) {
            return null;
        }
        $pages = self::pragma($db, $schema, 'page_count');
        $pageSize = self::pragma($db, $schema, 'page_size');

        return $pages === null || $pageSize === null || $pageSize <= 0 ? null : max(0, $pages) * $pageSize;
    }

    /**
     * One integer PRAGMA, or null when it answered anything else.
     *
     * These connections run without `enableExceptions`, so a pragma against a schema that
     * is not there returns false, and the caller decides what a missing measurement means.
     */
    private static function pragma(SqliteConnection $db, string $schema, string $name): ?int
    {
        $value = $db->querySingle(
            'PRAGMA ' . SqlIdentifier::quote($schema) . '.' . SqlIdentifier::quote($name),
        );
        if (!is_int($value) && !is_string($value)) {
            return null;
        }

        return (int) $value;
    }
}
