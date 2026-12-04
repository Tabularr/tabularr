<?php

declare(strict_types=1);

namespace App\Core\Database;

use PDO;
use PDOStatement;

/**
 * The rows of a statement run through {@see SqliteConnection}, with the subset of the
 * `SQLite3Result` API the app calls.
 *
 * Each method keeps the signature, return type and failure value of its `SQLite3Result`
 * namesake. The class is not final, so a test can double it.
 *
 * Freeing the result set of a prepared statement resets that statement's cursor, as freeing
 * a `SQLite3Result` does. An unfinished cursor on a cached statement would otherwise pin its
 * WAL snapshot, which {@see StaleReadSnapshot} describes.
 */
class SqliteResultSet
{
    /**
     * Null once finalized, or once its statement or connection closed, which makes a fetch
     * throw `Error`.
     */
    private ?PDOStatement $statement = null;

    private ?SqliteConnectionState $state = null;

    /** The prepared statement this is a run of, or null for a `query()` result. */
    private ?SqliteStatement $owner = null;

    /**
     * The column names, read on the first `SQLITE3_BOTH` fetch.
     *
     * @var list<string>|null
     */
    private ?array $names = null;

    /** True once a fetch stopped on a failure rather than after the last row. */
    private bool $failed = false;

    /**
     * Wraps a result of the engine behind {@see SqliteConnection}.
     *
     * Only {@see SqliteConnection} and {@see SqliteStatement} construct it.
     */
    public function __construct(PDOStatement $statement, SqliteConnectionState $state, ?SqliteStatement $owner, private readonly int $run)
    {
        $this->statement = $statement;
        $this->state = $state;
        $this->owner = $owner;
    }

    public function __destruct()
    {
        if ($this->statement !== null) {
            $this->owner?->releaseCursor($this->run);
        }
    }

    /**
     * Returns the next row, or false after the last one.
     *
     * @return ($mode is SQLITE3_NUM ? non-empty-list<mixed>|false : ($mode is SQLITE3_ASSOC ? non-empty-array<string, mixed>|false : non-empty-array<int|string, mixed>|false))
     */
    public function fetchArray(int $mode = SQLITE3_BOTH): array|false
    {
        $statement = $this->statement ?? throw self::finalized();
        if ($mode === SQLITE3_ASSOC) {
            $row = $statement->fetch(PDO::FETCH_ASSOC);
        } elseif ($mode === SQLITE3_NUM) {
            $row = $statement->fetch(PDO::FETCH_NUM);
        } else {
            $row = $statement->fetch(PDO::FETCH_NUM);
            if (is_array($row)) {
                $row = $this->interleaved($statement, $row);
            }
        }

        if (!is_array($row) || $row === []) {
            $this->failIfErrored($statement);

            return false;
        }

        /** @var non-empty-array<int|string, mixed> $row */
        return $row;
    }

    /**
     * Returns every remaining row.
     *
     * @return ($mode is SQLITE3_NUM ? list<non-empty-list<mixed>>|false : ($mode is SQLITE3_ASSOC ? list<non-empty-array<string, mixed>>|false : list<non-empty-array<int|string, mixed>>|false))
     */
    public function fetchAll(int $mode = SQLITE3_BOTH): array|false
    {
        $statement = $this->statement ?? throw self::finalized();
        if ($mode === SQLITE3_ASSOC || $mode === SQLITE3_NUM) {
            $rows = $statement->fetchAll($mode === SQLITE3_ASSOC ? PDO::FETCH_ASSOC : PDO::FETCH_NUM);
        } else {
            $rows = [];
            while (is_array($row = $statement->fetch(PDO::FETCH_NUM))) {
                $rows[] = $this->interleaved($statement, $row);
            }
        }

        if ($statement->errorCode() !== '00000') {
            $this->failIfErrored($statement);

            return false;
        }

        /** @var list<non-empty-array<int|string, mixed>> $rows */
        return $rows;
    }

    /** Frees the result. It always returns true. */
    public function finalize(): bool
    {
        $statement = $this->statement;
        if ($statement !== null) {
            if ($this->owner !== null) {
                $this->owner->releaseCursor($this->run);
            } else {
                $statement->closeCursor();
            }
        }
        $this->release();

        return true;
    }

    /**
     * Whether the last fetch returned false because the read failed rather than because the
     * rows ran out. `SQLite3Result` answers this through the connection's last error, which a
     * statement run between two fetches overwrites, so a row loop asks the result instead.
     */
    public function failedPartway(): bool
    {
        return $this->failed;
    }

    /**
     * @internal Only {@see SqliteConnection::close()}, through the shared state, and
     *     {@see SqliteStatement::close()} call it.
     */
    public function release(): void
    {
        $this->statement = null;
        $this->state = null;
        $this->owner = null;
    }

    /**
     * Builds a `SQLITE3_BOTH` row in the extension's key order, each position followed by
     * its name, where PDO puts the name first. A repeated name keeps its first place and
     * takes the last value, as there.
     *
     * @param array<mixed> $values
     * @return array<int|string, mixed>
     */
    private function interleaved(PDOStatement $statement, array $values): array
    {
        $names = $this->names ??= self::columnNames($statement);
        $row = [];
        foreach ($values as $index => $value) {
            $row[$index] = $value;
            $row[$names[$index] ?? $index] = $value;
        }

        return $row;
    }

    /** @return list<string> */
    private static function columnNames(PDOStatement $statement): array
    {
        $names = [];
        for ($index = 0, $count = $statement->columnCount(); $index < $count; $index++) {
            $meta = $statement->getColumnMeta($index);
            $names[] = is_array($meta) && is_string($meta['name'] ?? null) ? $meta['name'] : (string) $index;
        }

        return $names;
    }

    private function failIfErrored(PDOStatement $statement): void
    {
        if ($statement->errorCode() !== '00000') {
            $this->failed = true;
            $this->state?->failed($statement->errorInfo(), 'Unable to execute statement: ');
        }
    }

    private static function finalized(): \Error
    {
        return new \Error('The SQLite result set is finalized, or its statement or connection is closed');
    }
}
