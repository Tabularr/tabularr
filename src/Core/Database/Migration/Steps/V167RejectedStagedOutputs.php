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
 * v166 to v167: creates `rejected_staged_outputs`, which Reject writes so Return to Staged
 * Files can rebuild the row a rejection deletes.
 */
final class V167RejectedStagedOutputs implements MigrationStep
{
    /** The table as this step made it, under the name it had then. */
    private const string TABLE = <<<'SQL'
CREATE TABLE IF NOT EXISTS rejected_staged_outputs (
    job_id        INTEGER NOT NULL,
    task_key      TEXT    NOT NULL,
    media_file_id INTEGER NOT NULL,
    source_path   TEXT    NOT NULL,
    source_size   INTEGER NOT NULL,
    source_mtime  INTEGER NOT NULL,
    outputs_json  TEXT    NOT NULL,
    report_json   TEXT,
    bytes         INTEGER NOT NULL DEFAULT 0,
    staged_at     TEXT    NOT NULL,
    review_reason TEXT,
    rejected_at   TEXT    NOT NULL,
    PRIMARY KEY (job_id, media_file_id),
    FOREIGN KEY (job_id) REFERENCES jobs(id) ON DELETE RESTRICT
)
SQL;

    public function targetVersion(): int
    {
        return 167;
    }

    public function describe(): string
    {
        return 'Keeping what a rejected staged output needs to return for review';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        if (!$db->exec(self::TABLE)) {
            return Result::databaseFailure('Could not create rejected_staged_outputs: ' . $db->lastErrorMsg())
                ->withCategory(LogCategory::forClass(self::class));
        }

        return Result::success('Rejected staged outputs table ensured.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }
}
