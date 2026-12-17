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
 * v343 to v344: a video track whose start came from MediaInfo's source delay holds the frames of its
 * own length at its frame rate, as a MediaInfo read keeps it since this step, by
 * {@see \App\MediaInfo\LateClockLength}.
 *
 * MediaInfo counts the frames of an MP4 whose edit list starts late from 0 of its clock, 17,263 for
 * the 2,877 frames of 2 minutes at 23.976 that start at 10:00, and gives the file the same count.
 * {@see V342StartsOfLateEditLists} gave such a track the start and the length of its source, so the
 * step finds each video track whose delay is its stored `Source_Delay` and that holds a
 * `Source_Duration` and a frame rate, and gives it the frames of that length at that rate, rounded.
 * The file takes the same count where it held the track's old one, because MediaInfo gives a file
 * the count of its first video track. A track whose count is already right keeps it, and a variable
 * frame rate track keeps its count whatever the product gives, because MediaInfo counts the frames it
 * holds, while its frame rate is that count over the track's own length rounded to three decimals,
 * so two hours of 172,805 frames read 24.001 frames a second, whose product with 7,200 s is 172,807.
 *
 * A value that is not a finite number and stored text that is not JSON say nothing, and a second
 * run finds every count already right, so it changes nothing.
 */
final class V344FramesOfLateEditLists implements MigrationStep
{
    /**
     * A JSON value of `$.%1$s` in the extra or the other fields of a track, read only from text that
     * is JSON.
     */
    private const string SOURCE_VALUE = "COALESCE(CASE WHEN json_valid(extra_json) THEN json_extract(extra_json, '$.%1\$s') END, CASE WHEN json_valid(misc_json) THEN json_extract(misc_json, '$.%1\$s') END)";

    /** Whether the SQL value `%1$s` is a finite number or text that holds one and nothing else. */
    private const string IS_NUMBER = "(typeof(%1\$s) IN ('integer', 'real') AND abs(%1\$s) <= 1.7976931348623157e308
        OR typeof(%1\$s) = 'text' AND trim(%1\$s) <> '' AND trim(%1\$s) NOT GLOB '*[^0-9.eE+-]*' AND trim(%1\$s) GLOB '*[0-9]*'
           AND abs(CAST(trim(%1\$s) AS REAL)) <= 1.7976931348623157e308)";

    /** The video tracks whose start came from their source delay and whose count is not the frames of their own length. */
    private const string OWN_FRAMES = 'CREATE TEMP TABLE own_frames AS
        SELECT id, media_file_id, old_count, new_count FROM (
            SELECT id, media_file_id, frame_count AS old_count, CAST(round(CAST(trim(sl) AS REAL) * frame_rate) AS INTEGER) AS new_count FROM (
                SELECT id, media_file_id, frame_count, frame_rate, delay, %1$s AS sd, %2$s AS sl FROM mediainfo_video_tracks
                 WHERE delay IS NOT NULL AND frame_rate > 0 AND frame_rate <= 1000 AND upper(trim(COALESCE(frame_rate_mode, \'\'))) <> \'VFR\'
                   AND (instr(COALESCE(extra_json, \'\'), \'Source_Delay\') > 0 OR instr(COALESCE(misc_json, \'\'), \'Source_Delay\') > 0)
            )
             WHERE %3$s AND %4$s AND CAST(trim(sl) AS REAL) > 0 AND abs(delay - CAST(trim(sd) AS REAL) / 1000.0) < 0.0005
        )
         WHERE old_count IS NULL OR old_count <> new_count';

    public function targetVersion(): int
    {
        return 344;
    }

    public function describe(): string
    {
        return 'Counting the frames of each MP4 whose edit list starts late';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $category = LogCategory::forClass(self::class);
        $statements = [
            'DROP TABLE IF EXISTS temp.own_frames',
            sprintf(self::OWN_FRAMES, sprintf(self::SOURCE_VALUE, 'Source_Delay'), sprintf(self::SOURCE_VALUE, 'Source_Duration'), sprintf(self::IS_NUMBER, 'sd'), sprintf(self::IS_NUMBER, 'sl')),
            'CREATE INDEX temp.own_frames_by_track ON own_frames (id)',
            // The file's count follows its first video track's, so the file takes the new count where
            // it held that track's old one. The first track is the one with the lowest id.
            'UPDATE mediainfo_general_tracks SET frame_count = (SELECT o.new_count FROM temp.own_frames o WHERE o.id = (SELECT min(v.id) FROM mediainfo_video_tracks v WHERE v.media_file_id = mediainfo_general_tracks.media_file_id))
              WHERE frame_count = (SELECT o.old_count FROM temp.own_frames o WHERE o.id = (SELECT min(v.id) FROM mediainfo_video_tracks v WHERE v.media_file_id = mediainfo_general_tracks.media_file_id))',
            'UPDATE mediainfo_video_tracks SET frame_count = (SELECT o.new_count FROM temp.own_frames o WHERE o.id = mediainfo_video_tracks.id)
              WHERE id IN (SELECT id FROM temp.own_frames)',
        ];
        foreach ($statements as $sql) {
            /* sql-identifier: this class's literal SQL */
            if ($db->exec($sql) === false) {
                $failure = $db->lastErrorMsg();
                $db->exec('DROP TABLE IF EXISTS temp.own_frames');

                return Result::databaseFailure('Could not count the frames of the late edit lists: ' . $failure)->withCategory($category);
            }
        }
        $tracks = (int) $db->querySingle('SELECT COUNT(*) FROM temp.own_frames');
        $db->exec('DROP TABLE temp.own_frames');

        return Result::success($tracks . ' video track(s) now count the frames of their own length.', LogLevel::Debug)->withCategory($category);
    }
}
