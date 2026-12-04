<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Core\Database\SqlIdentifier;
use App\Core\Database\SqliteConnection;

/** Captures schema objects and rows to detect partial migration writes. */
final class MigrationDatabaseSnapshot
{
    /** @return array<string, mixed> */
    public static function read(SqliteConnection $db): array
    {
        $schema = $db->query('SELECT name, type, sql FROM sqlite_master ORDER BY name');
        $tables = $db->query("SELECT name FROM sqlite_master WHERE type = 'table' ORDER BY name");
        $snapshot = [
            'version' => $db->querySingle('PRAGMA user_version'),
            'foreign_keys' => $db->querySingle('PRAGMA foreign_keys'),
            'legacy_alter_table' => $db->querySingle('PRAGMA legacy_alter_table'),
            'schema' => $schema === false ? false : $schema->fetchAll(SQLITE3_ASSOC),
        ];
        if ($tables === false) {
            return $snapshot;
        }
        foreach ($tables->fetchAll(SQLITE3_ASSOC) ?: [] as $table) {
            if (!is_string($table['name'])) {
                continue;
            }
            $rows = $db->query('SELECT * FROM ' . SqlIdentifier::quote($table['name']));
            $snapshot[$table['name']] = $rows === false ? false : $rows->fetchAll(SQLITE3_ASSOC);
        }

        return $snapshot;
    }
}
