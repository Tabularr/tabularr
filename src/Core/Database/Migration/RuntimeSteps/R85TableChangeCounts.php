<?php

declare(strict_types=1);

namespace App\Core\Database\Migration\RuntimeSteps;

use App\Core\Database\Migration\RuntimeMigrationStep;
use App\Core\Database\Schema\RuntimeDdlOperations;
use App\Core\Database\Schema\TableChangeCounts;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;

/**
 * Creates `runtime.app_table_changes`, which counts the writes to the runtime tables a kept count of
 * Metadata Matches reads, as {@see TableChangeCounts} describes. A trigger may only write to a table
 * of its own database, so runtime.db keeps its own counts beside the main database's.
 */
final class R85TableChangeCounts implements RuntimeMigrationStep
{
    /**
     * The tables this step counts, copied from {@see TableChangeCounts} when the step shipped, so
     * a table added to that list later is counted by a step of its own and never changes this one.
     *
     * @var array<string, array{columns: list<string>|null, inserts: bool}>
     */
    private const array TABLES = [
        'metadataprovider_match_attempts' => ['columns' => null, 'inserts' => true],
        'metadataprovider_conversion_absences' => ['columns' => null, 'inserts' => true],
    ];

    public function targetVersion(): int
    {
        return 85;
    }

    public function describe(): string
    {
        return 'Counting the writes to the runtime tables Metadata Matches counts';
    }

    public function apply(SqliteConnection $main, RuntimeDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $category = LogCategory::forClass(self::class);
        foreach (TableChangeCounts::statements(self::TABLES, 'runtime') as $sql) {
            /* sql-identifier: TableChangeCounts::statements() builds its DDL from its own constants */
            if (!$main->exec($sql)) {
                return Result::databaseFailure('Could not create runtime.app_table_changes: ' . $main->lastErrorMsg())->withCategory($category);
            }
        }

        return Result::success('runtime.app_table_changes is ready.', LogLevel::Debug)->withCategory($category);
    }
}
