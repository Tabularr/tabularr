<?php

declare(strict_types=1);

namespace Tests\Support\Migration;

use App\Core\Database\Migration\FileLineageSplit;
use App\Core\Database\Migration\LineageStatements;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteStatementRunner;
use Tests\Support\Logging\SpyLogger;

/**
 * Runs the real {@see FileLineageSplit} over a database file in a transaction it rolls back, as a
 * schema step runs it, so a child process measures the heap the split itself takes.
 */
final class LineageSplits
{
    /**
     * Splits as V355FileLineages does, or, with `$sideFilesApart`, as V358SideFileLines does, which
     * gives each side file a line of its own over every item.
     *
     * @return array{ok: bool, message: string, counts: array<string, int>|null, peak: int}
     */
    public static function runRolledBack(string $path, bool $sideFilesApart = false): array
    {
        $db = new SqliteConnection($path);
        $db->exec('BEGIN IMMEDIATE');
        $runner = new SqliteStatementRunner($db, new SpyLogger());
        $split = $sideFilesApart
            ? new FileLineageSplit($runner, new LineageStatements($runner), sideFilesApart: true, scope: FileLineageSplit::SCOPE_ALL)
            : new FileLineageSplit($runner, new LineageStatements($runner), sideFilesApart: false);
        $split = $split->run('2026-12-18 12:00:00');
        $db->exec('ROLLBACK');
        $db->close();

        return [
            'ok' => $split->isSuccess(),
            'message' => $split->getMessage(),
            'counts' => $split->isSuccess() ? $split->getValue() : null,
            'peak' => memory_get_peak_usage(true),
        ];
    }
}
