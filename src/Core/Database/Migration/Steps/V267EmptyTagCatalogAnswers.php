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
 * v266 to v267: counts the tag refreshes in a row in which a Sonarr, Radarr, or Lidarr answered
 * with no tags at all, so a link to a tag number of an app that lost every tag is held after the
 * second such answer. The table starts empty, so no link is held until two refreshes have read an
 * app with no tags, and nothing else changes.
 */
final class V267EmptyTagCatalogAnswers implements MigrationStep
{
    public function targetVersion(): int
    {
        return 267;
    }

    public function describe(): string
    {
        return 'Counting the tag refreshes that find an app with no tags';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        if ($db->exec(CurrentSchema::EMPTY_TAG_CATALOG_ANSWERS_DDL) === false) {
            return Result::databaseFailure('The table of empty tag catalog answers could not be created: ' . $db->lastErrorMsg())
                ->withCategory(LogCategory::forClass(self::class));
        }

        return Result::success('Empty tag catalog answers table created.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }
}
