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

/** Keeps the ids a metadata provider could not convert, so a pass does not ask again each time. */
final class R47MetadataProviderConversionMisses implements RuntimeMigrationStep
{
    /** @var list<string> The tables as this step made them, under the names they had then. */
    private const array TABLES = [
        'CREATE TABLE IF NOT EXISTS "runtime"."metadataprovider_conversion_misses" (
            connection_id  INTEGER NOT NULL,
            conversion_key TEXT    NOT NULL,
            asked_at       TEXT    NOT NULL,
            PRIMARY KEY (connection_id, conversion_key)
        ) WITHOUT ROWID',
    ];

    public function targetVersion(): int
    {
        return 47;
    }

    public function describe(): string
    {
        return 'Keeping the IDs a metadata provider holds no title under';
    }

    public function apply(SqliteConnection $main, RuntimeDdlOperations $ddl, LoggerInterface $logger): Result
    {
        foreach (self::TABLES as $sql) {
            /* sql-identifier: the constant above holds only literal DDL */
            if (!$main->exec($sql)) {
                return Result::databaseFailure('Could not create the metadata provider conversion miss table: ' . $main->lastErrorMsg())
                    ->withCategory(LogCategory::forClass(self::class));
            }
        }

        return Result::success('The metadata provider conversion miss table was created.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }
}
