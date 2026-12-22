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
use App\Core\Utils\CountFormatter;

/**
 * v350 to v351: each file's general MediaInfo row stamps the version of the rules that worked out the
 * values Tabularr works out rather than reads, and each MediaInfo row keeps MediaInfo's own value of
 * each field a rule changed, so a fix of a rule is a new version of
 * {@see \App\MediaInfo\MediaInfoDerivation} and needs no schema step.
 *
 * Steps 341, 342, 344, and 346 worked out the lengths, the frames, and the bitrate figures of every
 * stored file again, each with its own copy of a rule, and they change nothing now, see
 * {@see RetiredDerivationStep}. A database that came through step 346 holds the values of version 1,
 * so its rows are stamped 1. One that did not, from Tabularr 0.2.0-beta or earlier, holds the values
 * MediaInfo gave, which version 1's rules work out from as a read does, so its rows are stamped 0 and
 * the background runner's MediaInfoDerivationDuty works them out, the newest first, while the Media
 * Table shows each waiting value faded. This step adds the two bitrate columns step 346 added for such
 * a database, and the video tracks' change trigger that watches them.
 *
 * `waits_for_read` marks the files whose bitrate figure waits for the read of the program that wrote
 * their statistics tags, which StatisticsWriterBackfillDuty reads from a partial index. The stamp and
 * the mark are in the journal of changed files, because a Folder view's count leaves out the files
 * that wait. Everything runs in one transaction, so a step that failed partway leaves nothing behind.
 */
final class V351MediaInfoDerivationVersions implements MigrationStep
{
    /** The version whose values a database that came through step 346 holds. */
    private const int VALUES_OF_STEP_346 = 1;

    /** The journal's watch of the general rows, with the stamp and the mark. */
    private const array GENERAL_JOURNAL = [
        'mediainfo_general_tracks' => [
            'kind' => MediaChangeJournal::FILE,
            'key' => 'media_file_id',
            'columns' => ['media_file_id', 'source_mtime', 'source_size', 'mediainfo_version', 'unique_id', 'video_count', 'audio_count', 'text_count', 'image_count', 'menu_count', 'other_count', 'file_extension', 'format', 'format_version', 'format_profile', 'codec_id', 'codec_id_compatible', 'file_size', 'duration', 'overall_bit_rate_mode', 'overall_bit_rate', 'frame_rate', 'frame_count', 'stream_size', 'header_size', 'data_size', 'footer_size', 'is_streamable', 'title', 'encoded_date', 'tagged_date', 'encoded_application', 'encoded_application_name', 'encoded_application_version', 'encoded_library', 'encoded_library_name', 'extra_json', 'misc_json', 'derivation_version', 'waits_for_read'],
            'inserts' => true,
        ],
    ];

    /** The journal's watch of the video tracks with the two bitrate columns, as step 346 wrote it. */
    private const array VIDEO_JOURNAL = [
        'mediainfo_video_tracks' => [
            'kind' => MediaChangeJournal::FILE,
            'key' => 'media_file_id',
            'columns' => ['id', 'media_file_id', 'stream_order', 'stream_kind_order', 'track_id', 'unique_id', 'format', 'format_profile', 'format_level', 'format_tier', 'hdr_format', 'hdr_format_compatibility', 'hdr_format_profile', 'hdr_format_version', 'hdr_format_level', 'hdr_format_settings', 'format_settings_cabac', 'format_settings_ref_frames', 'format_settings_slice_count', 'codec_id', 'duration', 'bit_rate', 'width', 'height', 'sampled_width', 'sampled_height', 'pixel_aspect_ratio', 'display_aspect_ratio', 'rotation', 'frame_rate_mode', 'frame_rate', 'frame_rate_num', 'frame_rate_den', 'frame_count', 'color_space', 'chroma_subsampling', 'chroma_subsampling_position', 'bit_depth', 'compression_mode', 'scan_type', 'delay', 'delay_source', 'stream_size', 'title', 'encoded_library', 'encoded_library_name', 'encoded_library_version', 'language', 'language_normalized', 'encoded_date', 'tagged_date', 'default', 'forced', 'colour_range', 'colour_range_source', 'colour_description_present', 'colour_description_present_source', 'colour_primaries', 'colour_primaries_source', 'transfer_characteristics', 'transfer_characteristics_source', 'matrix_coefficients', 'matrix_coefficients_source', 'extra_json', 'misc_json', 'encoded_library_settings_id', 'bit_rate_mode', 'bit_rate_maximum', 'bit_rate_nominal', 'buffer_size', 'frame_rate_mode_original', 'frame_rate_original', 'stored_width', 'stored_height', 'format_settings_gop', 'bit_rate_figure', 'bit_rate_figure_source'],
            'inserts' => true,
        ],
    ];

    /** The trimmed, lowercased text of a column of the general row. */
    private const string TRIMMED = "lower(trim(COALESCE(%s, ''), ' ' || char(9) || char(10) || char(11) || char(13) || char(0)))";

    public function targetVersion(): int
    {
        return 351;
    }

    public function describe(): string
    {
        return 'Keeping which version of its rules worked out the MediaInfo values of each file';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $category = LogCategory::forClass(self::class);
        $figures = $ddl->columnExists('mediainfo_video_tracks', 'bit_rate_figure');
        $statements = ['BEGIN IMMEDIATE'];
        if (!$figures) {
            $statements[] = 'ALTER TABLE mediainfo_video_tracks ADD COLUMN bit_rate_figure INTEGER';
            $statements[] = 'ALTER TABLE mediainfo_video_tracks ADD COLUMN bit_rate_figure_source TEXT';
        }
        $statements[] = 'DROP TRIGGER IF EXISTS media_changes_mediainfo_video_tracks_updated';
        array_push($statements, ...MediaChangeJournal::statements(self::VIDEO_JOURNAL));
        foreach ([
            'mediainfo_general_tracks' => ['derivation_version' => 'INTEGER NOT NULL DEFAULT 0', 'waits_for_read' => 'INTEGER NOT NULL DEFAULT 0', 'given_json' => 'TEXT'],
            'mediainfo_video_tracks'   => ['given_json' => 'TEXT'],
            'mediainfo_audio_tracks'   => ['given_json' => 'TEXT'],
            'mediainfo_text_tracks'    => ['given_json' => 'TEXT'],
        ] as $table => $columns) {
            foreach ($columns as $column => $definition) {
                if (!$ddl->columnExists($table, $column)) {
                    $statements[] = "ALTER TABLE {$table} ADD COLUMN {$column} {$definition}";
                }
            }
        }
        if ($figures) {
            $statements[] = 'UPDATE mediainfo_general_tracks SET derivation_version = ' . self::VALUES_OF_STEP_346 . ' WHERE derivation_version < ' . self::VALUES_OF_STEP_346;
        }
        // A Matroska file whose muxing application is not mkvmerge, one of whose video or audio tracks
        // holds a stream size, and whose writer was not read, as VideoBitrate::needsStatisticsWriter() says.
        $statements[] = 'UPDATE mediainfo_general_tracks AS g SET waits_for_read = 1
            WHERE ' . sprintf(self::TRIMMED, 'g.format') . " = 'matroska'
              AND substr(" . sprintf(self::TRIMMED, 'g.encoded_application') . ", 1, 8) <> 'mkvmerge'
              AND EXISTS (SELECT 1 FROM mediainfo_video_tracks w WHERE w.media_file_id = g.media_file_id AND w.statistics_writer IS NULL)
              AND (EXISTS (SELECT 1 FROM mediainfo_video_tracks sv WHERE sv.media_file_id = g.media_file_id AND sv.stream_size > 0)
                OR EXISTS (SELECT 1 FROM mediainfo_audio_tracks sa WHERE sa.media_file_id = g.media_file_id AND sa.stream_size > 0))";
        $statements[] = 'DROP TRIGGER IF EXISTS media_changes_mediainfo_general_tracks_updated';
        array_push($statements, ...MediaChangeJournal::statements(self::GENERAL_JOURNAL));
        $statements[] = 'CREATE INDEX IF NOT EXISTS idx_mediainfo_general_tracks_derivation ON mediainfo_general_tracks(derivation_version, media_file_id)';
        $statements[] = 'CREATE INDEX IF NOT EXISTS idx_mediainfo_general_tracks_waits_for_read ON mediainfo_general_tracks(media_file_id) WHERE waits_for_read = 1';
        $statements[] = MediaChangeJournal::RENEW_TOKEN;
        $statements[] = 'COMMIT';
        foreach ($statements as $sql) {
            /* sql-identifier: this class's literal SQL and MediaChangeJournal::statements() over its own constants */
            if ($db->exec($sql) === false) {
                $failure = $db->lastErrorMsg();
                $db->exec('ROLLBACK');

                return Result::databaseFailure('Could not keep the version of the MediaInfo rules of each file: ' . $failure)->withCategory($category);
            }
        }
        $waiting = (int) $db->querySingle('SELECT COUNT(*) FROM mediainfo_general_tracks WHERE derivation_version < ' . self::VALUES_OF_STEP_346);

        return Result::success(self::waitingLine($waiting), LogLevel::Debug)->withCategory($category);
    }

    /** The line of the files that wait for the background runner to work out their MediaInfo values. */
    private static function waitingLine(int $waiting): string
    {
        return CountFormatter::withNoun($waiting, 'file', 'files') . ($waiting === 1 ? ' waits' : ' wait') . ' for the background runner to work out ' . CountFormatter::noun($waiting, 'its', 'their') . ' MediaInfo values.';
    }
}
