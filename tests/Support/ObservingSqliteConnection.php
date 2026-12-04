<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Core\Database\SqliteConnection;

/**
 * An {@see SqliteConnection} that lets a test look at the database file through a second
 * connection at a chosen moment mid-write. It is the only way to observe, in one process, what
 * a concurrently booting process would have seen.
 *
 * It exists for one question. While a fresh database is being built, does another connection
 * ever see tables that exist with `user_version` still 0? That state is indistinguishable from
 * a pre-versioning database, and {@see \App\Core\Database\Migration\SchemaMigrator} routes it to
 * the hard floor for a database too old to migrate, which is what a from-scratch install hits
 * when two processes boot together.
 */
final class ObservingSqliteConnection extends SqliteConnection
{
    /** Absolute path of the database this connection is open on. */
    private string $observedPath = '';

    /**
     * What a second connection saw at the observation point, or null if the trigger
     * statement never ran.
     *
     * @var array{tables: int, userVersion: int}|null
     */
    public ?array $snapshot = null;

    /** Case-insensitive prefix of the statement to observe just after. */
    private string $trigger = '';

    public function observeAfterFirst(string $statementPrefix, string $path): void
    {
        $this->trigger = strtolower($statementPrefix);
        $this->observedPath = $path;
    }

    public function exec(string $query): bool
    {
        $result = parent::exec($query);

        if ($this->snapshot === null
            && $this->trigger !== ''
            && str_starts_with(strtolower(ltrim($query)), $this->trigger)
        ) {
            $this->snapshot = $this->observeFromASecondConnection();
        }

        return $result;
    }

    /**
     * Read the file the way an unrelated process would, on its own connection and its own
     * snapshot. Under WAL that returns the last committed state, so an uncommitted half-built
     * schema is invisible here.
     *
     * @return array{tables: int, userVersion: int}
     */
    private function observeFromASecondConnection(): array
    {
        $other = new SqliteConnection($this->observedPath, SQLITE3_OPEN_READONLY);
        $other->busyTimeout(2000);

        $tables = (int) $other->querySingle(
            "SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%'",
        );
        $userVersion = (int) $other->querySingle('PRAGMA user_version');
        $other->close();

        return ['tables' => $tables, 'userVersion' => $userVersion];
    }
}
