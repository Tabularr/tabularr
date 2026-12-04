<?php

declare(strict_types=1);

namespace App\Core\Database\Migration\Steps;

use App\Core\Database\Migration\MigrationStep;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;

/**
 * v172 to v173: `idx_jobs_finished` orders finished runs by when they ended, so the summary
 * endpoint's newest finished run is one seek. Without it the read sorts every run: 30 ms on
 * 48,000 runs against 0.01 ms with it, 2026-11-12.
 */
final class V173JobFinishedIndex implements MigrationStep
{
    public function targetVersion(): int
    {
        return 173;
    }

    public function describe(): string
    {
        return 'Indexing task runs by when they finished';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        if ($db->exec(CurrentSchema::JOBS_FINISHED_INDEX) === false) {
            return Result::databaseFailure('Failed creating idx_jobs_finished: ' . $db->lastErrorMsg())
                ->withCategory(LogCategory::forClass(self::class));
        }

        return Result::success('Index ensured.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }
}
