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
 * v229 to v230: the people of an episode's NFO file, what the files of a season say together, and the
 * active episode group of a show's file.
 *
 * Every title an NFO file speaks for owes a merge, which the next scan repays. Each show's file that
 * names an order is read again by the next scan of its folder, because what is stored does not say
 * which tag named it. It deletes nothing.
 */
final class V230NfoPeopleAndOrders implements MigrationStep
{
    public function targetVersion(): int
    {
        return 230;
    }

    public function describe(): string
    {
        return 'Keeping the people of episodes and the episode order of NFO files';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $ddl->addColumnIfMissing('media_entry_people', 'provider_connection_id', 'INTEGER');
        $ddl->addColumnIfMissing('nfo_titles', 'episode_group', 'TEXT');
        $ddl->addColumnIfMissing('nfo_titles', 'episode_group_name', 'TEXT');
        $ddl->addColumnIfMissing('nfo_volumes', 'speaks', NfoSchema::SPEAKS);
        $ddl->addColumnIfMissing('nfo_volumes', 'season_title', 'TEXT');
        $ddl->addColumnIfMissing('nfo_volumes', 'season_summary_id', 'INTEGER');
        foreach ([
            NfoSchema::SPEAKS_INDEX,
            'UPDATE nfo_volumes SET speaks = 1,
                    season_title = (SELECT v.title FROM nfo_volumes v WHERE v.media_title_id = nfo_volumes.media_title_id AND v.volume_number = nfo_volumes.volume_number
                        AND v.is_winner = 1 AND v.title IS NOT NULL ORDER BY v.role_kind = \'season\' LIMIT 1),
                    season_summary_id = (SELECT v.summary_id FROM nfo_volumes v WHERE v.media_title_id = nfo_volumes.media_title_id AND v.volume_number = nfo_volumes.volume_number
                        AND v.is_winner = 1 AND v.summary_id IS NOT NULL ORDER BY v.role_kind = \'series\' LIMIT 1)
              WHERE speaks = 0 AND is_winner = 1 AND media_title_id IS NOT NULL
                AND NOT EXISTS (SELECT 1 FROM nfo_volumes v WHERE v.media_title_id = nfo_volumes.media_title_id AND v.volume_number = nfo_volumes.volume_number
                    AND v.is_winner = 1 AND v.role_kind = \'series\' AND nfo_volumes.role_kind = \'season\')',
            'UPDATE nfo_files SET read_owed = 1, content_hash = NULL
              WHERE deleted_at IS NULL AND (written_hash IS NULL OR written_hash IS NOT content_hash)
                AND id IN (SELECT nfo_file_id FROM nfo_titles WHERE episode_order IS NOT NULL AND episode_group IS NULL)',
            "INSERT INTO owed_title_merges (media_title_id, owed_at, generation, data_went)
             SELECT DISTINCT media_title_id, strftime('%Y-%m-%d %H:%M:%S', 'now'), 1, 0 FROM nfo_files WHERE media_title_id IS NOT NULL AND deleted_at IS NULL
             ON CONFLICT (media_title_id) DO NOTHING",
        ] as $sql) {
            /* sql-identifier: literals of this class and of NfoSchema */
            if ($db->exec($sql) === false) {
                return Result::databaseFailure('Could not ready the people and orders of NFO files: ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::class));
            }
        }

        return Result::success('People and orders of NFO files readied.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }
}
