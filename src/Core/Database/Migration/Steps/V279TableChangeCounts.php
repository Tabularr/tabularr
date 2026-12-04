<?php

declare(strict_types=1);

namespace App\Core\Database\Migration\Steps;

use App\Core\Database\Migration\MigrationStep;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\Schema\TableChangeCounts;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;

/**
 * v278 to v279: `app_table_changes` counts the writes to each table a kept count of Metadata Matches
 * reads, so a worker keeps the count across a commit to any other table.
 *
 * It creates the table, a row for each watched table and the triggers that count, as
 * {@see TableChangeCounts} describes. The triggers only add to a count, so the step reads and
 * changes no other row, and one transaction covers it, so a failure changes nothing.
 */
final class V279TableChangeCounts implements MigrationStep
{
    /**
     * The tables this step counts, copied from {@see TableChangeCounts} when the step shipped, so
     * a table added to that list later is counted by a step of its own and never changes this one.
     *
     * @var array<string, array{columns: list<string>|null, inserts: bool}>
     */
    private const array TABLES = [
        // properties_json and updated_at change on a connection's every sync.
        'connections' => ['columns' => ['id', 'config_key', 'name', 'type', 'enabled', 'address', 'port', 'ssl', 'base_url', 'api_key', 'web_url', 'deleted_at', 'created_at', 'episodes_unread_since'], 'inserts' => false],
        // A scan sets file_size, edge_hash and file_mtime whenever a file changed.
        'media_files' => ['columns' => ['id', 'media_item_id', 'library_id', 'file_path', 'filename', 'file_extension', 'deleted_at', 'deleted_reason', 'created_at'], 'inserts' => false],
        'media_items' => ['columns' => null, 'inserts' => false],
        'media_title_move_pairs' => ['columns' => null, 'inserts' => false],
        // A scan sets updated_at on each title it reads.
        'media_titles' => ['columns' => ['id', 'title', 'title_normalized', 'title_path', 'release_year', 'tvdb_id', 'tmdb_id', 'imdb_id', 'tvmaze_id', 'kind', 'created_at', 'artist', 'musicbrainz_artist_id', 'musicbrainz_release_group_id', 'musicbrainz_release_id', 'added_at'], 'inserts' => false],
        'metadataprovider_title_choices' => ['columns' => null, 'inserts' => true],
        'metadataprovider_titles' => ['columns' => null, 'inserts' => false],
        'media_entries' => ['columns' => null, 'inserts' => false],
        'media_title_details' => ['columns' => null, 'inserts' => true],
        'mediaserver_entries' => ['columns' => null, 'inserts' => false],
        'mediaserver_order_changes' => ['columns' => null, 'inserts' => false],
        'mediaserver_titles' => ['columns' => null, 'inserts' => false],
        'metadataprovider_entries' => ['columns' => null, 'inserts' => false],
        'metadataprovider_episode_orders' => ['columns' => null, 'inserts' => false],
        'metadataprovider_volumes' => ['columns' => null, 'inserts' => false],
    ];

    public function targetVersion(): int
    {
        return 279;
    }

    public function describe(): string
    {
        return 'Counting the writes to the tables Metadata Matches counts';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $category = LogCategory::forClass(self::class);
        if ($db->exec('BEGIN IMMEDIATE') === false) {
            return Result::databaseFailure('Could not begin transaction: ' . $db->lastErrorMsg())->withCategory($category);
        }
        foreach (TableChangeCounts::statements(self::TABLES) as $sql) {
            /* sql-identifier: TableChangeCounts::statements() builds its DDL from its own constants */
            if ($db->exec($sql) === false) {
                $error = $db->lastErrorMsg();
                $db->exec('ROLLBACK');

                return Result::databaseFailure('Could not create the table change counts: ' . $error)->withCategory($category);
            }
        }
        if ($db->exec('COMMIT') === false) {
            $error = $db->lastErrorMsg();
            $db->exec('ROLLBACK');

            return Result::databaseFailure('Could not commit transaction: ' . $error)->withCategory($category);
        }

        return Result::success('Table change counts created.', LogLevel::Debug)->withCategory($category);
    }
}
