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
 * v375 to v376: gives each series a provider matched the usual length of its regular episodes as its
 * runtime, `metadataprovider_titles.duration`.
 *
 * An earlier version stored the length of the last aired episode for a TMDB series whose own list of
 * runtimes was empty, and a last episode is often a finale of double length. The step reads the
 * episodes that are stored already, so it asks no provider for anything, and takes the longer of the
 * two lengths in the middle of an even count, as the app does from then on. A series none of whose
 * episodes has a length keeps what it has, except a TMDB series whose episodes were never fetched,
 * whose runtime may be one episode's, so it is unknown until the next fetch of the title.
 *
 * One transaction covers the step, so a failure changes nothing, and a second run finds every
 * runtime right and changes nothing.
 */
final class V376SeriesRuntimesOfEpisodes implements MigrationStep
{
    private const string USUAL_LENGTHS = 'WITH lengths AS (
            SELECT media_title_id, connection_id, duration,
                   ROW_NUMBER() OVER (PARTITION BY media_title_id, connection_id ORDER BY duration) - 1 AS place,
                   COUNT(*) OVER (PARTITION BY media_title_id, connection_id) AS episodes
              FROM metadataprovider_entries
             WHERE season_number > 0 AND duration > 0)
        UPDATE metadataprovider_titles SET duration = l.duration
          FROM lengths l
         WHERE l.media_title_id = metadataprovider_titles.media_title_id AND l.connection_id = metadataprovider_titles.connection_id
           AND l.place = l.episodes / 2 AND metadataprovider_titles.duration IS NOT l.duration';

    private const string UNKNOWN_LENGTHS = "UPDATE metadataprovider_titles SET duration = NULL
         WHERE service = 'themoviedb' AND duration IS NOT NULL AND episodes_fetched_at IS NULL
           AND EXISTS (SELECT 1 FROM media_titles t WHERE t.id = metadataprovider_titles.media_title_id AND t.kind = 'series')
           AND NOT EXISTS (SELECT 1 FROM metadataprovider_entries e WHERE e.media_title_id = metadataprovider_titles.media_title_id
                              AND e.connection_id = metadataprovider_titles.connection_id AND e.season_number > 0 AND e.duration > 0)";

    public function targetVersion(): int
    {
        return 376;
    }

    public function describe(): string
    {
        return 'Setting the runtime of each series to the usual length of its episodes';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $category = LogCategory::forClass(self::class);
        if ($db->exec('BEGIN IMMEDIATE') === false) {
            return Result::databaseFailure('Could not begin setting the runtimes of series: ' . $db->lastErrorMsg())->withCategory($category);
        }
        foreach ([self::USUAL_LENGTHS, self::UNKNOWN_LENGTHS] as $sql) {
            /* sql-identifier: both statements are this step's own literals */
            if ($db->exec($sql) === false) {
                $error = $db->lastErrorMsg();
                $db->exec('ROLLBACK');

                return Result::databaseFailure('Could not set the runtimes of series: ' . $error)->withCategory($category);
            }
        }
        if ($db->exec('COMMIT') === false) {
            $error = $db->lastErrorMsg();
            $db->exec('ROLLBACK');

            return Result::databaseFailure('Could not commit the runtimes of series: ' . $error)->withCategory($category);
        }

        return Result::success('Each series has the usual length of its episodes as its runtime.', LogLevel::Debug)->withCategory($category);
    }
}
