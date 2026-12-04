<?php

declare(strict_types=1);

namespace Tests\Support\Sqlite;

use App\Core\Database\SqliteResultSet;
use App\Core\Database\SqliteStatement;
use Closure;

/** A statement that reports each of its executions, and passes everything on to the one it wraps. */
final class RowCountingSqliteStatement extends SqliteStatement
{
    /** @var array<string|int, mixed> */
    private array $bound = [];

    /** @param Closure(StatementCount): void $report */
    public function __construct(
        private readonly SqliteStatement $inner,
        private readonly string $sql,
        private readonly Closure $report,
    ) {}

    public function bindValue(string|int $param, mixed $value, int $type = SQLITE3_TEXT): bool
    {
        $this->bound[$param] = $value;

        return $this->inner->bindValue($param, $value, $type);
    }

    public function execute(): SqliteResultSet|false
    {
        $result = $this->inner->execute();
        if ($result === false) {
            return false;
        }
        $count = new StatementCount($this->sql, $this->bound);
        ($this->report)($count);

        return new RowCountingSqliteResultSet($result, $count);
    }

    public function clear(): bool
    {
        $this->bound = [];

        return $this->inner->clear();
    }

    public function close(): bool
    {
        return $this->inner->close();
    }

    public function reset(): bool
    {
        return $this->inner->reset();
    }

    public function releaseCursor(int $run): void
    {
        $this->inner->releaseCursor($run);
    }

    public function release(): void
    {
        $this->inner->release();
    }
}
