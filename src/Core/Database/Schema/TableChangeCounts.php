<?php

declare(strict_types=1);

namespace App\Core\Database\Schema;

use App\Core\Database\MediaInfoTrackFigures;
use App\Core\Database\ProviderYears;

/**
 * The `app_table_changes` table of the main database and of runtime.db, which counts the writes to
 * each table a stored count of Metadata Matches reads, so the count is kept across a commit to any
 * other table. {@see \App\Core\Database\Changes\SharedCounts} reads the counts.
 *
 * Each watched table has one row. Triggers add one to its `changes` on every update and delete,
 * and on every insert into a table without an AUTOINCREMENT sequence. An insert into a table with
 * one raises its `sqlite_sequence` row instead, because a trigger makes each insert keep a statement
 * journal, which costs a library scan about 50 microseconds a file on Linux, as
 * {@see CurrentSchema::libraryFileGenerationStatements()} measured. The count of a table is its
 * `changes` plus its sequence, and neither ever falls, so a count that has not moved means no
 * watched write landed since. A table with a sequence that a sync writes by upsert counts its
 * inserts with a trigger as well, because an upsert that updates a row raises the sequence too,
 * and then its count is its `changes` alone. An insert that names an id at or below the sequence, or a
 * `REPLACE` of an existing id, moves neither, and no code writes either into a watched table.
 *
 * A table whose `columns` names its columns counts only an update that sets one of them, so the
 * columns a scan or a sync sets on every pass, such as a file's size and time, move no count.
 * A table that also sets `changed` counts only an update that gives one of those columns a new
 * value, because a sync writes every column of each row it reads again, most of them with the
 * value the row already holds. The memo keeps a value only while every column it read is
 * counted. A table that names `only` counts the writes to the rows whose column, the first of `only`, holds one of the values after it, and a value
 * is kept only while it reads no other row of the table, see {@see readsOnlyCountedRows()}. A row starts at a random count, so a runtime.db made again holds counts no worker kept
 * a value under. A restored backup holds the counts of the day it was made, which the writes after
 * the restore would climb back through, so `App\Backup\RestoreSettlement` moves every count of the
 * restored file past any the replaced database could have reached with {@see JUMP_AFTER_RESTORE}.
 */
final class TableChangeCounts
{
    /**
     * Moves every count up by at least a million million and a random amount below another, which
     * no database reaches by its own writes, so a count the restored file reaches is one that no
     * stored count of the replaced database or of an earlier restore of the same backup names.
     */
    public const string JUMP_AFTER_RESTORE = 'UPDATE app_table_changes SET changes = changes + 1000000000000 + abs(random() % 1000000000000)';

    /**
     * The watched tables of the main database: for each, the columns an update must set to move
     * its count, or null for every column, whether its inserts need a trigger because the table
     * has no AUTOINCREMENT sequence or is written by upserts, when `changed` is true, that an
     * update moves the count only when it gives one of those columns a new value, and with `only`,
     * the one value of a column whose rows are counted.
     *
     * @var array<string, array{columns: list<string>|null, inserts: bool, changed?: bool, only?: non-empty-list<string>}>
     */
    public const array MAIN = [
        // Metadata Priority ranks the providers whose cast a title shows, and the People fields count
        // that cast. Its main order and the Year field's own order rank the providers whose date a
        // title without one of its own shows. No other setting is read by a kept value, so saving one
        // drops nothing. See V373EpisodeMapTitles.
        'app_settings' => ['columns' => ['setting_key', 'setting_value', 'deleted_at'], 'inserts' => true, 'changed' => true, 'only' => ['setting_key', 'metadata.source_precedence', 'metadata.field_precedence']],
        // The source a person put first for a title decides whose cast the title shows.
        'media_title_metadata_choices' => ['columns' => ['media_title_id', 'first_source'], 'inserts' => true, 'changed' => true],
        // properties_json and updated_at change on a connection's every sync.
        'connections' => ['columns' => ['id', 'config_key', 'name', 'type', 'enabled', 'address', 'port', 'ssl', 'base_url', 'api_key', 'web_url', 'deleted_at', 'created_at', 'episodes_unread_since'], 'inserts' => false],
        // A file's size, time, and edge hash are written by its row's INSERT, and a scan writes the
        // edge hash again only into a row that has none, so counting them costs almost nothing,
        // and a total size and a duplicate count are kept. See V286FileSignaturesCounted.
        'media_files' => ['columns' => ['id', 'media_item_id', 'library_id', 'file_path', 'filename', 'file_extension', 'file_size', 'file_mtime', 'edge_hash', 'deleted_at', 'deleted_reason', 'created_at'], 'inserts' => false],
        'media_items' => ['columns' => null, 'inserts' => false],
        // The configuration sync writes every library's row at each start with the values it
        // holds, so only a new value counts. See V288LibrariesCounted.
        'libraries' => ['columns' => ['id', 'kind', 'deleted_at'], 'inserts' => false, 'changed' => true],
        // A scan sets updated_at on each title it reads.
        'media_titles' => ['columns' => ['id', 'title', 'title_normalized', 'title_path', 'release_year', 'tvdb_id', 'tmdb_id', 'imdb_id', 'tvmaze_id', 'kind', 'created_at', 'artist', 'musicbrainz_artist_id', 'musicbrainz_release_group_id', 'musicbrainz_release_id', 'added_at'], 'inserts' => false],
        'metadataprovider_title_choices' => ['columns' => null, 'inserts' => true],
        // A fetch writes fetched_at, episodes_fetched_at, episode_lists_fetched_at, updated_at and
        // refetch_due_by on every row it reads, and every other column with the value it holds,
        // so only a new value counts, and whether a title was fetched counts through `fetched` and
        // `episodes_fetched`.
        'metadataprovider_titles' => ['columns' => ['id', 'media_title_id', 'connection_id', 'service', 'provider_id', 'match_kind', 'match_source', 'match_scheme', 'match_external_id', 'match_score', 'title', 'original_title', 'year', 'release_date', 'original_language', 'original_language_code', 'origin_countries_json', 'spoken_languages_json', 'status', 'duration', 'certification', 'genres_json', 'studio', 'rating_tmdb', 'tvdb_id', 'tmdb_id', 'imdb_id', 'failed_at', 'failure', 'created_at', 'episode_order', 'episode_order_name', 'episode_order_request', 'episode_order_source', 'episode_order_fell_back', 'episode_orders_json', 'episodes_failure', 'poster_path', 'backdrop_path', 'artwork_flags', 'banner_path', 'summary_id', 'tagline', 'asked_language', 'asked_country', 'own_key', 'episodes_asked_language', 'episodes_own_key', 'collection', 'networks_json', 'vote_count', 'wikidata_id', 'eidr_id', 'season_count', 'series_kind', 'in_production', 'last_air_date', 'next_air_date', 'next_season_number', 'next_episode_number', 'production_countries_json', 'homepage', 'adult', 'softcore', 'collection_id', 'budget', 'box_office', 'box_office_us', 'video', 'default_order_kind', 'order_randomized', 'slug', 'airs_days_json', 'airs_time', 'fetched', 'episodes_fetched'], 'inserts' => false, 'changed' => true],
        // What the episode map works out for each provider row, which a pass writes again only
        // when its key changed, with values that may be the ones the row holds. See V373EpisodeMapTitles.
        'metadataprovider_episode_map_titles' => ['columns' => ['provider_title_id', 'episodes_fit', 'episodes_at_number', 'episodes_at_another', 'episodes_at_special', 'episodes_without_match', 'episodes_to_review', 'newest_episode_fits', 'episode_map_key'], 'inserts' => true, 'changed' => true],
        'media_entries' => ['columns' => null, 'inserts' => false],
        'media_title_details' => ['columns' => null, 'inserts' => true],
        // The year the providers give each title, written only where it is another. See V377StoredFigures.
        ProviderYears::TABLE => ['columns' => null, 'inserts' => true],
        'mediaserver_entries' => ['columns' => null, 'inserts' => false],
        'mediaserver_order_changes' => ['columns' => null, 'inserts' => false],
        'mediaserver_titles' => ['columns' => null, 'inserts' => false],
        'metadataprovider_entries' => ['columns' => null, 'inserts' => false],
        // A fetch writes fetched_at and updated_at on every season and order it reads.
        'metadataprovider_episode_orders' => ['columns' => ['id', 'media_title_id', 'connection_id', 'service', 'episode_order', 'order_id', 'name', 'seasons_json', 'at_number', 'at_another', 'needs_review', 'without_match', 'newest_fits', 'score_key', 'failure', 'failures', 'next_try_at', 'created_at', 'members_json'], 'inserts' => false, 'changed' => true],
        'metadataprovider_volumes' => ['columns' => ['id', 'media_title_id', 'connection_id', 'service', 'season_number', 'name', 'air_date', 'episode_count', 'created_at', 'poster_path', 'joined', 'summary_id', 'rating_tmdb'], 'inserts' => false, 'changed' => true],
        'mediainfo_general_tracks' => ['columns' => null, 'inserts' => false],
        'mediainfo_video_tracks' => ['columns' => null, 'inserts' => false],
        'mediainfo_audio_tracks' => ['columns' => null, 'inserts' => false],
        'mediainfo_text_tracks' => ['columns' => null, 'inserts' => false],
        'mediainfo_music_tags' => ['columns' => null, 'inserts' => false],
        // The figures of all of a file's tracks, written only where one changed. See V377StoredFigures.
        MediaInfoTrackFigures::TABLE => ['columns' => null, 'inserts' => true],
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
        // File Added reads a file's oldest version here. See V365FileFirstModifiedTimes.
        'media_file_first_mtimes' => ['columns' => null, 'inserts' => true],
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
        'mediaserver_libraries' => ['columns' => ['connection_id', 'service', 'remote_library_id', 'uuid', 'title', 'library_type', 'created_at', 'reads_nfo', 'episode_order'], 'inserts' => true, 'changed' => true],
        'mediaserver_volumes' => ['columns' => null, 'inserts' => false],
        'metadataprovider_entry_matches' => ['columns' => null, 'inserts' => false],
        'nfo_entries' => ['columns' => null, 'inserts' => false],
        'nfo_files' => ['columns' => null, 'inserts' => false],
        'nfo_titles' => ['columns' => null, 'inserts' => false],
        'nfo_volumes' => ['columns' => null, 'inserts' => false],
        // Tabularr's judgments of what the sources gave, which the ID Conflict fields and the reads
        // of a media server's rows that leave out the NFO files' echoes read. None has a sequence.
        // See V375SourceJudgmentTables.
        'media_title_id_conflicts' => ['columns' => null, 'inserts' => true],
        'mediaserver_title_nfo_echoes' => ['columns' => null, 'inserts' => true],
        'mediaserver_volume_nfo_echoes' => ['columns' => null, 'inserts' => true],
        'mediaserver_entry_nfo_echoes' => ['columns' => null, 'inserts' => true],
        // The Unplaced Albums warning reads the owed media manager reads by their title folder and
        // their reads. Each read sets a due time and a detail, which nothing counted reads, and every
        // library scan writes rows of other reasons, so only the rows of that reason are counted. See
        // V377StoredFigures.
        'scan_owed_work_items' => ['columns' => ['reason', 'subject_path', 'attempts'], 'inserts' => true, 'changed' => true, 'only' => ['reason', 'media-manager-read']],
    ];

    /**
     * The watched tables of runtime.db, in the shape of {@see MAIN}. None has a sequence.
     *
     * @var array<string, array{columns: list<string>|null, inserts: bool, changed?: bool}>
     */
    public const array RUNTIME = [
        'metadataprovider_match_attempts' => ['columns' => null, 'inserts' => true],
        'metadataprovider_conversion_absences' => ['columns' => null, 'inserts' => true],
    ];

    /**
     * The generated columns of watched tables, each with the columns SQLite computes it from.
     * SQLite names the generated column itself when a statement reads it, and an update can never
     * set it. A read of one is counted while the columns it is computed from are, or while the
     * table's `columns` names it. A table that names one counts an update of those columns that
     * gives it a new value, so `fetched`, which says whether `fetched_at` is set, lets a count of
     * the fetched titles stay kept while a fetch writes a new time.
     *
     * @var array<string, array<string, list<string>>>
     */
    public const array GENERATED = [
        'media_files' => ['directory' => ['file_path', 'filename']],
        'metadataprovider_titles' => ['fetched' => ['fetched_at'], 'episodes_fetched' => ['episodes_fetched_at']],
    ];

    /**
     * The statements that create `app_table_changes`, a row for each table and its triggers, in the
     * main database or, with `$schema` 'runtime', in runtime.db. Each can run again and changes
     * nothing then.
     *
     * @param array<string, array{columns: list<string>|null, inserts: bool, changed?: bool, only?: non-empty-list<string>}> $tables
     * @return list<string>
     */
    public static function statements(array $tables, string $schema = 'main'): array
    {
        $in = '"' . $schema . '".';
        $statements = [
            'CREATE TABLE IF NOT EXISTS ' . $in . 'app_table_changes (
                name    TEXT    NOT NULL PRIMARY KEY,
                changes INTEGER NOT NULL,
                columns TEXT
            ) WITHOUT ROWID',
        ];
        foreach ($tables as $table => $watch) {
            $columns = $watch['columns'];
            $statements[] = 'INSERT OR IGNORE INTO ' . $in . "app_table_changes (name, changes, columns) VALUES ('" . $table . "', abs(random() % 1000000000000), "
                . ($columns === null ? 'NULL' : "'" . implode(',', $columns) . "'") . ')';
            $count = "BEGIN UPDATE app_table_changes SET changes = changes + 1 WHERE name = '" . $table . "'; END";
            $changed = ($watch['changed'] ?? false) && $columns !== null
                ? implode(' OR ', array_map(static fn(string $column): string => 'old.' . $column . ' IS NOT new.' . $column, $columns))
                : '';
            $only = static fn(string ...$rows): string => isset($watch['only'])
                ? implode(' OR ', array_map(static fn(string $row): string => self::onlySql($row, $watch['only']), $rows))
                : '';
            $when = static fn(string ...$conditions): string => array_filter($conditions) === [] ? '' : ' WHEN ' . (count(array_filter($conditions)) === 1
                ? implode('', $conditions)
                : implode(' AND ', array_map(static fn(string $condition): string => '(' . $condition . ')', $conditions)));
            $events = [
                'updated' => 'UPDATE' . ($columns === null ? '' : ' OF ' . implode(', ', self::setColumns($table, $columns))) . ' ON ' . $table . $when($only('old', 'new'), $changed),
                'deleted' => 'DELETE ON ' . $table . $when($only('old')),
            ];
            if ($watch['inserts']) {
                $events['inserted'] = 'INSERT ON ' . $table . $when($only('new'));
            }
            foreach ($events as $suffix => $event) {
                $statements[] = 'CREATE TRIGGER IF NOT EXISTS ' . $in . 'app_table_changes_' . $table . '_' . $suffix . ' AFTER ' . $event . ' ' . $count;
            }
        }

        return $statements;
    }

    /**
     * Whether the statement reads only the counted rows of `$table`, which for a table without `only`
     * is every statement. Each place that names such a table has to ask for the counted value, so a
     * statement that reads another row beside it is covered by no count.
     */
    public static function readsOnlyCountedRows(string $table, string $statement): bool
    {
        $only = self::MAIN[$table]['only'] ?? null;
        if ($only === null) {
            return true;
        }
        $asked = 0;
        foreach (array_slice($only, 1) as $value) {
            $asked += substr_count($statement, $only[0] . " = '" . $value . "'");
        }

        return $asked > 0 && substr_count($statement, $table) === $asked && substr_count($statement, $only[0]) === $asked;
    }

    /**
     * The condition that the row `$row`, `old` or `new`, is one `$only` counts: its column, the
     * first of `$only`, holds one of the values after it. One value is compared with `=`, as the
     * triggers of a table that counted one row were written.
     *
     * @param non-empty-list<string> $only
     */
    private static function onlySql(string $row, array $only): string
    {
        $values = array_slice($only, 1);

        return count($values) === 1
            ? $row . '.' . $only[0] . " = '" . $values[0] . "'"
            : $row . '.' . $only[0] . " IN ('" . implode("', '", $values) . "')";
    }

    /**
     * The columns an update sets to change `$columns`: each column itself, or for a generated
     * column the columns it is computed from, because an update names only stored columns.
     *
     * @param list<string> $columns
     * @return list<string>
     */
    private static function setColumns(string $table, array $columns): array
    {
        $set = [];
        foreach ($columns as $column) {
            foreach (self::GENERATED[$table][$column] ?? [$column] as $stored) {
                $set[$stored] = true;
            }
        }

        return array_keys($set);
    }
}
