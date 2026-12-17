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
 * v345 to v346: each video track stores the bitrate Tabularr reads for it beside MediaInfo's own,
 * `bit_rate_figure` in bits a second, and where it comes from, `bit_rate_figure_source`, null for
 * MediaInfo's own figure, as {@see \App\MediaInfo\VideoBitrate} works them out when a MediaInfo read
 * is stored. The Media Table's Bitrate column shows, sorts, and filters by the figure, and Find Low
 * Bitrate for Resolution compares it, so the two never differ, and a sort of every file reads one
 * stored value rather than working the figure out for each row.
 *
 * The step fills both for every stored track with this rule in SQL, which is the rule as it stands
 * at this step: the file's overall bitrate less the audio bitrates the file's own streams give,
 * where a Matroska file whose muxing application is not mkvmerge and one of whose tracks holds a
 * stream size kept another file's statistics tags, so its track bitrates are unknown but a constant
 * bitrate an audio stream's headers give; otherwise the track's own figure, the file's where the
 * track's lies more than 10% from it and the file has one picture stream, the stream's size over
 * its length, and the file's last. `V346VideoBitrateFiguresTest` holds it to the PHP rule.
 *
 * The journal of changed tracks names the two new columns, so a Folder view whose filter reads the
 * Bitrate column counts again the files whose figure changes, and every kept count is counted
 * again once, because the step changes what the column holds. A second run fills the same values.
 */
final class V346VideoBitrateFigures implements MigrationStep
{
    /** The video track rows that hold a picture, as `MainVideoStream::sqlCondition('pv')` read at this step. */
    private const string PICTURE = "(pv.width > 0 OR pv.height > 0) AND NOT (COALESCE(pv.extra_json, '') LIKE '%\"MIMETYPE\":\"image%' OR (UPPER(TRIM(COALESCE(pv.format, ''), ' ' || char(9) || char(10) || char(11) || char(13) || char(0))) IN ('JPEG', 'MJPEG', 'V_MJPEG', 'PNG', 'V_PNG', 'GIF', 'BMP', 'WEBP', '0X4D4A5047 \"MJPG\"', '0X4D504E47 \"MPNG\"') AND (COALESCE(pv.frame_count, 0) = 1 OR EXISTS (SELECT 1 FROM mediainfo_video_tracks _main_video_other WHERE _main_video_other.media_file_id = pv.media_file_id AND _main_video_other.id <> pv.id AND (NOT UPPER(TRIM(COALESCE(_main_video_other.format, ''), ' ' || char(9) || char(10) || char(11) || char(13) || char(0))) IN ('JPEG', 'MJPEG', 'V_MJPEG', 'PNG', 'V_PNG', 'GIF', 'BMP', 'WEBP', '0X4D4A5047 \"MJPG\"', '0X4D504E47 \"MPNG\"') OR COALESCE(_main_video_other.frame_count, 0) > COALESCE(pv.frame_count, 0))))))";

    /** PHP's trim(), lowercased, of the SQL value `%1$s`. */
    private const string TRIMMED = "lower(trim(COALESCE(%1\$s, ''), ' ' || char(9) || char(10) || char(11) || char(13) || char(0)))";

    /** Each file with a video track: its overall bitrate, whether it kept another file's statistics tags, its audio, and its picture streams. */
    private const string FILES = 'CREATE TEMP TABLE video_bitrate_files AS
        SELECT f.media_file_id, f.overall, f.copied,
               (SELECT COALESCE(SUM(CASE WHEN a.bit_rate > 0 AND (f.copied = 0 OR %3$s = \'cbr\') THEN a.bit_rate ELSE 0 END), 0)
                  FROM mediainfo_audio_tracks a WHERE a.media_file_id = f.media_file_id) AS audio,
               (SELECT COUNT(*) FROM mediainfo_video_tracks pv WHERE pv.media_file_id = f.media_file_id AND %4$s) AS pictures
          FROM (
            SELECT v.media_file_id,
                   COALESCE((SELECT g.overall_bit_rate FROM mediainfo_general_tracks g WHERE g.media_file_id = v.media_file_id), 0) AS overall,
                   CASE WHEN EXISTS (SELECT 1 FROM mediainfo_general_tracks g WHERE g.media_file_id = v.media_file_id AND %1$s = \'matroska\' AND substr(%2$s, 1, 8) <> \'mkvmerge\')
                         AND (EXISTS (SELECT 1 FROM mediainfo_video_tracks sv WHERE sv.media_file_id = v.media_file_id AND sv.stream_size > 0)
                           OR EXISTS (SELECT 1 FROM mediainfo_audio_tracks sa WHERE sa.media_file_id = v.media_file_id AND sa.stream_size > 0))
                        THEN 1 ELSE 0 END AS copied
              FROM (SELECT DISTINCT media_file_id FROM mediainfo_video_tracks) v
          ) f';

    /** The figure of the track under `t`, from its file's row under `f`, with `%1$s` the file's figure or NULL. */
    private const string FIGURE = 'CASE
            WHEN f.copied = 1 THEN %1$s
            WHEN t.bit_rate > 0 AND %1$s IS NOT NULL AND f.pictures = 1 AND ABS(t.bit_rate - %1$s) > 0.1 * %1$s THEN %1$s
            WHEN t.bit_rate > 0 THEN t.bit_rate
            WHEN t.stream_size > 0 AND t.duration > 0 THEN CAST(round(t.stream_size * 8.0 / t.duration) AS INTEGER)
            ELSE %1$s END';

    /** Where the figure of the track under `t` comes from, null for MediaInfo's own. */
    private const string SOURCE = "CASE
            WHEN f.copied = 1 THEN CASE WHEN %1\$s IS NOT NULL THEN 'file_copied' END
            WHEN t.bit_rate > 0 AND %1\$s IS NOT NULL AND f.pictures = 1 AND ABS(t.bit_rate - %1\$s) > 0.1 * %1\$s THEN 'file_far'
            WHEN t.bit_rate > 0 THEN NULL
            WHEN t.stream_size > 0 AND t.duration > 0 THEN 'stream_size'
            WHEN %1\$s IS NOT NULL THEN 'file' END";

    /** The journal's spec of the video tracks at this step, with the two new columns. */
    private const array TABLES = [
        'mediainfo_video_tracks' => [
            'kind' => MediaChangeJournal::FILE,
            'key' => 'media_file_id',
            'columns' => ['id', 'media_file_id', 'stream_order', 'stream_kind_order', 'track_id', 'unique_id', 'format', 'format_profile', 'format_level', 'format_tier', 'hdr_format', 'hdr_format_compatibility', 'hdr_format_profile', 'hdr_format_version', 'hdr_format_level', 'hdr_format_settings', 'format_settings_cabac', 'format_settings_ref_frames', 'format_settings_slice_count', 'codec_id', 'duration', 'bit_rate', 'width', 'height', 'sampled_width', 'sampled_height', 'pixel_aspect_ratio', 'display_aspect_ratio', 'rotation', 'frame_rate_mode', 'frame_rate', 'frame_rate_num', 'frame_rate_den', 'frame_count', 'color_space', 'chroma_subsampling', 'chroma_subsampling_position', 'bit_depth', 'compression_mode', 'scan_type', 'delay', 'delay_source', 'stream_size', 'title', 'encoded_library', 'encoded_library_name', 'encoded_library_version', 'language', 'language_normalized', 'encoded_date', 'tagged_date', 'default', 'forced', 'colour_range', 'colour_range_source', 'colour_description_present', 'colour_description_present_source', 'colour_primaries', 'colour_primaries_source', 'transfer_characteristics', 'transfer_characteristics_source', 'matrix_coefficients', 'matrix_coefficients_source', 'extra_json', 'misc_json', 'encoded_library_settings_id', 'bit_rate_mode', 'bit_rate_maximum', 'bit_rate_nominal', 'buffer_size', 'frame_rate_mode_original', 'frame_rate_original', 'stored_width', 'stored_height', 'format_settings_gop', 'bit_rate_figure', 'bit_rate_figure_source'],
            'inserts' => true,
        ],
    ];

    public function targetVersion(): int
    {
        return 346;
    }

    public function describe(): string
    {
        return 'Storing the bitrate Tabularr reads for each video track, which the Bitrate column shows';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $category = LogCategory::forClass(self::class);
        $ddl->addColumnIfMissing('mediainfo_video_tracks', 'bit_rate_figure', 'INTEGER');
        $ddl->addColumnIfMissing('mediainfo_video_tracks', 'bit_rate_figure_source', 'TEXT');
        $fromFile = 'CASE WHEN f.overall > f.audio THEN f.overall - f.audio END';
        $statements = [
            'BEGIN IMMEDIATE',
            'DROP TABLE IF EXISTS temp.video_bitrate_files',
            sprintf(self::FILES, sprintf(self::TRIMMED, 'g.format'), sprintf(self::TRIMMED, 'g.encoded_application'), sprintf(self::TRIMMED, 'a.bit_rate_mode'), self::PICTURE),
            'CREATE UNIQUE INDEX temp.video_bitrate_files_by_file ON video_bitrate_files (media_file_id)',
            'UPDATE mediainfo_video_tracks AS t SET bit_rate_figure = ' . sprintf(self::FIGURE, $fromFile) . ', bit_rate_figure_source = ' . sprintf(self::SOURCE, $fromFile)
                . ' FROM temp.video_bitrate_files f WHERE f.media_file_id = t.media_file_id',
            'DROP TABLE temp.video_bitrate_files',
            'DROP TRIGGER IF EXISTS media_changes_mediainfo_video_tracks_updated',
            ...MediaChangeJournal::statements(self::TABLES),
            MediaChangeJournal::RENEW_TOKEN,
            'COMMIT',
        ];
        foreach ($statements as $sql) {
            /* sql-identifier: this class's literal SQL and MediaChangeJournal::statements() over its own constant */
            if ($db->exec($sql) === false) {
                $failure = $db->lastErrorMsg();
                $db->exec('ROLLBACK');

                return Result::databaseFailure('Could not store the bitrate of each video track: ' . $failure)->withCategory($category);
            }
        }
        $tracks = (int) $db->querySingle('SELECT COUNT(*) FROM mediainfo_video_tracks WHERE bit_rate_figure IS NOT NULL');

        return Result::success($tracks . ' video track(s) now store the bitrate Tabularr reads for them.', LogLevel::Debug)->withCategory($category);
    }
}
