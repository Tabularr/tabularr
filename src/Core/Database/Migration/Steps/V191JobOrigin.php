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
 * v190 to v191: each run records the door it came in by, apart from its trigger source label.
 * A run from before it keeps its label as its origin, which is how the app read it until now.
 */
final class V191JobOrigin implements MigrationStep
{
    public function targetVersion(): int
    {
        return 191;
    }

    public function describe(): string
    {
        return 'Recording where each task run was started from';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $ddl->addColumnIfMissing('jobs', 'origin', "TEXT NOT NULL DEFAULT ''");
        if (!$ddl->columnExists('jobs', 'origin')) {
            return Result::databaseFailure('Could not add the run origin: ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::class));
        }
        if ($db->exec("UPDATE jobs SET origin = trigger_source WHERE origin = ''") === false) {
            return Result::databaseFailure('Could not fill in the run origin: ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::class));
        }

        return Result::success('Run origins are present.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }
}
