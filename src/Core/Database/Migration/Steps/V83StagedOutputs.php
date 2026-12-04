<?php

declare(strict_types=1);

namespace App\Core\Database\Migration\Steps;

use App\Core\Database\Migration\MigrationStep;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;

/**
 * v82 to v83: `staged_outputs`, one row per original whose verified output waits for the
 * user to accept or reject it.
 *
 * The table lives in `tabularr.db` and not `runtime.db`, because a staged output is
 * user work in progress and `runtime.db` is prunable by contract. A decision deletes the
 * row. One task holds at most one staged output per original, which the unique key states.
 * See docs/TASK_ENGINE.md "Staged output".
 */
final class V83StagedOutputs implements MigrationStep
{
    public function targetVersion(): int
    {
        return 83;
    }

    public function describe(): string
    {
        return 'Adding staged_outputs so a live run can hold its output for Accept or Reject';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        if ($db->exec(self::ddl()) === false) {
            return Result::databaseFailure(
                'Failed creating staged_outputs: ' . $db->lastErrorMsg(),
            )->withCategory(LogCategory::forClass(self::class));
        }

        return Result::success('Table ensured.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    public static function ddl(): string
    {
        return <<<'SQL'
CREATE TABLE IF NOT EXISTS staged_outputs (
    id            INTEGER PRIMARY KEY AUTOINCREMENT,
    job_id        INTEGER NOT NULL,
    task_id       TEXT    NOT NULL,
    media_file_id INTEGER NOT NULL,
    source_path   TEXT    NOT NULL,
    source_size   INTEGER NOT NULL,
    source_mtime  INTEGER NOT NULL,
    outputs_json  TEXT    NOT NULL,
    report_json   TEXT,
    bytes         INTEGER NOT NULL DEFAULT 0,
    staged_at     TEXT    NOT NULL,
    UNIQUE (task_id, media_file_id)
);
CREATE INDEX IF NOT EXISTS idx_staged_outputs_job ON staged_outputs(job_id);
SQL;
    }
}
