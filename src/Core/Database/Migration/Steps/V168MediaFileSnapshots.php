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
 * v167 to v168: creates `media_file_snapshots`, which keeps a replaced version's curated
 * MediaInfo after its `mediainfo_*` rows are deleted.
 */
final class V168MediaFileSnapshots implements MigrationStep
{
    public function targetVersion(): int
    {
        return 168;
    }

    public function describe(): string
    {
        return 'Keeping the MediaInfo of replaced files for comparing versions';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        /* sql-identifier: CurrentSchema returns a literal */
        if (!$db->exec(CurrentSchema::mediaFileSnapshotsDdl())) {
            return Result::databaseFailure('Could not create media_file_snapshots: ' . $db->lastErrorMsg())
                ->withCategory(LogCategory::forClass(self::class));
        }

        return Result::success('MediaInfo snapshot table ensured.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }
}
