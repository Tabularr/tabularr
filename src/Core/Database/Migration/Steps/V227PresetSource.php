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
 * v226 to v227: adds where a saved preset came from. Every preset so far came from nowhere else.
 */
final class V227PresetSource implements MigrationStep
{
    public function targetVersion(): int
    {
        return 227;
    }

    public function describe(): string
    {
        return 'Holding where a saved preset came from';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $ddl->addColumnIfMissing('ui_presets', 'source_json', CurrentSchema::PRESET_SOURCE_COLUMN);

        return Result::success('Preset sources added.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }
}
