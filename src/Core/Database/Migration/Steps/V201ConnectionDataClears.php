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
 * v200 to v201: creates `connection_data_clears`, and renames `metadataprovider_owed_merges` to
 * `owed_title_merges`, because any source's deleted data now owes its titles a merge.
 */
final class V201ConnectionDataClears implements MigrationStep
{
    public function targetVersion(): int
    {
        return 201;
    }

    public function describe(): string
    {
        return 'Holding the connections whose data is still being deleted';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $category = LogCategory::forClass(self::class);
        /* sql-identifier: CurrentSchema returns a literal */
        if (!$db->exec(CurrentSchema::connectionDataClearsDdl())) {
            return Result::databaseFailure('Could not create connection_data_clears: ' . $db->lastErrorMsg())->withCategory($category);
        }
        if (!$ddl->columnExists('metadataprovider_owed_merges', 'media_title_id')) {
            return Result::success('connection_data_clears is present.', LogLevel::Debug)->withCategory($category);
        }
        // The step that made the old table makes the new one when a database walks from before it.
        if ($ddl->columnExists('owed_title_merges', 'media_title_id') && !$db->exec('DROP TABLE owed_title_merges')) {
            return Result::databaseFailure('Could not drop the empty owed_title_merges: ' . $db->lastErrorMsg())->withCategory($category);
        }
        if (!$db->exec('ALTER TABLE metadataprovider_owed_merges RENAME TO owed_title_merges')) {
            return Result::databaseFailure('Could not rename metadataprovider_owed_merges: ' . $db->lastErrorMsg())->withCategory($category);
        }

        return Result::success('connection_data_clears is present.', LogLevel::Debug)->withCategory($category);
    }
}
