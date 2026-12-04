<?php

declare(strict_types=1);

namespace Tests\Support\Sqlite;

/** What one execution of a statement read: its text, what was bound, and how many rows it handed back. */
final class StatementCount
{
    public int $rows = 0;

    /** @param array<string|int, mixed> $bound */
    public function __construct(public readonly string $sql, public readonly array $bound) {}

    /** How many rows it read: the ids it was asked for, or the rows it handed back when those are more. */
    public function read(): int
    {
        return max($this->rows, preg_match('/ IN \(:/', $this->sql) === 1 ? count($this->bound) : 0);
    }
}
