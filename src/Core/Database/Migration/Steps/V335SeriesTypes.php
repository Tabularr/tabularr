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
 * v334 to v335: adds `mediamanager_titles.series_type`, the type Sonarr gives a series, Standard,
 * Daily, or Anime, which decides the naming format of its episodes.
 *
 * The column arrives empty. It owes no refresh a person starts, because the maintenance run fills
 * it with one request to each Sonarr, and a rename that reaches a series first reads that series
 * from Sonarr, see {@see \App\MediaManager\SeriesTypes\SeriesTypes}.
 */
final class V335SeriesTypes implements MigrationStep
{
    public function targetVersion(): int
    {
        return 335;
    }

    public function describe(): string
    {
        return 'Keeping the type Sonarr gives each series';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $ddl->addColumnIfMissing('mediamanager_titles', 'series_type', 'TEXT');
        if (!$ddl->columnExists('mediamanager_titles', 'series_type')) {
            return Result::databaseFailure('Could not add the series types: ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::class));
        }

        return Result::success('The series types have their column.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }
}
