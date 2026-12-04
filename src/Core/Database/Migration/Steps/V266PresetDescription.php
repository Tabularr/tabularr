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
 * v265 to v266: gives column, filter, style, and rename presets a description, which every preset
 * menu shows under the preset's name. Every preset saved so far has none, so the column starts empty
 * and nothing else of a row changes.
 */
final class V266PresetDescription implements MigrationStep
{
    public function targetVersion(): int
    {
        return 266;
    }

    public function describe(): string
    {
        return 'Giving column, filter, style, and rename presets a description';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $ddl->addColumnIfMissing('ui_presets', 'description', CurrentSchema::PRESET_DESCRIPTION_COLUMN);

        return Result::success('Preset descriptions added.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }
}
