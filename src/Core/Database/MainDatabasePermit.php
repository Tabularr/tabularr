<?php

declare(strict_types=1);

namespace App\Core\Database;

/**
 * Whether this process may open the main database, and whether it may create the file.
 *
 * {@see DatabaseStartupCheck} sets it and {@see MainDatabase} asks it, so no other code decides
 * that a missing database may be built. It refuses until a check has passed, and it refuses
 * again when a later check stops the start. Only a check that found no database to lose, or a
 * person's choice to start a new one, lets the file be created.
 */
final class MainDatabasePermit
{
    private const string NOT_CHECKED = 'The main database was not opened, because no start check has passed it yet.';

    /** Why the database may not be opened, or '' when it may. */
    private string $refusal = self::NOT_CHECKED;

    private bool $mayCreate = false;

    /** Lets the file that is there be opened, and never creates one. */
    public function allowExisting(): void
    {
        $this->refusal = '';
        $this->mayCreate = false;
    }

    /** Lets a new database be created, because there is none to lose or a person chose it. */
    public function allowNew(): void
    {
        $this->refusal = '';
        $this->mayCreate = true;
    }

    public function refuse(string $reason): void
    {
        $this->refusal = $reason;
        $this->mayCreate = false;
    }

    /**
     * The SQLite open flags this permit allows.
     *
     * It throws as {@see SqliteConnection} does on a file it cannot open, because the caller is
     * a constructor that has no connection to hand out.
     *
     * @throws \RuntimeException while the permit refuses.
     */
    public function openFlags(): int
    {
        if ($this->refusal !== '') {
            throw new \RuntimeException($this->refusal);
        }

        return $this->mayCreate ? SQLITE3_OPEN_READWRITE | SQLITE3_OPEN_CREATE : SQLITE3_OPEN_READWRITE;
    }
}
