<?php

declare(strict_types=1);

namespace App\Core\Database\Migration\Steps;

use App\Core\Database\Migration\MigrationStep;
use App\Core\Database\Schema\GeneralSearchIndexSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;

/**
 * v233 to v234: adds the name indexes the top search reads its first matches from.
 *
 * They take about 6 MB on a library of 14,000 titles and 138,000 episodes and tracks.
 */
final class V234SearchNameIndexes implements MigrationStep
{
    public function targetVersion(): int
    {
        return 234;
    }

    public function describe(): string
    {
        return 'Indexing the names of titles, artists, episodes, and tracks for the search';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        foreach (GeneralSearchIndexSchema::nameIndexes() as $sql) {
            if ($db->exec($sql) === false) {
                return Result::databaseFailure('Could not create a name index: ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::class));
            }
        }

        return Result::success('Search name indexes added.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }
}
