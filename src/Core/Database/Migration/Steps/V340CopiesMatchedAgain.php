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
 * v339 to v340: clears the episode map key of each series that holds a further copy of an episode's
 * file, such as a 720p file beside a 1080p one on the same media item, so Rebuild Episode Matches
 * builds the maps of those series alone again after the update, and a copy named for another episode
 * is judged then rather than at its series' next change. Every other series keeps its key, so its
 * map is not built again.
 *
 * A series counts where one media item holds two or more live video or audio files, which is wider
 * than a copy, because a file beside one part of an episode split in parts is no copy, so a few more
 * series may be built again, and none that holds a copy is left out. The extensions are copied from
 * {@see \App\Library\Extensions\FileTypeService::primaryMediaExtensions()} when the step shipped. The
 * step changes no match, and a second run clears the keys the rebuild wrote, which only builds those
 * series once more.
 */
final class V340CopiesMatchedAgain implements MigrationStep
{
    /** The extensions of a video or audio file, as {@see \App\Library\Extensions\FileTypeService} named them when the step shipped. */
    private const array MEDIA_EXTENSIONS = [
        'mkv', 'mp4', 'm4v', 'mov', 'avi', 'webm', 'wmv', 'wmx', 'asf', 'flv', 'f4v', 'ts', 'mts', 'm2ts', 'vob', 'mpg', 'mpeg', 'm2v', 'divx', 'xvid', 'rm', 'rmvb',
        '3gp', '3g2', 'ogv', 'dv', 'mp3', 'flac', 'aac', 'ogg', 'opus', 'wav', 'aiff', 'aif', 'alac', 'm4a', 'wma', 'mka', 'oga', 'ra', 'dts', 'ac3', 'eac3', 'truehd', 'wv', 'ape', 'mp2',
    ];

    public function targetVersion(): int
    {
        return 340;
    }

    public function describe(): string
    {
        return 'Matching the series that hold copies of an episode again';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $extensions = "'" . implode("', '", self::MEDIA_EXTENSIONS) . "'";
        $cleared = $db->exec("UPDATE metadataprovider_titles SET episode_map_key = NULL
            WHERE episode_map_key IS NOT NULL AND media_title_id IN (
                SELECT mi.media_title_id FROM media_items mi JOIN media_files mf ON mf.media_item_id = mi.id
                 WHERE mf.deleted_at IS NULL AND lower(mf.file_extension) IN ({$extensions})
                 GROUP BY mi.id HAVING COUNT(*) > 1)");
        if ($cleared === false) {
            return Result::databaseFailure('Could not clear the episode map keys of the series that hold copies: ' . $db->lastErrorMsg())->withCategory(LogCategory::forClass(self::class));
        }

        return Result::success('The series that hold copies of an episode are matched again.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }
}
