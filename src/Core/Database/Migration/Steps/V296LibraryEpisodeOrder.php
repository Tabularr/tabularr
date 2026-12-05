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
 * v295 to v296: each media server library stores the episode order its series follow when they
 * set none, in `mediaserver_libraries.episode_order`, so the Episode Matching area of Metadata
 * Matches can name the order a series in Plex follows by its library's default, as the Set Episode
 * Order in Plex dialog does, without asking Plex.
 *
 * The column starts empty, which reads as not known, and the next reading of the server's libraries
 * fills it. The step changes no row. One transaction covers it, so a failure changes nothing, and a
 * second run finds the column and adds nothing.
 */
final class V296LibraryEpisodeOrder implements MigrationStep
{
    public function targetVersion(): int
    {
        return 296;
    }

    public function describe(): string
    {
        return 'Adding the episode order each media server library follows';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $category = LogCategory::forClass(self::class);
        if ($db->exec('BEGIN IMMEDIATE') === false) {
            return Result::databaseFailure('Could not begin transaction: ' . $db->lastErrorMsg())->withCategory($category);
        }
        if (!$ddl->addColumnIfMissing('mediaserver_libraries', 'episode_order', 'TEXT')) {
            $error = $db->lastErrorMsg();
            $db->exec('ROLLBACK');

            return Result::databaseFailure('Could not add episode_order to the media server libraries: ' . $error)->withCategory($category);
        }
        if ($db->exec('COMMIT') === false) {
            $message = $db->lastErrorMsg();
            $db->exec('ROLLBACK');

            return Result::databaseFailure('Could not commit the episode order of the media server libraries: ' . $message)->withCategory($category);
        }

        return Result::success('Episode order of the media server libraries added.', LogLevel::Debug)->withCategory($category);
    }
}
