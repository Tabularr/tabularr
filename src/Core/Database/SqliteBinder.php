<?php

declare(strict_types=1);

namespace App\Core\Database;

final class SqliteBinder
{
    public static function bindIntOrNull(SqliteStatement $stmt, string $key, ?int $value): void
    {
        if ($value === null) {
            $stmt->bindValue($key, null, SQLITE3_NULL);
            return;
        }

        $stmt->bindValue($key, $value, SQLITE3_INTEGER);
    }

    public static function bindFloatOrNull(SqliteStatement $stmt, string $key, ?float $value): void
    {
        if ($value === null) {
            $stmt->bindValue($key, null, SQLITE3_NULL);
            return;
        }

        $stmt->bindValue($key, $value, SQLITE3_FLOAT);
    }

    public static function bindTextOrNull(SqliteStatement $stmt, string $key, ?string $value): void
    {
        if ($value === null) {
            $stmt->bindValue($key, null, SQLITE3_NULL);
            return;
        }

        $stmt->bindValue($key, $value, SQLITE3_TEXT);
    }

    public static function bindBoolAsIntOrNull(SqliteStatement $stmt, string $key, ?bool $value): void
    {
        if ($value === null) {
            $stmt->bindValue($key, null, SQLITE3_NULL);
            return;
        }

        $stmt->bindValue($key, $value ? 1 : 0, SQLITE3_INTEGER);
    }
}
