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

/** v219 to v220: the `.plexmatch` files the app wrote, which is none yet. */
final class V220PlexmatchFiles implements MigrationStep
{
    public function targetVersion(): int
    {
        return 220;
    }

    public function describe(): string
    {
        return 'Remembering the .plexmatch files Tabularr writes';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        /* sql-identifier: CurrentSchema returns a literal */
        if (!$db->exec(CurrentSchema::plexmatchFilesDdl())) {
            return Result::databaseFailure('Could not create plexmatch_files: ' . $db->lastErrorMsg())
                ->withCategory(LogCategory::forClass(self::class));
        }

        return Result::success('Table of .plexmatch files ensured.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }
}
