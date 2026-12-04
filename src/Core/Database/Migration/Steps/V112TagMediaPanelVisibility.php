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

/** Adds media panel visibility to title tags and new tag import settings. */
final class V112TagMediaPanelVisibility implements MigrationStep
{
    public function targetVersion(): int
    {
        return 112;
    }

    public function describe(): string
    {
        return 'Adding title tag visibility in the media panel';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        // A start that ended before the version was stamped runs this again, with the columns there.
        foreach (['tags', 'tag_sync_connections'] as $table) {
            if (!$ddl->addColumnIfMissing($table, 'show_in_media_panel', 'INTEGER NOT NULL DEFAULT 1 CHECK (show_in_media_panel IN (0, 1))')) {
                return Result::databaseFailure('Could not add title tag visibility: ' . $db->lastErrorMsg())
                    ->withCategory(LogCategory::forClass(self::class));
            }
        }

        return Result::success('Title tag visibility is available.', LogLevel::Debug);
    }
}
