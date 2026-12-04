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
 * v279 to v280: `app_table_changes` also counts the writes to the tables the total of a filtered
 * view, its kept filter sets, and the Unplaced Albums warning read, so a worker keeps those across
 * a commit to any other table, as {@see TableChangeCounts} describes.
 *
 * It adds a row and the triggers for each table below to the table V279 made. The triggers only add
 * to a count, so the step reads and changes no other row, and one transaction covers it, so a
 * failure changes nothing.
 */
final class V280FilterTableChangeCounts implements MigrationStep
{
    /**
     * The tables this step counts, copied from {@see TableChangeCounts} when the step shipped, so
     * a table added to that list later is counted by a step of its own and never changes this one.
     *
     * @var array<string, array{columns: list<string>|null, inserts: bool, changed?: bool}>
     */
    private const array TABLES = [
        'mediainfo_general_tracks' => ['columns' => null, 'inserts' => false],
        'mediainfo_video_tracks' => ['columns' => null, 'inserts' => false],
        'mediainfo_audio_tracks' => ['columns' => null, 'inserts' => false],
        'mediainfo_text_tracks' => ['columns' => null, 'inserts' => false],
        'mediainfo_music_tags' => ['columns' => null, 'inserts' => false],
        // A merge sets updated_at on each volume it reads.
        'media_volumes' => ['columns' => ['id', 'media_title_id', 'number', 'name', 'created_at', 'summary_id'], 'inserts' => false, 'changed' => true],
        'media_entry_items' => ['columns' => null, 'inserts' => true],
        'shared_strings' => ['columns' => null, 'inserts' => true],
        // A sync writes each title it reads by an upsert, which raises the sequence even when it
        // updates a row, and sets every column, with updated_at and remote_updated_at new each time.
        'mediamanager_titles' => ['columns' => ['id', 'media_title_id', 'connection_id', 'service', 'remote_id', 'title', 'slug', 'title_sort', 'original_title', 'status', 'year', 'release_date', 'duration', 'tvdb_id', 'tmdb_id', 'imdb_id', 'certification', 'genres_json', 'tags_json', 'studio', 'original_language', 'monitored', 'quality_profile', 'rating_imdb', 'rating_tmdb', 'rating_metacritic', 'rating_rt_critic', 'rating_community', 'album_type', 'artist_title', 'artist_remote_id', 'musicbrainz_release_group_id', 'musicbrainz_artist_id', 'artwork_flags', 'remote_added_at', 'created_at', 'tvmaze_id', 'episode_order', 'episode_order_name', 'metadata_language', 'summary_id', 'home_release_date', 'collection'], 'inserts' => true, 'changed' => true],
        // Each probe sets probed_at again.
        'mediamanager_title_absences' => ['columns' => ['media_title_id', 'held_by_media_title_id'], 'inserts' => true, 'changed' => true],
        // The tables a filter on people, names, tags, releases, subtitles, a media manager's or a
        // media server's files, a provider's episode matches, or NFO data reads. Each counts every
        // column, so a pass that writes a row with nothing new moves its count, which drops a kept
        // value that did not need dropping but never keeps one that needed it.
        'media_entry_people' => ['columns' => null, 'inserts' => false],
        'media_file_releases' => ['columns' => null, 'inserts' => true],
        'media_file_server_added_dates' => ['columns' => null, 'inserts' => true],
        'media_new_subtitles' => ['columns' => null, 'inserts' => false],
        'media_subtitle_downloads' => ['columns' => null, 'inserts' => true],
        'media_title_names' => ['columns' => null, 'inserts' => false],
        'media_title_people' => ['columns' => null, 'inserts' => false],
        'media_title_tags' => ['columns' => null, 'inserts' => true],
        'mediamanager_entries' => ['columns' => null, 'inserts' => false],
        'mediamanager_file_custom_formats' => ['columns' => null, 'inserts' => true],
        'mediamanager_files' => ['columns' => null, 'inserts' => false],
        'mediamanager_volumes' => ['columns' => null, 'inserts' => false],
        'mediaserver_files' => ['columns' => null, 'inserts' => false],
        // Each walk of a library sets its times and its watermark.
        'mediaserver_libraries' => ['columns' => ['connection_id', 'service', 'remote_library_id', 'uuid', 'title', 'library_type', 'created_at', 'reads_nfo'], 'inserts' => true, 'changed' => true],
        'mediaserver_volumes' => ['columns' => null, 'inserts' => false],
        'metadataprovider_entry_matches' => ['columns' => null, 'inserts' => false],
        'nfo_entries' => ['columns' => null, 'inserts' => false],
        'nfo_files' => ['columns' => null, 'inserts' => false],
        'nfo_titles' => ['columns' => null, 'inserts' => false],
        'nfo_volumes' => ['columns' => null, 'inserts' => false],
    ];

    public function targetVersion(): int
    {
        return 280;
    }

    public function describe(): string
    {
        return 'Counting the writes to the tables filters and the Unplaced Albums warning read';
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

        return Result::success('Table change counts added.', LogLevel::Debug)->withCategory($category);
    }
}
