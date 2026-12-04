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
 * v173 to v174: creates `metadataprovider_titles`, the metadata provider satellite, and
 * `metadataprovider_title_choices`, the matches a person confirmed.
 */
final class V174MetadataProviderTitles implements MigrationStep
{
    public function targetVersion(): int
    {
        return 174;
    }

    public function describe(): string
    {
        return 'Storing the titles a metadata provider answers';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        foreach (CurrentSchema::metadataProviderStatements() as $sql) {
            /* sql-identifier: metadataProviderStatements() returns only literal DDL */
            if (!$db->exec($sql)) {
                return Result::databaseFailure('Could not create the metadata provider tables: ' . $db->lastErrorMsg())
                    ->withCategory(LogCategory::forClass(self::class));
            }
        }

        return Result::success('Metadata provider tables ensured.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }
}
