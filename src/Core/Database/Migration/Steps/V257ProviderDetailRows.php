<?php

declare(strict_types=1);

namespace App\Core\Database\Migration\Steps;

use App\Core\Database\Migration\MigrationStep;
use App\Core\Database\Schema\ProviderDetailSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;

/**
 * v256 to v257: the tables of a TMDB or TheTVDB title's Detailed rows, its releases, trailers,
 * awards, the works it is based on, and its links, and the country and the type of an other name
 * in `media_title_names`.
 *
 * The tables start empty and the two columns start NULL on every existing name, because only a
 * connection that keeps Detailed fills them, on its next fetch of each title. Nothing is read,
 * rewritten, or deleted, so the step takes the same moment on a large library as on an empty one.
 */
final class V257ProviderDetailRows implements MigrationStep
{
    public function targetVersion(): int
    {
        return 257;
    }

    public function describe(): string
    {
        return 'Adding the tables of the Detailed rows of TMDB and TVDB titles';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $category = LogCategory::forClass(self::class);
        foreach (ProviderDetailSchema::ddl() as $statement) {
            /* sql-identifier: ProviderDetailSchema::ddl() returns only application-owned literal DDL */
            if ($db->exec($statement) === false) {
                return Result::databaseFailure('Could not create a Detailed rows table: ' . $db->lastErrorMsg())->withCategory($category);
            }
        }
        foreach (ProviderDetailSchema::TITLE_NAME_COLUMNS as $column => $definition) {
            if (!$ddl->addColumnIfMissing('media_title_names', $column, $definition)) {
                return Result::databaseFailure('Could not add media_title_names.' . $column . ': ' . $db->lastErrorMsg())->withCategory($category);
            }
        }

        return Result::success('The tables of the Detailed rows are ensured.', LogLevel::Debug)->withCategory($category);
    }
}
