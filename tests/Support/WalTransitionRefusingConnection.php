<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Core\Database\SqliteConnection;

/**
 * An {@see SqliteConnection} whose `PRAGMA journal_mode=WAL` always reports SQLITE_BUSY, while
 * the database underneath it is already in WAL.
 *
 * That pair of facts is what the loser of a first-boot WAL race sees, and the one shape a real
 * database cannot be held in on demand. The race is won in microseconds, so the losing
 * connection's own `exec()` starts succeeding again the moment the winner's header write lands.
 * Faking the refusal is the only way to assert deterministically that
 * {@see \App\Core\Database\SqliteConnectionFactory::configure()} reads the resulting mode rather
 * than the failed statement, and stays quiet when the mode is right.
 */
final class WalTransitionRefusingConnection extends SqliteConnection
{
    /** How many times the WAL transition was attempted. */
    public int $walAttempts = 0;

    public function exec(string $query): bool
    {
        if (stripos($query, 'journal_mode') !== false) {
            $this->walAttempts++;

            return false;
        }

        return parent::exec($query);
    }

    public function lastErrorCode(): int
    {
        // SQLITE_BUSY, the code the real losing connection reports.
        return 5;
    }

    public function lastErrorMsg(): string
    {
        return 'database is locked';
    }
}
