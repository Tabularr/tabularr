<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteStatement;

/** Runs SQLite normally until one selected migration statement fails. */
final class MigrationFailureConnection extends SqliteConnection
{
    private ?string $operation = null;
    private string $needle = '';

    /** Arms one failure without interfering with fixture construction or rollback. */
    public function failNext(string $operation, string $needle): void
    {
        $this->operation = $operation;
        $this->needle = $needle;
    }

    public function exec(string $query): bool
    {
        if ($this->matches('exec', $query)) {
            return parent::exec('SELECT * FROM migration_failure_probe');
        }

        return parent::exec($query);
    }

    public function prepare(string $query): SqliteStatement|false
    {
        if ($this->matches('prepare', $query)) {
            return parent::prepare('SELECT * FROM migration_failure_probe');
        }

        return parent::prepare($query);
    }

    /** Consumes the failure once so cleanup uses the real engine. */
    private function matches(string $operation, string $query): bool
    {
        if ($this->operation !== $operation || !str_contains($query, $this->needle)) {
            return false;
        }
        $this->operation = null;

        return true;
    }
}
