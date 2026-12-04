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
 * v289 to v290: the date a Servarr app or a media server added a title, a season, an episode, or a
 * file has an index on each of their tables, so the Preview of a style such as Recently Added finds
 * the rows added this week from the index rather than by reading each table in full.
 *
 * A media server's tables hold every service's rows, so their indexes lead with the service, which a
 * read of one server's rows names. The step adds the five indexes and changes no row. One transaction
 * covers it, so a failure changes nothing, and a second run finds each index and makes none again.
 */
final class V290DateAddedIndexes implements MigrationStep
{
    /**
     * Each index this step makes, copied from
     * {@see \App\Core\Database\Schema\CurrentSchema::SERVER_ADDED_INDEXES} and
     * {@see \App\Core\Database\Schema\CurrentSchema::MEDIAMANAGER_ADDED_INDEXES} when the step
     * shipped, so a later change to those is made by a step of its own.
     */
    private const array INDEXES = [
        'CREATE INDEX IF NOT EXISTS idx_mediaserver_titles_added ON mediaserver_titles(service, remote_added_at)',
        'CREATE INDEX IF NOT EXISTS idx_mediaserver_volumes_added ON mediaserver_volumes(service, remote_added_at)',
        'CREATE INDEX IF NOT EXISTS idx_mediaserver_entries_added ON mediaserver_entries(service, remote_added_at)',
        'CREATE INDEX IF NOT EXISTS idx_mediamanager_titles_added ON mediamanager_titles(remote_added_at)',
        'CREATE INDEX IF NOT EXISTS idx_mediamanager_files_added ON mediamanager_files(remote_added_at)',
    ];

    public function targetVersion(): int
    {
        return 290;
    }

    public function describe(): string
    {
        return 'Indexing the date each title, season, episode, and file was added on a media server or a Servarr app';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $category = LogCategory::forClass(self::class);
        if ($db->exec('BEGIN IMMEDIATE') === false) {
            return Result::databaseFailure('Could not begin transaction: ' . $db->lastErrorMsg())->withCategory($category);
        }
        foreach (self::INDEXES as $sql) {
            if ($db->exec($sql) === false) {
                $message = $db->lastErrorMsg();
                $db->exec('ROLLBACK');

                return Result::databaseFailure('Could not index the dates added: ' . $message)->withCategory($category);
            }
        }
        if ($db->exec('COMMIT') === false) {
            $message = $db->lastErrorMsg();
            $db->exec('ROLLBACK');

            return Result::databaseFailure('Could not commit the indexes of the dates added: ' . $message)->withCategory($category);
        }

        return Result::success('Indexed the dates added.', LogLevel::Debug)->withCategory($category);
    }
}
