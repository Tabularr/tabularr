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
 * v191 to v192: the common video and audio MediaInfo fields get columns of their own.
 *
 * The columns arrive empty. A row read before this step keeps those fields in `misc_json`
 * until MediaInfo reads its file again, which fills the columns and leaves them out of
 * `misc_json`. The step moves no data.
 */
final class V192MediaInfoPromotedColumns implements MigrationStep
{
    public function targetVersion(): int
    {
        return 192;
    }

    public function describe(): string
    {
        return 'Giving the common MediaInfo fields columns of their own';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        foreach (CurrentSchema::MEDIAINFO_PROMOTED_COLUMNS as $table => $columns) {
            foreach ($columns as $column => $definition) {
                $ddl->addColumnIfMissing($table, $column, $definition);
                if (!$ddl->columnExists($table, $column)) {
                    return Result::databaseFailure('Could not add ' . $table . '.' . $column . ': ' . $db->lastErrorMsg())
                        ->withCategory(LogCategory::forClass(self::class));
                }
            }
        }

        return Result::success('The common MediaInfo fields have columns.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }
}
