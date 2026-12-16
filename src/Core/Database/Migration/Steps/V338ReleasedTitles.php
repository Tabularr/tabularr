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
 * v337 to v338: adds `mediamanager_released_titles`, what a title was last held with when its
 * Sonarr, Radarr, or Lidarr let it go, which Add Titles Back to Media Manager adds it back with.
 *
 * The table arrives empty, because a sync of an earlier version deleted these facts with the rest,
 * so a title let go before this version is added by hand.
 */
final class V338ReleasedTitles implements MigrationStep
{
    public function targetVersion(): int
    {
        return 338;
    }

    public function describe(): string
    {
        return 'Keeping what titles were held with in Sonarr, Radarr, and Lidarr';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        /* sql-identifier: mediaManagerReleasedTitlesDdl() returns only literal DDL */
        if ($db->exec(CurrentSchema::mediaManagerReleasedTitlesDdl()) === false) {
            return Result::databaseFailure('Could not add the released titles: ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::class));
        }

        return Result::success('The released titles have their table.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }
}
