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

/**
 * v169 to v170: `media_file_trash_entries.trash_volume` and `task_trash_copies.trash_volume`
 * hold the volume a copy was on when it was trashed, as {@see \App\Core\Files\VolumeIdentity}
 * names it. Every existing row starts NULL, and File Cleanup records it for each copy it finds.
 */
final class V170TrashVolumes implements MigrationStep
{
    public function targetVersion(): int
    {
        return 170;
    }

    public function describe(): string
    {
        return 'Adding trash_volume to both trash ledgers so a copy is judged by the volume it was on';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $ddl->addColumnIfMissing('media_file_trash_entries', 'trash_volume', 'TEXT');
        $ddl->addColumnIfMissing('task_trash_copies', 'trash_volume', 'TEXT');

        return Result::success('Columns ensured.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }
}
