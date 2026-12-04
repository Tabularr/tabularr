<?php

declare(strict_types=1);

namespace App\Core\Database\Migration\RuntimeSteps;

use App\Core\Database\Migration\RuntimeMigrationStep;
use App\Core\Database\Schema\RuntimeDdlOperations;
use App\Core\Database\Schema\RuntimeSchema;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;

/**
 * Creates the matcher's tables: the developer-only calibration's record of answers, runs and
 * results, and each title's last match attempt and the candidates it waits on in Metadata Matches.
 */
final class R44MetadataProviderMatching implements RuntimeMigrationStep
{
    public function targetVersion(): int
    {
        return 44;
    }

    public function describe(): string
    {
        return 'Creating the matcher calibration and match tables';
    }

    public function apply(SqliteConnection $main, RuntimeDdlOperations $ddl, LoggerInterface $logger): Result
    {
        foreach ([...RuntimeSchema::matcherCalibrationStatements(), ...RuntimeSchema::metadataProviderMatchStatements()] as $sql) {
            /* sql-identifier: both statement lists hold only literal DDL */
            if (!$main->exec($sql)) {
                return Result::databaseFailure('Could not create the matcher tables: ' . $main->lastErrorMsg())
                    ->withCategory(LogCategory::forClass(self::class));
            }
        }

        return Result::success('The matcher tables were created.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }
}
