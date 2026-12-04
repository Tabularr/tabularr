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

/** Adds specific color and icon choices to imported tag settings. */
final class V121TagSyncAppearance implements MigrationStep
{
    public function targetVersion(): int
    {
        return 121;
    }

    public function describe(): string
    {
        return 'Adding specific colors and icons for imported tags';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        // A start that ended before the version was stamped runs this again, with the columns there.
        foreach (['color', 'icon'] as $column) {
            if (!$ddl->addColumnIfMissing('tag_sync_connections', $column, 'TEXT')) {
                return Result::databaseFailure('Could not add imported tag appearance: ' . $db->lastErrorMsg())
                    ->withCategory(LogCategory::forClass(self::class));
            }
        }

        return Result::success('Imported tags support specific colors and icons.', LogLevel::Debug);
    }
}
