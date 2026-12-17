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
 * v341 to v342: a video or audio track that MediaInfo gave no delay starts where its source starts,
 * and lasts as long as its source, as a MediaInfo read keeps it since this step, by
 * {@see \App\MediaInfo\LateClockLength}.
 *
 * MediaInfo gives an MP4 whose edit list starts late, as one that holds 2 minutes of film from 10
 * minutes on, no delay, and 12:00 as its length and each track's length. It stores the start of
 * each track only as `Source_Delay`, in milliseconds, in the track's extra fields, and the track's
 * own length as `Source_Duration` among its other fields. The step gives each track with no delay
 * those two from what the earlier read stored, so no file is read again, and keeps the length of a
 * track without a source length. A value that is not a finite number, and stored text that is not
 * JSON, say nothing.
 *
 * It then takes the start off the length of each file it changed, and off its subtitle tracks'
 * lengths, and gives the file the bit rate of the length it keeps, by the rule of
 * {@see V341LengthsOnThePlayersClock}, of which it keeps its own copy, so a
 * later change of either rule changes nothing this step did. A second run finds no track without a
 * delay that has a source delay, so it changes nothing.
 */
final class V342StartsOfLateEditLists implements MigrationStep
{
    /**
     * A JSON value of `$.Source_Delay` or `$.Source_Duration` in the extra or the other fields of a
     * track, read only from text that is JSON, as `%1$s` for the key.
     */
    private const string SOURCE_VALUE = "COALESCE(CASE WHEN json_valid(extra_json) THEN json_extract(extra_json, '$.%1\$s') END, CASE WHEN json_valid(misc_json) THEN json_extract(misc_json, '$.%1\$s') END)";

    /**
     * Whether the SQL value `%1$s` is a finite number or text that holds one and nothing else.
     */
    private const string IS_NUMBER = "(typeof(%1\$s) IN ('integer', 'real') AND abs(%1\$s) <= 1.7976931348623157e308
        OR typeof(%1\$s) = 'text' AND trim(%1\$s) <> '' AND trim(%1\$s) NOT GLOB '*[^0-9.eE+-]*' AND trim(%1\$s) GLOB '*[0-9]*'
           AND abs(CAST(trim(%1\$s) AS REAL)) <= 1.7976931348623157e308)";

    /** The tracks of `%1$s` with no delay whose source delay is a number, with that start and their source's length. */
    private const string SOURCE_TIMES = 'INSERT INTO temp.source_times (kind, id, media_file_id, start, source, length)
        SELECT %2$s, id, media_file_id, CAST(trim(sd) AS REAL) / 1000.0,
               CASE WHEN typeof(ss) = \'text\' AND trim(ss) <> \'\' THEN trim(ss) END,
               CASE WHEN %4$s AND CAST(trim(sl) AS REAL) > 0 THEN CAST(trim(sl) AS REAL) END
          FROM (SELECT id, media_file_id, %3$s FROM %1$s
                 WHERE delay IS NULL AND (instr(COALESCE(extra_json, \'\'), \'Source_Delay\') > 0 OR instr(COALESCE(misc_json, \'\'), \'Source_Delay\') > 0))
         WHERE %5$s';

    /** The files whose length counts from 0 of a clock that starts far from it, with that start, as V341 reads them. */
    private const string LATE_CLOCK_FILES = 'CREATE TEMP TABLE edit_list_late_files AS
        SELECT g.media_file_id, c.start FROM mediainfo_general_tracks g
        JOIN (
            SELECT media_file_id, min(delay) AS start, max(length) AS span FROM (
                SELECT media_file_id, CASE WHEN abs(delay) <= 1.7976931348623157e308 THEN delay END AS delay,
                       CASE WHEN duration > 0 AND duration <= 1.7976931348623157e308 THEN duration END AS length
                  FROM mediainfo_video_tracks WHERE media_file_id IN (SELECT media_file_id FROM temp.source_times)
                UNION ALL
                SELECT media_file_id, CASE WHEN abs(delay) <= 1.7976931348623157e308 THEN delay END,
                       CASE WHEN duration > 0 AND duration <= 1.7976931348623157e308 THEN duration END
                  FROM mediainfo_audio_tracks WHERE media_file_id IN (SELECT media_file_id FROM temp.source_times)
            ) GROUP BY media_file_id
        ) c ON c.media_file_id = g.media_file_id
        WHERE c.start >= 0.5 AND c.span IS NOT NULL AND g.duration IS NOT NULL AND g.duration >= c.start + c.span - 0.25';

    public function targetVersion(): int
    {
        return 342;
    }

    public function describe(): string
    {
        return 'Reading the start of each MP4 whose edit list starts late';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $category = LogCategory::forClass(self::class);
        $statements = [
            'DROP TABLE IF EXISTS temp.source_times',
            'DROP TABLE IF EXISTS temp.edit_list_late_files',
            'CREATE TEMP TABLE source_times (kind TEXT NOT NULL, id INTEGER NOT NULL, media_file_id INTEGER NOT NULL, start REAL NOT NULL, source TEXT, length REAL)',
            self::sourceTimes('mediainfo_video_tracks', 'video'),
            self::sourceTimes('mediainfo_audio_tracks', 'audio'),
            'CREATE INDEX temp.source_times_by_track ON source_times (kind, id)',
            self::trackUpdate('mediainfo_video_tracks', 'video'),
            self::trackUpdate('mediainfo_audio_tracks', 'audio'),
            self::LATE_CLOCK_FILES,
            'UPDATE mediainfo_text_tracks SET duration = duration - (SELECT l.start FROM temp.edit_list_late_files l WHERE l.media_file_id = mediainfo_text_tracks.media_file_id)
              WHERE media_file_id IN (SELECT media_file_id FROM temp.edit_list_late_files)
                AND duration > (SELECT l.start FROM temp.edit_list_late_files l WHERE l.media_file_id = mediainfo_text_tracks.media_file_id)',
            // MediaInfo gives a file's bit rate as its size over its length, so the bit rate follows
            // the length, from the size where it is known. SQLite reads every value of the row as it
            // was before the update, so `duration` here is the length that counts from 0.
            'UPDATE mediainfo_general_tracks SET duration = duration - (SELECT l.start FROM temp.edit_list_late_files l WHERE l.media_file_id = mediainfo_general_tracks.media_file_id),
                    overall_bit_rate = CASE
                        WHEN overall_bit_rate IS NULL THEN NULL
                        WHEN file_size > 0 THEN CAST(round(file_size * 8.0 / (duration - (SELECT l.start FROM temp.edit_list_late_files l WHERE l.media_file_id = mediainfo_general_tracks.media_file_id))) AS INTEGER)
                        ELSE CAST(round(overall_bit_rate * duration / (duration - (SELECT l.start FROM temp.edit_list_late_files l WHERE l.media_file_id = mediainfo_general_tracks.media_file_id))) AS INTEGER)
                    END
              WHERE media_file_id IN (SELECT media_file_id FROM temp.edit_list_late_files)',
        ];
        foreach ($statements as $sql) {
            /* sql-identifier: this class's literal SQL */
            if ($db->exec($sql) === false) {
                $failure = $db->lastErrorMsg();
                $db->exec('DROP TABLE IF EXISTS temp.edit_list_late_files');
                $db->exec('DROP TABLE IF EXISTS temp.source_times');

                return Result::databaseFailure('Could not read the start of a late edit list into the stored tracks: ' . $failure)->withCategory($category);
            }
        }
        $tracks = (int) $db->querySingle('SELECT COUNT(*) FROM temp.source_times');
        $files = (int) $db->querySingle('SELECT COUNT(*) FROM temp.edit_list_late_files');
        $db->exec('DROP TABLE temp.edit_list_late_files');
        $db->exec('DROP TABLE temp.source_times');

        return Result::success($tracks . ' track(s) now start where their source starts, and ' . $files . ' file length(s) count from that start.', LogLevel::Debug)->withCategory($category);
    }

    /** The insert of the source times of the tracks of `$table`, named `$kind`. */
    private static function sourceTimes(string $table, string $kind): string
    {
        $values = sprintf(self::SOURCE_VALUE, 'Source_Delay') . ' AS sd, '
            . sprintf(self::SOURCE_VALUE, 'Source_Delay_Source') . ' AS ss, '
            . sprintf(self::SOURCE_VALUE, 'Source_Duration') . ' AS sl';

        return sprintf(self::SOURCE_TIMES, $table, "'" . $kind . "'", $values, sprintf(self::IS_NUMBER, 'sl'), sprintf(self::IS_NUMBER, 'sd'));
    }

    /** The update that gives the tracks of `$table`, named `$kind`, their source times. */
    private static function trackUpdate(string $table, string $kind): string
    {
        $time = "(SELECT s.%s FROM temp.source_times s WHERE s.kind = '{$kind}' AND s.id = {$table}.id)";

        return "UPDATE {$table} SET delay = " . sprintf($time, 'start')
            . ', delay_source = COALESCE(' . sprintf($time, 'source') . ', delay_source)'
            . ', duration = COALESCE(' . sprintf($time, 'length') . ', duration)'
            . " WHERE id IN (SELECT s.id FROM temp.source_times s WHERE s.kind = '{$kind}')";
    }
}
