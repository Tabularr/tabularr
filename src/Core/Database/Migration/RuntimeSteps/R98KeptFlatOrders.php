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
 * Creates `runtime.cache_flat_orders` and `runtime.cache_flat_order_files`, where Tabularr keeps the
 * order of a Flat view, so a block of the view reads its files by position rather than sorting
 * every file the view shows again, see {@see \App\Web\Query\KeptFlatOrders}. They start empty,
 * so an order is built by the first block a page reads after the update.
 */
final class R98KeptFlatOrders implements RuntimeMigrationStep
{
    public function targetVersion(): int
    {
        return 98;
    }

    public function describe(): string
    {
        return 'Keeping the order of a Flat view, so each block of it reads its files by position';
    }

    public function apply(SqliteConnection $main, RuntimeDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $category = LogCategory::forClass(self::class);
        foreach (RuntimeSchema::keptFlatOrderStatements() as $sql) {
            /* sql-identifier: keptFlatOrderStatements() returns only literal DDL */
            if (!$main->exec($sql)) {
                return Result::databaseFailure('Could not create the tables of the kept Flat view orders: ' . $main->lastErrorMsg())->withCategory($category);
            }
        }

        return Result::success('The tables of the kept Flat view orders are ready.', LogLevel::Debug)->withCategory($category);
    }
}
