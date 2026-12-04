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

/** Renames the additional-files preference in saved filter presets without changing their rules. */
final class V140AdditionalFiles implements MigrationStep
{
    public function targetVersion(): int
    {
        return 140;
    }

    public function describe(): string
    {
        return 'Renaming the additional files preference in filter presets';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        if (!$ddl->columnExists('ui_presets', 'config_json')) {
            return Result::success('ui_presets absent.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        $statement = $db->prepare(<<<'SQL'
            UPDATE ui_presets
               SET config_json = json_remove(
                   json_set(config_json, '$.additional_files',
                       COALESCE(json_extract(config_json, '$.additional_files'), json_extract(config_json, '$.filter_context'), '')),
                   '$.filter_context')
             WHERE kind = 'filter'
               AND json_valid(config_json)
               AND json_type(config_json, '$.filter_context') IS NOT NULL
            SQL);
        if ($statement === false) {
            return Result::databaseFailure('Could not prepare the additional files preference rename: ' . $db->lastErrorMsg())
                ->withCategory(LogCategory::forClass(self::class));
        }
        $result = $statement->execute();
        if ($result === false) {
            $error = $db->lastErrorMsg();
            $statement->close();
            return Result::databaseFailure('Could not rename the additional files preference: ' . $error)
                ->withCategory(LogCategory::forClass(self::class));
        }
        $changed = $db->changes();
        $result->finalize();
        $statement->close();

        $logger->info(sprintf('Renamed the additional files preference in %d filter presets.', $changed), LogCategory::forClass(self::class));
        return Result::success('Filter presets store their additional files preference.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }
}
