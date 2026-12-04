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

/** v221 to v222: the fields the app locked on media servers. The table arrives empty, and nothing is deleted. */
final class V222MediaServerFieldLocks implements MigrationStep
{
    public function targetVersion(): int
    {
        return 222;
    }

    public function describe(): string
    {
        return 'Adding the table of metadata locks set on media servers';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        foreach ([CurrentSchema::MEDIA_SERVER_FIELD_LOCKS_DDL, CurrentSchema::MEDIA_SERVER_FIELD_LOCKS_SHOW_INDEX, CurrentSchema::MEDIA_SERVER_FIELD_LOCKS_JOB_INDEX] as $sql) {
            /* sql-identifier: CurrentSchema's own constants */
            if ($db->exec($sql) === false) {
                return Result::databaseFailure('Could not add the metadata locks: ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::class));
            }
        }

        return Result::success('Metadata locks ensured.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }
}
