<?php

declare(strict_types=1);

namespace App\Core\Database\Migration\RuntimeSteps;

use App\Core\Database\Migration\RuntimeMigrationStep;
use App\Core\Database\Schema\RuntimeDdlOperations;
use App\Core\Database\Schema\RuntimeSchema;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;

/**
 * Lets a run that reports by season or title keep one row for each unit: `job_data_groups` takes
 * the unit's place, state, counts and report, and `job_listed_files` takes the unit each file
 * belongs to. Each column is added empty, and ADD COLUMN on the WITHOUT ROWID list does not
 * rewrite it, so the step costs no time on a large runtime.db. A run before the step reported by
 * file and keeps reading so.
 */
final class R115ReportUnitRows implements RuntimeMigrationStep
{
    /** Each column the step adds, by table, in the order the fresh schema lists them. */
    private const array COLUMNS = [
        'job_data_groups'  => ['seq' => 'INTEGER', 'state' => 'INTEGER', 'counts_json' => 'TEXT', 'report_json' => 'TEXT'],
        'job_listed_files' => ['unit_id' => 'INTEGER'],
    ];

    public function targetVersion(): int
    {
        return 115;
    }

    public function describe(): string
    {
        return 'Keeping one row for each season or title of a run that reports by one';
    }

    public function apply(SqliteConnection $main, RuntimeDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $category = LogCategory::forClass(self::class);
        // A runtime.db old enough to lack a table gets it whole from the fresh schema, with these
        // columns and indexes, so the step brings each table it has up to that schema and leaves a
        // table it lacks to it.
        $present = [];
        foreach (self::COLUMNS as $table => $columns) {
            /* sql-identifier: the table names are this class's own literal keys */
            $exists = $main->querySingle("SELECT COUNT(*) FROM \"runtime\".sqlite_master WHERE type = 'table' AND name = '" . $table . "'");
            if ((int) $exists !== 1) {
                continue;
            }
            $present[] = $table;
            foreach ($columns as $column => $definition) {
                if (!$ddl->addColumnIfMissing($main, $table, $column, $definition)) {
                    return Result::databaseFailure(sprintf('Could not add runtime.%s.%s: %s', $table, $column, $main->lastErrorMsg()))->withCategory($category);
                }
            }
        }
        foreach (RuntimeSchema::reportUnitIndexStatements() as $sql) {
            $onPresent = array_filter($present, static fn(string $table): bool => str_contains($sql, ' ON ' . $table . '('));
            if ($onPresent === []) {
                continue;
            }
            /* sql-identifier: reportUnitIndexStatements() returns only literal DDL */
            if (!$main->exec($sql)) {
                return Result::databaseFailure('Could not index the unit rows of a run: ' . $main->lastErrorMsg())->withCategory($category);
            }
        }

        return Result::success('A run can keep one row for each season or title.', LogLevel::Debug)->withCategory($category);
    }
}
