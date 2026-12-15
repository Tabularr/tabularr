<?php

declare(strict_types=1);

namespace App\Core\Database;

use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;

/**
 * Keeps a database that comes back from a backup, or is built new, from issuing an id again.
 *
 * Every main table with AUTOINCREMENT numbers its rows from `sqlite_sequence`, and that row comes
 * back with the database. runtime.db is not in a backup, so its rows keep the ids the replaced
 * database gave out after the backup was taken. A new job would take the number of a run whose
 * files and log runtime.db still holds, and a new file the number of another file's caches. So
 * whatever lands raises each sequence to at least the highest id runtime.db holds for that table,
 * and to the replaced database's own sequence when that can still be read.
 *
 * Raising was chosen over deleting the runtime rows whose ids the incoming database lacks. The
 * rows of every run the backup holds belong to that run, because ids are never issued twice on
 * one install, so they stay readable. Rows of ids the backup never had become unreachable and
 * age out as any runtime row does. Nothing is deleted on the way, and a new id is fresh to
 * runtime.db, to the caches keyed by ids, and to a webhook a service holds with an old id in it.
 *
 * {@see RUNTIME_REFERENCES} lists every runtime column that holds an id of the main database, and
 * {@see NOT_MAIN_IDS} every other `_id` column. IdSequenceFloorTest holds the runtime schema to
 * the two lists.
 */
final class IdSequenceFloor
{
    /**
     * Each main table, and the runtime columns that hold its ids, by runtime table.
     *
     * @var array<string, array<string, list<string>>>
     */
    public const array RUNTIME_REFERENCES = [
        'jobs' => [
            'events'                            => ['job_id'],
            'job_data_groups'                   => ['job_id'],
            'job_file_reasons'                  => ['job_id'],
            'job_files'                         => ['job_id'],
            'job_listed_files'                  => ['job_id'],
            'job_logs'                          => ['job_id'],
            'mediamanager_rescan_hold_runs'     => ['job_id'],
            'metadataprovider_calibration_runs' => ['job_id'],
            'scan_joins'                        => ['job_id'],
            'scan_watch_intake_reads'           => ['job_id'],
            'trigger_receipts'                  => ['job_id'],
        ],
        'media_files' => [
            'cache_embedded_subtitle_analyses' => ['media_file_id'],
            'cache_speech_checks'              => ['media_file_id'],
            'cache_speech_profiles'            => ['media_file_id'],
            'cache_subtitle_timing_comparisons' => ['video_file_id'],
            'job_files'                        => ['media_file_id', 'new_media_file_id'],
            'job_listed_files'                 => ['media_file_id'],
            'media_file_owed_speech_profiles'  => ['media_file_id'],
            'media_file_owed_track_listings'   => ['media_file_id'],
            'mediaserver_file_absences'        => ['media_file_id'],
            'mediaserver_owed_reads'           => ['media_file_id'],
            'media_subtitle_requests'          => ['media_file_id'],
        ],
        'media_items' => [
            'scan_owed_handovers' => ['from_item_id', 'to_item_id'],
        ],
        'media_new_subtitles' => [
            'cache_new_subtitle_alerts'    => ['new_subtitle_id'],
            'cache_speech_checks'          => ['new_subtitle_id'],
            'media_subtitle_requests'      => ['new_subtitle_id'],
            'media_subtitle_download_asks' => ['new_subtitle_id'],
        ],
        'media_titles' => [
            'mediaserver_title_absences'           => ['media_title_id'],
            'metadataprovider_calibration_results' => ['media_title_id'],
            'metadataprovider_match_attempts'      => ['media_title_id'],
            'metadataprovider_match_candidates'    => ['media_title_id'],
            'metadataprovider_owed_fetches'        => ['media_title_id'],
            'mediaserver_provider_requests'               => ['title_id'],
            'mediaserver_order_reads'                         => ['media_title_id'],
            'mediaserver_order_follow_ups'                    => ['media_title_id'],
            'mediaserver_plexmatch_no_lines'                  => ['media_title_id'],
            'cache_title_set_positions'                       => ['title_id'],
            'title_tag_changes'                               => ['media_title_id'],
        ],
        'tags' => [
            'title_tag_changes' => ['tag_id'],
        ],
        'libraries' => [
            'cache_library_statistics'   => ['library_id'],
            'mediamanager_library_fills' => ['library_id'],
            'mediaserver_library_fills'  => ['library_id'],
            'mediaserver_library_fill_tries' => ['library_id'],
        ],
        'connections' => [
            'title_tag_changes'                    => ['via_connection_id'],
            'mediamanager_artist_folders'          => ['connection_id'],
            'mediamanager_library_fills'           => ['connection_id'],
            'mediamanager_read_paces'              => ['connection_id'],
            'mediaserver_file_absences'            => ['connection_id'],
            'mediaserver_library_fills'            => ['connection_id'],
            'mediaserver_library_fill_tries'       => ['connection_id'],
            'mediaserver_owed_reads'               => ['connection_id'],
            'mediaserver_title_absences'           => ['connection_id'],
            'metadataprovider_conversion_absences' => ['connection_id'],
            'metadataprovider_match_attempts'      => ['connection_id'],
            'metadataprovider_match_candidates'    => ['connection_id'],
            'metadataprovider_owed_fetches'        => ['connection_id'],
            'metadataprovider_passes'              => ['connection_id'],
            'mediaserver_order_reads'                  => ['connection_id'],
            'mediaserver_order_listings'               => ['connection_id'],
            'mediaserver_order_follow_ups'             => ['connection_id'],
            'mediaserver_same_show_checks'             => ['connection_id'],
            'mediaserver_plexmatch_no_lines'           => ['connection_id'],
        ],
        'triggers' => [
            'trigger_receipts' => ['trigger_id'],
            'trigger_refusals' => ['trigger_id'],
        ],
        'notification_targets' => [
            'notification_deliveries' => ['target_id'],
        ],
    ];

    /**
     * Runtime columns that hold a list of main ids as a JSON array, by main table.
     *
     * @var array<string, array<string, string>>
     */
    public const array RUNTIME_JSON_REFERENCES = [
        'media_files' => ['job_files' => 'output_media_file_ids_json'],
    ];

    /**
     * Every other runtime column named like an id, and why it is not one of the main database.
     *
     * @var array<string, string>
     */
    public const array NOT_MAIN_IDS = [
        'job_listed_files.reason_id'                 => 'Numbers the reasons within one run, beside its job_id.',
        'job_file_reasons.reason_id'                 => 'Numbers the reasons within one run, beside its job_id.',
        'job_listed_files.job_file_id'               => 'A row of runtime job_files.',
        'job_listed_files.unit_id'                   => 'A unit row of runtime job_data_groups.',
        'job_files.data_group_id'                    => 'A row of runtime job_data_groups.',
        'mediamanager_artist_folders.remote_artist_id' => 'An ID at Lidarr.',
        'mediaserver_owed_reads.remote_library_id'   => 'An ID at the media server.',
        'mediaserver_provider_requests.asked_id'            => 'The ID Plex asked by, such as a GUID or the key of an item, kept as text for the list.',
        'mediaserver_provider_requests.server_id'           => 'The ID a Plex server gave itself when it asked the provider.',
        'metadataprovider_calibration_results.run_id' => 'A row of runtime metadataprovider_calibration_runs.',
        'metadataprovider_calibration_results.truth_id' => 'An ID at the metadata provider.',
        'metadataprovider_calibration_results.source_answer_id' => 'An ID at the metadata provider.',
        'metadataprovider_calibration_results.top_id' => 'An ID at the metadata provider.',
        'notification_deliveries.message_id'         => 'A random text ID a receiver reads.',
        'cache_speech_checks.unique_id'              => 'The unique ID a video file gives one of its subtitle tracks.',
        'metadataprovider_match_attempts.provider_id' => 'An ID at the metadata provider.',
        'metadataprovider_match_candidates.provider_id' => 'An ID at the metadata provider.',
        'notification_deliveries.event_id'           => 'A text ID the notification carries.',
        'mediaserver_order_reads.server_id'              => 'The ID a Plex server gave itself.',
        'mediaserver_order_reads.remote_ids'             => 'The IDs of the show at the media server, kept as text.',
        'mediaserver_order_listings.metadata_id'         => 'An ID at the metadata service of Plex.',
        'mediaserver_order_listings.order_id'            => 'The name of an order Plex offers, such as tvdbAiring.',
        'mediaserver_order_follow_ups.server_id'         => 'The ID a media server gave itself.',
        'mediaserver_same_show_checks.remote_id'         => 'The ID of an item at the media server, kept as text.',
        'mediaserver_same_show_checks.ids'               => 'The IDs of the show at its metadata providers, kept as text.',
        'cache_folder_view_dirs.view_id'                   => 'A row of runtime cache_folder_views.',
        'cache_folder_view_members.view_id'                => 'A row of runtime cache_folder_views.',
        'cache_folder_view_members.dir_id'                 => 'A row of runtime cache_folder_view_dirs.',
        'cache_folder_view_members.file_id'                => 'A file of the database a kept Folder view was built from, which a restore never reads, because the restored change journal has a new token and the view is built again.',
        'cache_flat_order_files.order_id'                  => 'A row of runtime cache_flat_orders.',
        'cache_flat_order_files.file_id'                   => 'A file of the database a kept Flat view order was built from, which a restore never reads, because the restored change journal has a new token and the order is built again.',
        'cache_title_set_positions.set_id'               => 'A row of runtime cache_title_sets.',
        'cache_query_set_keys.set_id'                      => 'A row of runtime cache_query_sets.',
        'cache_query_set_groups.set_id'                    => 'A row of runtime cache_query_sets.',
        'cache_query_set_groups.media_title_id'            => 'A title of the database a stored match set was built from, which a restore never reads, because the restored change journal has a new token and the set is built again.',
        'cache_query_set_folders.set_id'                   => 'A row of runtime cache_query_sets.',
    ];

    private function __construct() {}

    /**
     * The highest id the runtime schema holds for each main table, read through `$schema`.
     *
     * A table or column the runtime schema lacks is passed by, so an older runtime.db answers what
     * it has. A table with no rows answers nothing.
     *
     * @return Result<array<string, int>>
     */
    public static function runtimeCeilings(SqliteConnection $db, string $schema): Result
    {
        $columns = self::columnsOf($db, $schema);
        if ($columns === null) {
            return Result::databaseFailure('Could not read the tables of ' . $schema . ': ' . $db->lastErrorMsg())
                ->withCategory(LogCategory::forClass(self::class));
        }

        $ceilings = [];
        foreach (self::RUNTIME_REFERENCES as $mainTable => $references) {
            foreach ($references as $table => $names) {
                foreach ($names as $column) {
                    if (!isset($columns[$table][$column])) {
                        continue;
                    }
                    /* sql-identifier: the table and column are this class's constants, quoted */
                    $sql = 'SELECT MAX(' . SqlIdentifier::quote($column) . ') FROM ' . SqlIdentifier::quote($schema . '.' . $table);
                    $highest = self::single($db, $sql);
                    if ($highest === null) {
                        return self::readFailure($db, $schema . '.' . $table);
                    }
                    $ceilings[$mainTable] = max($ceilings[$mainTable] ?? 0, $highest);
                }
            }
        }
        foreach (self::RUNTIME_JSON_REFERENCES as $mainTable => $references) {
            foreach ($references as $table => $column) {
                if (!isset($columns[$table][$column])) {
                    continue;
                }
                $quoted = SqlIdentifier::quote($column);
                /* sql-identifier: the table and column are this class's constants, quoted */
                $sql = 'SELECT MAX(CAST(item.value AS INTEGER)) FROM ' . SqlIdentifier::quote($schema . '.' . $table) . ' AS owner, '
                    . 'json_each(owner.' . $quoted . ') AS item WHERE json_valid(owner.' . $quoted . ')';
                $highest = self::single($db, $sql);
                if ($highest === null) {
                    return self::readFailure($db, $schema . '.' . $table);
                }
                $ceilings[$mainTable] = max($ceilings[$mainTable] ?? 0, $highest);
            }
        }

        return Result::successWithArray(
            array_filter($ceilings, static fn(int $id): bool => $id > 0),
            'Read the highest IDs runtime.db holds.',
            LogLevel::Debug,
        )->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Each table's sequence in `$schema`, as `sqlite_sequence` holds it. A database with no
     * AUTOINCREMENT row yet answers an empty list.
     *
     * @return Result<array<string, int>>
     */
    public static function sequences(SqliteConnection $db, string $schema = 'main'): Result
    {
        if (!isset(self::tablesOf($db, $schema)['sqlite_sequence'])) {
            return Result::successWithArray([], 'No sequence was issued yet.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }
        /* sql-identifier: the schema is the caller's literal, quoted */
        $rows = $db->query('SELECT name, seq FROM ' . SqlIdentifier::quote($schema . '.sqlite_sequence'));
        if ($rows === false) {
            return self::readFailure($db, $schema . '.sqlite_sequence');
        }
        $sequences = [];
        while ($row = $rows->fetchArray(SQLITE3_ASSOC)) {
            $name = $row['name'] ?? null;
            $seq = $row['seq'] ?? null;
            if (is_string($name) && is_int($seq)) {
                $sequences[$name] = max($sequences[$name] ?? 0, $seq);
            }
        }
        $rows->finalize();

        return Result::successWithArray($sequences, 'Read the sequences.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * Raises each table's sequence in the main schema of `$db` to at least its floor.
     *
     * Only a table that exists there and numbers its rows with AUTOINCREMENT is raised. A floor
     * below the sequence it has changes nothing. The caller holds the transaction.
     *
     * @param array<string, int> $floors By table name.
     * @return Result<array<string, int>> The sequences that were raised, to their new value.
     */
    public static function raise(SqliteConnection $db, array $floors): Result
    {
        $tables = self::tablesOf($db, 'main');
        $current = self::sequences($db);
        if ($current->isFailure()) {
            return $current;
        }
        $sequences = $current->getValue();

        $raised = [];
        foreach ($floors as $table => $floor) {
            $sql = $tables[$table] ?? '';
            if ($floor <= ($sequences[$table] ?? 0) || stripos($sql, 'AUTOINCREMENT') === false) {
                continue;
            }
            $written = isset($sequences[$table])
                ? self::write($db, 'UPDATE sqlite_sequence SET seq = :seq WHERE name = :name', $table, $floor)
                : self::write($db, 'INSERT INTO sqlite_sequence (name, seq) VALUES (:name, :seq)', $table, $floor);
            if ($written->isFailure()) {
                return $written;
            }
            $raised[$table] = $floor;
        }

        return Result::successWithArray($raised, 'Raised ' . count($raised) . ' sequence(s).', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The highest value for each table across the lists.
     *
     * @param array<string, int> ...$lists
     * @return array<string, int>
     */
    public static function highest(array ...$lists): array
    {
        $highest = [];
        foreach ($lists as $list) {
            foreach ($list as $table => $id) {
                $highest[$table] = max($highest[$table] ?? 0, $id);
            }
        }

        return $highest;
    }

    /**
     * The tables of `$schema`, with the SQL that made each.
     *
     * @return array<string, string>
     */
    private static function tablesOf(SqliteConnection $db, string $schema): array
    {
        /* sql-identifier: the schema is the caller's literal, quoted */
        $rows = $db->query("SELECT name, sql FROM " . SqlIdentifier::quote($schema . '.sqlite_master') . " WHERE type = 'table'");
        if ($rows === false) {
            return [];
        }
        $tables = [];
        while ($row = $rows->fetchArray(SQLITE3_ASSOC)) {
            if (is_string($row['name'] ?? null)) {
                $tables[$row['name']] = is_string($row['sql'] ?? null) ? $row['sql'] : '';
            }
        }
        $rows->finalize();

        return $tables;
    }

    /**
     * The columns of every table of `$schema` that a reference names, or null when the schema
     * cannot be read.
     *
     * @return array<string, array<string, true>>|null
     */
    private static function columnsOf(SqliteConnection $db, string $schema): ?array
    {
        /* sql-identifier: the schema is the caller's literal, quoted */
        if ($db->query('SELECT 1 FROM ' . SqlIdentifier::quote($schema . '.sqlite_master') . ' LIMIT 1') === false) {
            return null;
        }
        $wanted = array_keys(array_merge(array_merge(...array_values(self::RUNTIME_REFERENCES)), ...array_values(self::RUNTIME_JSON_REFERENCES)));
        $tables = self::tablesOf($db, $schema);
        $columns = [];
        foreach ($wanted as $table) {
            if (!isset($tables[$table])) {
                continue;
            }
            /* sql-identifier: the schema and table are constants, quoted */
            $rows = $db->query('PRAGMA ' . SqlIdentifier::quote($schema) . '.table_info(' . SqlIdentifier::quote($table) . ')');
            if ($rows === false) {
                return null;
            }
            while ($row = $rows->fetchArray(SQLITE3_ASSOC)) {
                if (is_string($row['name'] ?? null)) {
                    $columns[$table][$row['name']] = true;
                }
            }
            $rows->finalize();
        }

        return $columns;
    }

    /** The integer one read answers, 0 for NULL, or null when the read failed. */
    private static function single(SqliteConnection $db, string $sql): ?int
    {
        /* sql-identifier: the callers build it from this class's constants, quoted */
        $rows = $db->query($sql);
        if ($rows === false) {
            return null;
        }
        $row = $rows->fetchArray(SQLITE3_NUM);
        $rows->finalize();
        $value = is_array($row) ? ($row[0] ?? null) : null;

        return is_int($value) ? $value : (is_numeric($value) ? (int) $value : 0);
    }

    /** @return Result<null> */
    private static function write(SqliteConnection $db, string $sql, string $table, int $seq): Result
    {
        /* sql-identifier: the caller's literal statement over sqlite_sequence */
        $statement = $db->prepare($sql);
        if ($statement === false) {
            return Result::databaseFailure('Could not prepare the sequence write: ' . $db->lastErrorMsg())
                ->withCategory(LogCategory::forClass(self::class));
        }
        $statement->bindValue(':name', $table, SQLITE3_TEXT);
        $statement->bindValue(':seq', $seq, SQLITE3_INTEGER);
        $written = $statement->execute() !== false;
        $statement->close();
        if (!$written) {
            return Result::databaseFailure('Could not raise the sequence of ' . $table . ': ' . $db->lastErrorMsg())
                ->withCategory(LogCategory::forClass(self::class));
        }

        return Result::success('Sequence raised.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /** @return Result<never> */
    private static function readFailure(SqliteConnection $db, string $what): Result
    {
        return Result::databaseFailure('Could not read ' . $what . ': ' . $db->lastErrorMsg())
            ->withCategory(LogCategory::forClass(self::class));
    }
}
