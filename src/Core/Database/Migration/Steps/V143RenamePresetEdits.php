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

/** Removes positional edits from rename presets, which hold only rules and templates. */
final class V143RenamePresetEdits implements MigrationStep
{
    public function targetVersion(): int
    {
        return 143;
    }

    public function describe(): string
    {
        return 'Removing direct edits from rename presets';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $statement = $db->prepare(<<<'SQL'
            UPDATE ui_presets SET config_json = json_remove(config_json, '$.edits')
            WHERE kind = 'rename' AND json_valid(config_json)
              AND json_type(config_json, '$.edits') IS NOT NULL
            SQL);
        if ($statement === false) {
            return Result::databaseFailure('Could not prepare the rename preset rewrite: ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::class));
        }
        $result = $statement->execute();
        if ($result === false) {
            $error = $db->lastErrorMsg();
            $statement->close();
            return Result::databaseFailure('Could not rewrite rename presets: ' . $error)->withCategory(LogCategory::forClass(self::class));
        }
        $result->finalize();
        $statement->close();
        $logger->info('Removed direct edits from ' . $db->changes() . ' rename presets.', LogCategory::forClass(self::class));
        return Result::success('Rename presets hold no direct edits.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }
}
