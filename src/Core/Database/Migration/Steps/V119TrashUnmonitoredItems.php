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
 * v118 to v119: `media_file_unmonitored_items` records the Sonarr episodes, Radarr movies and
 * Lidarr albums that sending a file to the trash unmonitored.
 *
 * A row names only an item that was monitored before the trash, so a restore monitors again
 * exactly what the trash switched off. No earlier trash unmonitored anything, so the table
 * starts empty. Rows go with their file or connection.
 */
final class V119TrashUnmonitoredItems implements MigrationStep
{
    private const string CATEGORY = self::class;

    public const string TABLE_DDL = <<<'SQL'
CREATE TABLE IF NOT EXISTS media_file_unmonitored_items (
    media_file_id INTEGER NOT NULL,
    connection_id INTEGER NOT NULL,
    target TEXT NOT NULL CHECK (target IN ('episode', 'movie', 'album')),
    remote_id INTEGER NOT NULL,
    unmonitored_at TEXT NOT NULL,
    PRIMARY KEY (media_file_id, connection_id, target, remote_id),
    FOREIGN KEY (media_file_id) REFERENCES media_files(id) ON DELETE CASCADE,
    FOREIGN KEY (connection_id) REFERENCES connections(id) ON DELETE CASCADE
)
SQL;

    public const string ITEM_INDEX_DDL = 'CREATE INDEX IF NOT EXISTS idx_media_file_unmonitored_items_item'
        . ' ON media_file_unmonitored_items(connection_id, target, remote_id)';

    public function targetVersion(): int
    {
        return 119;
    }

    public function describe(): string
    {
        return 'Remembering which media manager items Tabularr stopped monitoring when it moved a file to the trash';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        foreach ([self::TABLE_DDL, self::ITEM_INDEX_DDL] as $statement) {
            if ($db->exec($statement) === false) {
                return Result::databaseFailure('Could not create media_file_unmonitored_items: ' . $db->lastErrorMsg())
                    ->withCategory(LogCategory::forClass(self::CATEGORY));
            }
        }

        return Result::success('Trash unmonitored items table present.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::CATEGORY));
    }
}
