<?php

declare(strict_types=1);

namespace App\MediaTable\Fields;

use App\Core\Database\SharedStrings;

/**
 * The physical column behind each media table field, for the fields whose column is not
 * spelled like the field.
 *
 * A field key such as `general.extra` is what presets, tag rules, sort links and filter
 * URLs store, so it never changes. A column rename adds one entry here, keyed by the
 * table that holds the column, and every SQL generator reads the new name through
 * {@see MediaColumnReferenceCatalog::physicalColumn()}. A field absent here reads the column
 * its key names.
 *
 * `MediaFieldColumnsTest` fails when an entry, or a field without one, names a column the
 * current schema does not have. See docs/DATABASE.md "Schema and migrations", session 1A.
 *
 * A `summary_id` or `encoded_library_settings_id` column holds a {@see SharedStrings} id,
 * which {@see MediaColumnReferenceCatalog::fieldValueSql()} and {@see valueSql()} read as
 * the string.
 */
final class MediaFieldColumns
{
    /**
     * Table, then field key, then the column holding that field's value.
     *
     * @var array<string, array<string, string>>
     */
    private const array COLUMNS = [
        // The File Type field names the type of the extension this column holds, and the folder
        // fields name parts of the path this column holds.
        'media_files' => [
            'file_type'   => 'file_extension',
            'folder_name' => 'file_path',
            'folder_path' => 'file_path',
            'root_dir'    => 'file_path',
            'library_folder' => 'file_path',
        ],
        'media_title_details' => [
            'genres'    => 'genres_json',
            'sub_type'  => 'release_kind',
            'countries' => 'countries_json',
            'summary'   => 'summary_id',
            'metadata_choices' => 'metadata_choices_json',
            'metadata_sources' => 'metadata_sources_json',
        ],
        'media_volumes' => [
            'summary' => 'summary_id',
        ],
        'media_entries' => [
            'summary' => 'summary_id',
        ],
        'mediainfo_general_tracks' => [
            'extra' => 'extra_json',
            'misc'  => 'misc_json',
        ],
        'mediainfo_video_tracks' => [
            'extra'                    => 'extra_json',
            'misc'                     => 'misc_json',
            'encoded_library_settings' => 'encoded_library_settings_id',
            // The Bitrate column shows, sorts, and filters by the figure Find Low Bitrate for
            // Resolution compares, which \App\MediaInfo\VideoBitrate stores beside MediaInfo's own.
            'bit_rate'                 => 'bit_rate_figure',
        ],
        'mediainfo_audio_tracks' => [
            'extra'                    => 'extra_json',
            'misc'                     => 'misc_json',
            'encoded_library_settings' => 'encoded_library_settings_id',
        ],
        'mediainfo_text_tracks' => [
            'extra' => 'extra_json',
            'misc'  => 'misc_json',
        ],
        'mediamanager_titles' => [
            'genres'   => 'genres_json',
            'tags'     => 'tags_json',
            'sub_type' => 'album_type',
            'summary'  => 'summary_id',
        ],
        'mediamanager_entries' => [
            'summary' => 'summary_id',
        ],
        'mediamanager_files' => [
            'languages' => 'languages_json',
        ],
        'mediaserver_titles' => [
            'genres'      => 'genres_json',
            'labels'      => 'labels_json',
            'collections' => 'collections_json',
            'summary'     => 'summary_id',
            // The server's own name for the order, where the column of this name is the app's.
            'episode_order' => 'remote_episode_order_name',
        ],
        'mediaserver_volumes' => [
            'summary' => 'summary_id',
        ],
        'mediaserver_entries' => [
            'summary' => 'summary_id',
        ],
        'metadataprovider_titles' => [
            'match_method'     => 'match_kind',
            'origin_countries' => 'origin_countries_json',
            'spoken_languages' => 'spoken_languages_json',
            'genres'           => 'genres_json',
            'summary'          => 'summary_id',
            'networks'             => 'networks_json',
            'production_countries' => 'production_countries_json',
            'airs_days'            => 'airs_days_json',
        ],
        'metadataprovider_volumes' => [
            'summary' => 'summary_id',
        ],
        'metadataprovider_entries' => [
            'summary'   => 'summary_id',
            'directors' => 'directors_json',
            'writers'   => 'writers_json',
        ],
        'metadataprovider_entry_matches' => [
            'proofs' => 'proofs_json',
        ],
        'nfo_files' => [
            'state' => 'status_json',
        ],
        'nfo_titles' => [
            'genres'     => 'genres_json',
            'countries'  => 'countries_json',
            'tags'       => 'tags_json',
            'languages'  => 'languages_json',
            'styles'     => 'styles_json',
            'collection' => 'collection_title',
            'summary'    => 'summary_id',
        ],
        'nfo_volumes' => [
            'season_number' => 'volume_number',
            'title'         => 'season_title',
            'summary'       => 'season_summary_id',
        ],
        'nfo_entries' => [
            'season_number'   => 'volume_number',
            'episode_number'  => 'entry_number',
            'display_season'  => 'display_volume_number',
            'display_episode' => 'display_entry_number',
            'summary'         => 'summary_id',
        ],
    ];

    /**
     * The fields whose column holds a JSON array of names, table then field.
     *
     * The table cell decodes them into a ' | '-joined list, a filter matches one element, and
     * the value picker offers the distinct elements. `MediaFieldColumnsTest` fails when a
     * catalog field reads a `*_json` column that no list here names.
     *
     * @var array<string, list<string>>
     */
    private const array JSON_NAME_LISTS = [
        'media_title_details'     => ['genres', 'countries', 'metadata_choices'],
        'mediamanager_titles'     => ['genres'],
        'mediamanager_files'      => ['languages'],
        'mediaserver_titles'      => ['genres', 'labels', 'collections'],
        'metadataprovider_titles' => ['origin_countries', 'spoken_languages', 'genres', 'networks', 'production_countries', 'airs_days'],
        'metadataprovider_entries' => ['directors', 'writers'],
        'metadataprovider_entry_matches' => ['proofs'],
        'nfo_files'               => ['state'],
        'nfo_titles'              => ['genres', 'countries', 'tags', 'languages', 'styles'],
    ];

    /**
     * The fields whose column holds a JSON array of remote ids, which the table cell maps to
     * names through a lookup of the row's connection type.
     *
     * @var array<string, list<string>>
     */
    private const array JSON_ID_LISTS = [
        'mediamanager_titles' => ['tags'],
    ];

    /**
     * The fields whose column holds a JSON object whose keys are the names, in the order they are
     * shown, such as the counts of `media_title_details.metadata_sources_json`. The cell shows the
     * keys as a list and a filter matches a key, and the values say nothing a person picks by.
     *
     * @var array<string, list<string>>
     */
    private const array JSON_NAME_KEYS = [
        'media_title_details' => ['metadata_sources'],
    ];

    /**
     * The fields whose column holds a JSON object of leftover tags, shown as the document.
     *
     * @var array<string, list<string>>
     */
    private const array JSON_DOCUMENTS = [
        'mediainfo_general_tracks' => ['extra', 'misc'],
        'mediainfo_video_tracks'   => ['extra', 'misc'],
        'mediainfo_audio_tracks'   => ['extra', 'misc'],
        'mediainfo_text_tracks'    => ['extra', 'misc'],
    ];

    /** Whether `$field` of `$table` holds a JSON array of names. */
    public static function holdsJsonNameList(string $table, string $field): bool
    {
        return in_array($field, self::JSON_NAME_LISTS[$table] ?? [], true);
    }

    /** Whether `$field` of `$table` holds a JSON object whose keys are names. */
    public static function holdsJsonNameKeys(string $table, string $field): bool
    {
        return in_array($field, self::JSON_NAME_KEYS[$table] ?? [], true);
    }

    /** Whether `$field` of `$table` holds a JSON array of remote ids. */
    public static function holdsJsonIdList(string $table, string $field): bool
    {
        return in_array($field, self::JSON_ID_LISTS[$table] ?? [], true);
    }

    /** Whether `$field` of `$table` holds a JSON object shown as the document. */
    public static function holdsJsonDocument(string $table, string $field): bool
    {
        return in_array($field, self::JSON_DOCUMENTS[$table] ?? [], true);
    }

    /** The column of `$table` that holds `$field`. */
    public static function column(string $table, string $field): string
    {
        return self::COLUMNS[$table][$field] ?? $field;
    }

    /**
     * The value of `$field` on the `$table` row aliased `$alias`, as an expression. A column
     * holding a shared string id reads the string it names.
     */
    public static function valueSql(string $table, string $field, string $alias): string
    {
        $column = self::column($table, $field);
        $qualified = $alias . '.' . $column;

        return SharedStrings::referenceKind($table, $column) === null ? $qualified : SharedStrings::valueSql($qualified);
    }
}
