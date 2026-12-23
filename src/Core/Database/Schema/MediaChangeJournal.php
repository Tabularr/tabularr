<?php

declare(strict_types=1);

namespace App\Core\Database\Schema;

use App\Core\Database\MediaInfoTrackFigures;

/**
 * The `media_changes` table of the main database, where triggers write the id of each file,
 * media item, and title whose row changes in a way a Folder view's filter can read, and of each
 * file whose general MediaInfo row or a video, audio, or text track is added, changed, or removed,
 * so a count kept of a view is brought up to date from the files that changed since, rather than
 * counted again, see {@see \App\Web\Query\KeptFolderViews}. A scan writes a file's MediaInfo rows
 * after the file's own row, so their inserts write the file too.
 *
 * Each row names one changed row by its kind, {@see FILE}, {@see ITEM}, or {@see TITLE}, and its id,
 * and rows are numbered by an AUTOINCREMENT sequence, so a reader that applied the rows up to one
 * number reads only the rows after it. An update writes a row only when it gives one of the table's
 * listed columns a new value, so a scan that writes a file with the values it holds writes none,
 * and a delete writes the id it removes. A new file writes no row, because media_files counts its
 * ids by its own AUTOINCREMENT sequence and a reader takes every file above the highest id it saw;
 * no trigger on its inserts keeps each insert from taking a statement journal, see
 * {@see TableChangeCounts}. A new media item or title changes no file until a file names it, which
 * writes a row of that file, while a new link from a media item to an entry writes the item's id.
 *
 * `media_change_marks` holds the highest number pruned, so a reader that applied fewer
 * rows than that knows rows it needed are gone and counts its view again. It also holds a random
 * token, which a reader keeps beside what it applied. A restore brings back other files without a
 * row for any of them, so `App\Backup\RestoreSettlement` gives the restored file a new token
 * with {@see RENEW_TOKEN}, and a backup from before the journal gets a token of its own when the
 * journal is created, so either way a reader finds a token it did not keep and counts its view
 * again.
 *
 * SQLite refuses to drop a column a trigger names, so a migration step that drops one of the
 * listed columns drops that table's journal triggers first and creates them again afterwards
 * without the column, while renaming a column rewrites the triggers by itself.
 */
final class MediaChangeJournal
{
    /** Gives the journal a new token, which a restore does so no reader keeps what it applied before. */
    public const string RENEW_TOKEN = 'UPDATE media_change_marks SET token = lower(hex(randomblob(16))) WHERE id = 1';

    /** A row of `media_files`, named by its id. */
    public const int FILE = 0;

    /** A row of `media_items`, whose files are those that name it. */
    public const int ITEM = 1;

    /** A row of `media_titles`, whose files are those of its media items. */
    public const int TITLE = 2;

    /**
     * The tables whose changes are written: for each, the kind and the column naming the row, the
     * columns whose new value writes a row, and whether an insert writes one. A filter that reads
     * another column of these tables is not kept by the journal.
     *
     * @var array<string, array{kind: int, key: string, columns: list<string>, inserts: bool}>
     */
    public const array TABLES = [
        'media_files' => [
            'kind' => self::FILE,
            'key' => 'id',
            'columns' => ['id', 'media_item_id', 'library_id', 'file_path', 'filename', 'file_extension', 'file_size', 'file_mtime', 'edge_hash', 'deleted_at', 'deleted_reason', 'created_at'],
            'inserts' => false,
        ],
        'media_items' => [
            'kind' => self::ITEM,
            'key' => 'id',
            'columns' => ['id', 'media_title_id', 'part_number', 'kind', 'created_at', 'extra_key'],
            'inserts' => false,
        ],
        'media_titles' => [
            'kind' => self::TITLE,
            'key' => 'id',
            'columns' => ['id', 'title', 'title_normalized', 'title_path', 'release_year', 'tvdb_id', 'tmdb_id', 'imdb_id', 'tvmaze_id', 'kind', 'created_at', 'artist', 'musicbrainz_artist_id', 'musicbrainz_release_group_id', 'musicbrainz_release_id', 'added_at'],
            'inserts' => false,
        ],
        'media_entry_items' => [
            'kind' => self::ITEM,
            'key' => 'media_item_id',
            'columns' => ['media_entry_id', 'media_item_id', 'media_title_id', 'position', 'created_at'],
            'inserts' => true,
        ],
        'mediainfo_general_tracks' => [
            'kind' => self::FILE,
            'key' => 'media_file_id',
            'columns' => ['media_file_id', 'source_mtime', 'source_size', 'mediainfo_version', 'unique_id', 'video_count', 'audio_count', 'text_count', 'image_count', 'menu_count', 'other_count', 'file_extension', 'format', 'format_version', 'format_profile', 'codec_id', 'codec_id_compatible', 'file_size', 'duration', 'overall_bit_rate_mode', 'overall_bit_rate', 'frame_rate', 'frame_count', 'stream_size', 'header_size', 'data_size', 'footer_size', 'is_streamable', 'title', 'encoded_date', 'tagged_date', 'encoded_application', 'encoded_application_name', 'encoded_application_version', 'encoded_library', 'encoded_library_name', 'extra_json', 'misc_json', 'derivation_version', 'waits_for_read'],
            'inserts' => true,
        ],
        'mediainfo_video_tracks' => [
            'kind' => self::FILE,
            'key' => 'media_file_id',
            'columns' => ['id', 'media_file_id', 'stream_order', 'stream_kind_order', 'track_id', 'unique_id', 'format', 'format_profile', 'format_level', 'format_tier', 'hdr_format', 'hdr_format_compatibility', 'hdr_format_profile', 'hdr_format_version', 'hdr_format_level', 'hdr_format_settings', 'format_settings_cabac', 'format_settings_ref_frames', 'format_settings_slice_count', 'codec_id', 'duration', 'bit_rate', 'width', 'height', 'sampled_width', 'sampled_height', 'pixel_aspect_ratio', 'display_aspect_ratio', 'rotation', 'frame_rate_mode', 'frame_rate', 'frame_rate_num', 'frame_rate_den', 'frame_count', 'color_space', 'chroma_subsampling', 'chroma_subsampling_position', 'bit_depth', 'compression_mode', 'scan_type', 'delay', 'delay_source', 'stream_size', 'title', 'encoded_library', 'encoded_library_name', 'encoded_library_version', 'language', 'language_normalized', 'encoded_date', 'tagged_date', 'default', 'forced', 'colour_range', 'colour_range_source', 'colour_description_present', 'colour_description_present_source', 'colour_primaries', 'colour_primaries_source', 'transfer_characteristics', 'transfer_characteristics_source', 'matrix_coefficients', 'matrix_coefficients_source', 'extra_json', 'misc_json', 'encoded_library_settings_id', 'bit_rate_mode', 'bit_rate_maximum', 'bit_rate_nominal', 'buffer_size', 'frame_rate_mode_original', 'frame_rate_original', 'stored_width', 'stored_height', 'format_settings_gop', 'bit_rate_figure', 'bit_rate_figure_source'],
            'inserts' => true,
        ],
        'mediainfo_audio_tracks' => [
            'kind' => self::FILE,
            'key' => 'media_file_id',
            'columns' => ['id', 'media_file_id', 'stream_order', 'stream_kind_order', 'track_id', 'unique_id', 'format', 'format_commercial_if_any', 'format_version', 'format_profile', 'format_settings_mode', 'format_settings_sbr', 'format_settings_endianness', 'format_additional_features', 'codec_id', 'duration', 'bit_rate_mode', 'bit_rate', 'bit_rate_nominal', 'bit_rate_maximum', 'channels', 'channel_positions', 'channel_layout', 'samples_per_frame', 'sampling_rate', 'sampling_count', 'frame_rate', 'frame_count', 'bit_depth', 'compression_mode', 'delay', 'delay_source', 'video_delay', 'stream_size', 'title', 'encoded_library', 'language', 'language_normalized', 'service_kind', 'encoded_date', 'tagged_date', 'default', 'forced', 'extra_json', 'has_replay_gain', 'misc_json', 'bit_rate_minimum', 'encoded_library_settings_id'],
            'inserts' => true,
        ],
        'mediainfo_text_tracks' => [
            'kind' => self::FILE,
            'key' => 'media_file_id',
            'columns' => ['id', 'media_file_id', 'stream_order', 'stream_kind_order', 'track_id', 'unique_id', 'format', 'codec_id', 'duration', 'bit_rate', 'frame_rate', 'frame_count', 'element_count', 'compression_mode', 'stream_size', 'title', 'language', 'language_normalized', 'service_kind', 'default', 'forced', 'extra_json', 'misc_json'],
            'inserts' => true,
        ],
    ];

    /**
     * The tables that hold one row a file, worked out from the file's MediaInfo rows and written in the
     * transaction of each write of them, so the triggers of {@see TABLES} write the file's ID beside
     * every change of such a row. A filter or a sort that reads a file's own row of one is kept as one
     * that reads the MediaInfo rows is, without a trigger of its own.
     *
     * @var list<string>
     */
    public const array FOLLOWS_A_FILES_MEDIAINFO = [MediaInfoTrackFigures::TABLE];

    /**
     * The statements that create the journal, its pruned mark, and the triggers of every table in
     * `$tables`, in the shape of {@see TABLES}. Each can run again and then changes nothing.
     *
     * @param array<string, array{kind: int, key: string, columns: list<string>, inserts: bool}> $tables
     * @return list<string>
     */
    public static function statements(array $tables = self::TABLES): array
    {
        $statements = [
            'CREATE TABLE IF NOT EXISTS media_changes (
                seq    INTEGER PRIMARY KEY AUTOINCREMENT,
                kind   INTEGER NOT NULL,
                ref_id INTEGER NOT NULL
            )',
            'CREATE TABLE IF NOT EXISTS media_change_marks (
                id      INTEGER PRIMARY KEY CHECK (id = 1),
                through INTEGER NOT NULL,
                token   TEXT    NOT NULL
            )',
            'INSERT OR IGNORE INTO media_change_marks (id, through, token) VALUES (1, 0, lower(hex(randomblob(16))))',
        ];
        foreach ($tables as $table => $spec) {
            $kind = $spec['kind'];
            $key = $spec['key'];
            // A track's `default` column is a keyword, so every column is quoted.
            $changed = implode(' OR ', array_map(static fn(string $column): string => "OLD.\"{$column}\" IS NOT NEW.\"{$column}\"", $spec['columns']));
            $columns = implode(', ', array_map(static fn(string $column): string => "\"{$column}\"", $spec['columns']));
            $statements[] = "CREATE TRIGGER IF NOT EXISTS media_changes_{$table}_updated AFTER UPDATE OF {$columns} ON {$table}
                WHEN {$changed}
                BEGIN
                    INSERT INTO media_changes (kind, ref_id) SELECT {$kind}, NEW.{$key} WHERE NEW.{$key} IS NOT NULL;
                    INSERT INTO media_changes (kind, ref_id) SELECT {$kind}, OLD.{$key} WHERE OLD.{$key} IS NOT NULL AND OLD.{$key} IS NOT NEW.{$key};
                END";
            $statements[] = "CREATE TRIGGER IF NOT EXISTS media_changes_{$table}_deleted AFTER DELETE ON {$table}
                WHEN OLD.{$key} IS NOT NULL
                BEGIN
                    INSERT INTO media_changes (kind, ref_id) VALUES ({$kind}, OLD.{$key});
                END";
            if ($spec['inserts']) {
                $statements[] = "CREATE TRIGGER IF NOT EXISTS media_changes_{$table}_inserted AFTER INSERT ON {$table}
                    WHEN NEW.{$key} IS NOT NULL
                    BEGIN
                        INSERT INTO media_changes (kind, ref_id) VALUES ({$kind}, NEW.{$key});
                    END";
            }
        }

        return $statements;
    }
}
