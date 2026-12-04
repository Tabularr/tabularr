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
 * v177 to v178: a metadata provider row records whether its stored episodes fit the title's
 * files, 1 when the order holds every episode on disk outside season 0 and 0 when it lacks one.
 *
 * The merge writes it, and the media table joins a provider's seasons and episodes only where it
 * is 1, by the merge's own rule. A row with episodes is filled here by that rule.
 */
final class V178MetadataProviderEpisodesFit implements MigrationStep
{
    public function targetVersion(): int
    {
        return 178;
    }

    public function describe(): string
    {
        return 'Recording whether a metadata provider\'s episodes fit the files on disk';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $ddl->addColumnIfMissing('metadataprovider_titles', 'episodes_fit', 'INTEGER CHECK (episodes_fit IN (0, 1))');

        $filled = $db->exec("UPDATE metadataprovider_titles SET episodes_fit = CASE WHEN EXISTS (
                SELECT 1 FROM media_entries me
                  JOIN media_volumes mv ON mv.id = me.media_volume_id
                 WHERE me.media_title_id = metadataprovider_titles.media_title_id AND mv.number >= 1
                   AND NOT EXISTS (
                       SELECT 1 FROM metadataprovider_entries pe
                        WHERE pe.media_title_id = me.media_title_id AND pe.connection_id = metadataprovider_titles.connection_id
                          AND CASE WHEN metadataprovider_titles.episode_order = 'absolute' THEN pe.absolute_number = me.absolute_number
                                   ELSE pe.season_number = mv.number AND pe.episode_number = me.number END)
            ) THEN 0 ELSE 1 END
            WHERE episodes_fetched_at IS NOT NULL AND episodes_fit IS NULL");
        if (!$filled) {
            return Result::databaseFailure('Could not fill metadataprovider_titles.episodes_fit: ' . $db->lastErrorMsg())
                ->withCategory(LogCategory::forClass(self::class));
        }

        return Result::success('Metadata provider episode fit recorded.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }
}
