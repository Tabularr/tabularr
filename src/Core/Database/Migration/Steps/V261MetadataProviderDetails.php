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
 * v260 to v261: the tables of what a TMDB or TheTVDB connection keeps while its Details to Keep is
 * Detailed, which are the keywords, the companies, the ratings in every country, and the official
 * lists, each a lookup table with a link table from a title's provider row.
 *
 * The tables arrive empty, and no existing row changes, because a connection keeps Standard until
 * a person chooses Detailed, and the fetches that follow fill them.
 */
final class V261MetadataProviderDetails implements MigrationStep
{
    public function targetVersion(): int
    {
        return 261;
    }

    public function describe(): string
    {
        return 'Adding the tables of the keywords, companies, ratings, and official lists a provider connection keeps';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        foreach (CurrentSchema::metadataProviderDetailStatements() as $sql) {
            /* sql-identifier: CurrentSchema's own statements */
            if ($db->exec($sql) === false) {
                return Result::databaseFailure('Could not add the provider details tables: ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::class));
            }
        }

        return Result::success('The provider details tables are ensured.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }
}
