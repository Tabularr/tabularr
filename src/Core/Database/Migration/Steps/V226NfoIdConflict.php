<?php

declare(strict_types=1);

namespace App\Core\Database\Migration\Steps;

use App\Core\Database\Migration\MigrationStep;
use App\Core\Database\Schema\NfoSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;

/**
 * v225 to v226: whether another source names another id than a title's NFO file. The merge fills it,
 * so every title an NFO file speaks for owes one, which the next scan repays.
 */
final class V226NfoIdConflict implements MigrationStep
{
    public function targetVersion(): int
    {
        return 226;
    }

    public function describe(): string
    {
        return 'Marking the titles whose NFO file disagrees on an ID';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $ddl->addColumnIfMissing('nfo_titles', 'id_conflict', NfoSchema::ID_CONFLICT);
        $owed = $db->exec(
            "INSERT INTO owed_title_merges (media_title_id, owed_at, generation, data_went)
             SELECT DISTINCT media_title_id, strftime('%Y-%m-%d %H:%M:%S', 'now'), 1, 0 FROM nfo_titles WHERE is_winner = 1 AND media_title_id IS NOT NULL
             ON CONFLICT (media_title_id) DO NOTHING",
        );
        if ($owed === false) {
            return Result::databaseFailure('Could not owe the merges of titles with an NFO file: ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::class));
        }

        return Result::success('NFO ID conflicts are kept.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }
}
