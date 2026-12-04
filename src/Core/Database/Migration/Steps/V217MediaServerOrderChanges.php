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

/** v216 to v217: the episode orders the app set on media servers. The table arrives empty, and nothing is deleted. */
final class V217MediaServerOrderChanges implements MigrationStep
{
    public function targetVersion(): int
    {
        return 217;
    }

    public function describe(): string
    {
        return 'Adding the table of episode orders set on media servers';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        /* sql-identifier: CurrentSchema's own constant */
        if ($db->exec(CurrentSchema::MEDIA_SERVER_ORDER_CHANGES_DDL) === false) {
            return Result::databaseFailure('Could not add the episode order changes: ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::class));
        }

        return Result::success('Episode order changes ensured.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }
}
