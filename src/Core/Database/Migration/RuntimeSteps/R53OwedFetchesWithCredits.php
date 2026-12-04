<?php

declare(strict_types=1);

namespace App\Core\Database\Migration\RuntimeSteps;

use App\Core\Database\Migration\RuntimeMigrationStep;
use App\Core\Database\Schema\RuntimeDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;

/**
 * An owed metadata provider fetch records whether the title lost the cast that kept its last
 * fetch from asking for credits. Every existing row starts without it.
 */
final class R53OwedFetchesWithCredits implements RuntimeMigrationStep
{
    public function targetVersion(): int
    {
        return 53;
    }

    public function describe(): string
    {
        return 'Recording which owed metadata provider fetches ask for credits';
    }

    public function apply(SqliteConnection $main, RuntimeDdlOperations $ddl, LoggerInterface $logger): Result
    {
        /* sql-identifier: the schema and table names are literals */
        $exists = (int) $main->querySingle('SELECT COUNT(*) FROM "runtime".sqlite_master WHERE type = \'table\' AND name = \'metadataprovider_owed_fetches\'') > 0;
        if ($exists && !$ddl->addColumnIfMissing($main, 'metadataprovider_owed_fetches', 'credits', 'INTEGER NOT NULL DEFAULT 0')) {
            return Result::databaseFailure('Could not add runtime.metadataprovider_owed_fetches.credits: ' . $main->lastErrorMsg())
                ->withCategory(LogCategory::forClass(self::class));
        }

        return Result::success('Owed fetches record whether they ask for credits.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }
}
