<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteStatement;

/** Makes SQLite refuse a selected statement without changing earlier writes. */
final class StatementRefusingSqliteConnection extends SqliteConnection
{
    private string $prefix = '';
    private int $remaining = 0;
    private string $readOnlyAfter = '';
    private bool $owedReadOnly = false;

    /** Selects the statement occurrence whose preparation fails. */
    public function refuseStatement(string $prefix, int $occurrence = 1): void
    {
        $this->prefix = $prefix;
        $this->remaining = $occurrence;
    }

    /** Makes later writes read-only after the selected write completes. */
    public function refuseWritesAfter(string $prefix): void
    {
        $this->readOnlyAfter = $prefix;
    }

    /** Makes the database read-only after the selected statement reports its count. */
    public function changes(): int
    {
        $changed = parent::changes();
        if ($this->owedReadOnly) {
            $this->owedReadOnly = false;
            parent::exec('PRAGMA query_only = ON');
        }

        return $changed;
    }

    /** Refuses the selected preparation through a missing-table error. */
    public function prepare(string $query): SqliteStatement|false
    {
        $normalized = preg_replace('/\s+/', ' ', trim($query));
        if ($this->readOnlyAfter !== '' && is_string($normalized) && str_starts_with($normalized, $this->readOnlyAfter)) {
            $this->owedReadOnly = true;
            $this->readOnlyAfter = '';
        }
        if ($this->remaining > 0 && is_string($normalized) && str_starts_with($normalized, $this->prefix)) {
            $this->remaining--;
            if ($this->remaining === 0) {
                return parent::prepare('SELECT * FROM storage_refused_statement');
            }
        }

        return parent::prepare($query);
    }
}
