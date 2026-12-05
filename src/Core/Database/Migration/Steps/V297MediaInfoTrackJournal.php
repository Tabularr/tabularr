<?php

declare(strict_types=1);

namespace App\Core\Database\Migration\Steps;

use App\Core\Database\Migration\MigrationStep;
use App\Core\Database\Schema\MediaChangeJournal;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;

/**
 * v296 to v297: adds the triggers that write to `media_changes` the id of each file whose video,
 * audio, or text track is added, changed, or removed, so a Folder view whose filter reads one of
 * those tracks, such as one of the 4K files, is kept across the writes of a scan that reads
 * MediaInfo rather than counted again after each one, see {@see MediaChangeJournal}.
 *
 * The step adds nine triggers and changes no row, so it takes a moment on any library. Each
 * statement can run again and then changes nothing, and one transaction covers them.
 */
final class V297MediaInfoTrackJournal implements MigrationStep
{
    /**
     * The tables this step writes triggers on, copied from the list {@see MediaChangeJournal} keeps when
     * the step shipped, so a later change to that list is made by a step of its own and never
     * changes this one.
     *
     * @var array<string, array{kind: int, key: string, columns: list<string>, inserts: bool}>
     */
    private const array TABLES = [
        'mediainfo_video_tracks' => [
            'kind' => 0,
            'key' => 'media_file_id',
            'columns' => ['id', 'media_file_id', 'stream_order', 'stream_kind_order', 'track_id', 'unique_id', 'format', 'format_profile', 'format_level', 'format_tier', 'hdr_format', 'hdr_format_compatibility', 'hdr_format_profile', 'hdr_format_version', 'hdr_format_level', 'hdr_format_settings', 'format_settings_cabac', 'format_settings_ref_frames', 'format_settings_slice_count', 'codec_id', 'duration', 'bit_rate', 'width', 'height', 'sampled_width', 'sampled_height', 'pixel_aspect_ratio', 'display_aspect_ratio', 'rotation', 'frame_rate_mode', 'frame_rate', 'frame_rate_num', 'frame_rate_den', 'frame_count', 'color_space', 'chroma_subsampling', 'chroma_subsampling_position', 'bit_depth', 'compression_mode', 'scan_type', 'delay', 'delay_source', 'stream_size', 'title', 'encoded_library', 'encoded_library_name', 'encoded_library_version', 'language', 'language_normalized', 'encoded_date', 'tagged_date', 'default', 'forced', 'colour_range', 'colour_range_source', 'colour_description_present', 'colour_description_present_source', 'colour_primaries', 'colour_primaries_source', 'transfer_characteristics', 'transfer_characteristics_source', 'matrix_coefficients', 'matrix_coefficients_source', 'extra_json', 'misc_json', 'encoded_library_settings_id', 'bit_rate_mode', 'bit_rate_maximum', 'bit_rate_nominal', 'buffer_size', 'frame_rate_mode_original', 'frame_rate_original', 'stored_width', 'stored_height', 'format_settings_gop'],
            'inserts' => true,
        ],
        'mediainfo_audio_tracks' => [
            'kind' => 0,
            'key' => 'media_file_id',
            'columns' => ['id', 'media_file_id', 'stream_order', 'stream_kind_order', 'track_id', 'unique_id', 'format', 'format_commercial_if_any', 'format_version', 'format_profile', 'format_settings_mode', 'format_settings_sbr', 'format_settings_endianness', 'format_additional_features', 'codec_id', 'duration', 'bit_rate_mode', 'bit_rate', 'bit_rate_nominal', 'bit_rate_maximum', 'channels', 'channel_positions', 'channel_layout', 'samples_per_frame', 'sampling_rate', 'sampling_count', 'frame_rate', 'frame_count', 'bit_depth', 'compression_mode', 'delay', 'delay_source', 'video_delay', 'stream_size', 'title', 'encoded_library', 'language', 'language_normalized', 'service_kind', 'encoded_date', 'tagged_date', 'default', 'forced', 'extra_json', 'has_replay_gain', 'misc_json', 'bit_rate_minimum', 'encoded_library_settings_id'],
            'inserts' => true,
        ],
        'mediainfo_text_tracks' => [
            'kind' => 0,
            'key' => 'media_file_id',
            'columns' => ['id', 'media_file_id', 'stream_order', 'stream_kind_order', 'track_id', 'unique_id', 'format', 'codec_id', 'duration', 'bit_rate', 'frame_rate', 'frame_count', 'element_count', 'compression_mode', 'stream_size', 'title', 'language', 'language_normalized', 'service_kind', 'default', 'forced', 'extra_json', 'misc_json'],
            'inserts' => true,
        ],
    ];

    public function targetVersion(): int
    {
        return 297;
    }

    public function describe(): string
    {
        return 'Writing down the files whose video, audio, or text tracks change, so a Folder view that reads them counts only what changed';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $category = LogCategory::forClass(self::class);
        if ($db->exec('BEGIN IMMEDIATE') === false) {
            return Result::databaseFailure('Could not begin transaction: ' . $db->lastErrorMsg())->withCategory($category);
        }
        foreach (MediaChangeJournal::statements(self::TABLES) as $sql) {
            /* sql-identifier: MediaChangeJournal::statements() builds its DDL from the constants it is given */
            if ($db->exec($sql) === false) {
                $error = $db->lastErrorMsg();
                $db->exec('ROLLBACK');

                return Result::databaseFailure('Could not add the journal of changed MediaInfo tracks: ' . $error)->withCategory($category);
            }
        }
        if ($db->exec('COMMIT') === false) {
            $error = $db->lastErrorMsg();
            $db->exec('ROLLBACK');

            return Result::databaseFailure('Could not commit transaction: ' . $error)->withCategory($category);
        }

        return Result::success('The journal of changed MediaInfo tracks is ready.', LogLevel::Debug)->withCategory($category);
    }
}
