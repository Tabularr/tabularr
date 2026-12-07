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
 * v308 to v309: each show a media server holds stores when Tabularr last read the episode order
 * the server shows it in, in `mediaserver_titles.episode_order_read_at`, so Compare Episodes can say
 * how old the order it names is, because a person can change the order in Plex itself and Tabularr
 * learns of it only at its next read.
 *
 * The column starts empty, which reads as not known, and the next read of the show's order fills
 * it. The step changes no row. One transaction covers it, so a failure changes nothing, and a second
 * run finds the column and adds nothing.
 */
final class V309EpisodeOrderReadAt implements MigrationStep
{
    public function targetVersion(): int
    {
        return 309;
    }

    public function describe(): string
    {
        return 'Adding when Tabularr last read the episode order of each show a media server holds';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $category = LogCategory::forClass(self::class);
        if ($db->exec('BEGIN IMMEDIATE') === false) {
            return Result::databaseFailure('Could not begin transaction: ' . $db->lastErrorMsg())->withCategory($category);
        }
        if (!$ddl->addColumnIfMissing('mediaserver_titles', 'episode_order_read_at', 'TEXT')) {
            $error = $db->lastErrorMsg();
            $db->exec('ROLLBACK');

            return Result::databaseFailure('Could not add episode_order_read_at to the media server titles: ' . $error)->withCategory($category);
        }
        if ($db->exec('COMMIT') === false) {
            $message = $db->lastErrorMsg();
            $db->exec('ROLLBACK');

            return Result::databaseFailure('Could not commit the read time of the media server titles\' episode orders: ' . $message)->withCategory($category);
        }

        return Result::success('Read time of the media server titles\' episode orders added.', LogLevel::Debug)->withCategory($category);
    }
}
