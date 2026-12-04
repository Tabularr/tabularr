<?php

declare(strict_types=1);

namespace App\Core\Database;

/**
 * The `NATSORT` collation, which orders text the way `strnatcasecmp()` does: a run of digits
 * compares by its value, so "Episode 9" sorts before "Episode 10", and case is ignored.
 *
 * Every connection {@see SqliteConnectionFactory::configure()} opens registers it. It lives
 * only in query text and never in a schema object, because an index or view naming it would
 * be unreadable to Python's `sqlite3`, the sqlite3 shell and `PRAGMA integrity_check`. Each
 * comparison is a PHP call, so a statement that sorts by it reads and sorts every matching
 * row rather than streaming a sort index.
 */
final class NaturalCollation
{
    /** `NATURAL` is a SQLite keyword, so the collation needs another name. */
    public const string NAME = 'NATSORT';

    public static function compare(string $left, string $right): int
    {
        return strnatcasecmp($left, $right);
    }
}
