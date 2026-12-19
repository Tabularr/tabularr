<?php

declare(strict_types=1);

// The reads a schema step makes, each marked with whether the rule refuses it.

namespace App\Core\Database\Migration\Steps;

use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteStatementRunner;

final class V1ReadFixture
{
    public function reads(SqliteStatementRunner $runner, SqliteConnection $db, string $table, string $sql, int $after): void
    {
        // Refused: every item at once, the read that ran an update out of memory.
        $runner->fetchAll('SELECT id, media_title_id FROM media_items ORDER BY id', [], 'whole');
        // Refused: a small table is still a whole result, because the rule reads no table size.
        $runner->fetchColumnList('SELECT id FROM task_presets', [], 'whole');
        // Refused: a table the code names is no bound.
        $runner->fetchAll('SELECT id FROM ' . $table, [], 'hole');
        // Refused: a statement the rule cannot read.
        $runner->fetchAll($sql, [], 'hidden');
        // Refused: a result set carries no statement the rule can read.
        $result = $db->query('SELECT id FROM media_files LIMIT 10');
        if ($result !== false) {
            $result->fetchAll(SQLITE3_ASSOC);
        }

        // Allowed: a batch keyed on the last id read.
        $runner->fetchAll('SELECT id FROM media_items WHERE id > :after ORDER BY id LIMIT 5000', [':after' => [$after, SQLITE3_INTEGER]], 'batch');
        // Allowed: a batch of ids PHP binds.
        $runner->fetchAll('SELECT id, file_path FROM media_files WHERE id IN (SELECT value FROM json_each(:ids))', [':ids' => ['[1,2]', SQLITE3_TEXT]], 'ids');
        // Allowed: one row.
        $runner->fetchAll('SELECT id FROM media_files WHERE id = :id', [':id' => [1, SQLITE3_INTEGER]], 'one');
        // Allowed: streamed.
        $runner->fetchUntil('SELECT id FROM media_files', [], 'stream', static fn(array $row): bool => true);
        // Allowed: a result set read a row at a time.
        $rows = $db->query('SELECT id FROM media_files');
        while ($rows !== false && $rows->fetchArray(SQLITE3_ASSOC) !== false) {
        }
    }
}
