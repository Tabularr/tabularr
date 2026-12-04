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
 * v108 to v109: a scan records that it owes a canonical merge until its final merge commits.
 *
 * A scan killed between its satellite writes and that merge leaves its row behind, and the
 * next scan repays it with a whole-library merge. See docs/LIBRARY_SCAN_CONTRACT.md "Running
 * phases in parallel".
 */
final class V109MetadataMergeDebts implements MigrationStep
{
    private const string CATEGORY = self::class;

    /** The table as this step made it, under the name it had then. */
    private const string TABLE = <<<'SQL'
CREATE TABLE IF NOT EXISTS metadata_merge_debts (
    job_id      INTEGER PRIMARY KEY,
    recorded_at TEXT    NOT NULL
);
SQL;

    public function targetVersion(): int
    {
        return 109;
    }

    public function describe(): string
    {
        return 'Adding metadata_merge_debts';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        if (!$db->exec(self::TABLE)) {
            return Result::databaseFailure('Could not create metadata_merge_debts: ' . $db->lastErrorMsg())
                ->withCategory(LogCategory::forClass(self::CATEGORY));
        }

        return Result::success('metadata_merge_debts is present.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::CATEGORY));
    }
}
