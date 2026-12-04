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
 * v163 to v164: `script_tasks.state_before_missing` holds the state a row had when its file
 * left the folder, so a file that returns unchanged takes that state back. Every existing row
 * starts NULL, which a returning file reads as New.
 */
final class V164ScriptTaskStateBeforeMissing implements MigrationStep
{
    public function targetVersion(): int
    {
        return 164;
    }

    public function describe(): string
    {
        return 'Adding script_tasks.state_before_missing so a file that returns takes its state back';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $ddl->addColumnIfMissing('script_tasks', 'state_before_missing', 'TEXT');

        return Result::success('Column ensured.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }
}
