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
 * v322 to v323: a run records the unit it reported by in `jobs.report_unit`, `file`, `season` or
 * `title`, and a run that reports by season or title keeps how many of its units ended in each
 * outcome in `jobs.unit_counts_json`, beside the file counts in the `result_*` columns, which stay
 * file counts.
 *
 * Every existing row reads `file` and keeps no unit counts, so a run recorded before reads as it
 * ran, one row per file. Nothing a person made changes.
 */
final class V323JobReportUnits implements MigrationStep
{
    public function targetVersion(): int
    {
        return 323;
    }

    public function describe(): string
    {
        return 'Recording whether each task run reported by file, season, or title, with its counts of seasons or titles';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        foreach ([
            'report_unit' => "TEXT NOT NULL DEFAULT 'file'",
            'unit_counts_json' => 'TEXT',
        ] as $column => $definition) {
            if (!$ddl->addColumnIfMissing('jobs', $column, $definition)) {
                return Result::databaseFailure('Could not add jobs.' . $column . ': ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::class));
            }
        }

        return Result::success('Every run records the unit it reported by.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }
}
