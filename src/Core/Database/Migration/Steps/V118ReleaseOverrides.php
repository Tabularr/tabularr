<?php

declare(strict_types=1);

namespace App\Core\Database\Migration\Steps;

use App\Core\Database\Migration\MigrationStep;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;

/** Adds local notes and field overrides to release facts. */
final class V118ReleaseOverrides implements MigrationStep
{
    public function targetVersion(): int
    {
        return 118;
    }

    public function describe(): string
    {
        return 'Adding release notes and field overrides';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        foreach (['notes' => 'TEXT', 'revision_real' => 'INTEGER', 'overrides_json' => "TEXT NOT NULL DEFAULT '[]'"] as $column => $definition) {
            $ddl->addColumnIfMissing('media_file_releases', $column, $definition);
            if (!$ddl->columnExists('media_file_releases', $column)) {
                return Result::databaseFailure('Could not add release ' . $column . ': ' . $db->lastErrorMsg());
            }
        }
        // Existing edited rows have no field provenance, so every original field remains an override.
        if (!$db->exec('UPDATE media_file_releases SET overrides_json = \'["source","resolution","quality_name","streaming_service","release_group","edition","proper","repack","version"]\' WHERE edited_at IS NOT NULL')) {
            return Result::databaseFailure('Could not preserve release overrides: ' . $db->lastErrorMsg());
        }
        return Result::success('Release notes and overrides are present.');
    }
}
