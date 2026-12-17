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
 * v340 to v341: a file whose clock starts far from 0 keeps the length it plays for, as a MediaInfo
 * read keeps it since this step, by {@see \App\MediaInfo\LateClockLength}.
 *
 * An MKV that ffmpeg cut out of a longer recording, whose clock starts at 10 minutes, kept 19:35 as
 * its length for 9:35 of film, and each of its subtitle tracks kept a length 10 minutes too long,
 * because ffmpeg writes those on the file's own clock. The step takes the start off them with the
 * read's rule, from what the earlier read stored, so no file is read again, and gives the file the bit
 * rate of the length it keeps, which MediaInfo gives as the file's size over its length. The start is the
 * earliest delay of the file's video and audio tracks, from 0.5 seconds on, and the file's length
 * counts from 0 when it is at least that start and the longest of those tracks less 0.25 seconds.
 * A subtitle track loses the start only when its length is longer than the start. A delay or a
 * length that is not a finite number says nothing, as the read leaves it out. The step keeps its
 * own copy of both lines, so a later change of the rule changes nothing this step did.
 *
 * A second run finds no such file, because a length that lost the start is shorter than the start
 * and the longest track.
 */
final class V341LengthsOnThePlayersClock implements MigrationStep
{
    /** The files whose length counts from 0 of a clock that starts far from it, with that start. */
    private const string LATE_CLOCK_FILES = 'CREATE TEMP TABLE late_clock_files AS
        SELECT g.media_file_id, c.start FROM mediainfo_general_tracks g
        JOIN (
            SELECT media_file_id, min(delay) AS start, max(length) AS span FROM (
                SELECT media_file_id, CASE WHEN abs(delay) <= 1.7976931348623157e308 THEN delay END AS delay,
                       CASE WHEN duration > 0 AND duration <= 1.7976931348623157e308 THEN duration END AS length
                  FROM mediainfo_video_tracks WHERE media_file_id IN (SELECT media_file_id FROM late_clock_candidates)
                UNION ALL
                SELECT media_file_id, CASE WHEN abs(delay) <= 1.7976931348623157e308 THEN delay END,
                       CASE WHEN duration > 0 AND duration <= 1.7976931348623157e308 THEN duration END
                  FROM mediainfo_audio_tracks WHERE media_file_id IN (SELECT media_file_id FROM late_clock_candidates)
            ) GROUP BY media_file_id
        ) c ON c.media_file_id = g.media_file_id
        WHERE c.start >= 0.5 AND c.span IS NOT NULL AND g.duration IS NOT NULL AND g.duration >= c.start + c.span - 0.25';

    /** The files a track of which starts 0.5 seconds or later, which the earliest start of the file is read from. */
    private const string CANDIDATES = 'CREATE TEMP TABLE late_clock_candidates AS
        SELECT media_file_id FROM mediainfo_video_tracks WHERE delay >= 0.5 AND delay <= 1.7976931348623157e308
        UNION
        SELECT media_file_id FROM mediainfo_audio_tracks WHERE delay >= 0.5 AND delay <= 1.7976931348623157e308';

    public function targetVersion(): int
    {
        return 341;
    }

    public function describe(): string
    {
        return 'Correcting the length of each video whose clock starts far from 0';
    }

    /** @return Result<null> */
    public function apply(SqliteConnection $db, SchemaDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $category = LogCategory::forClass(self::class);
        $statements = [
            'DROP TABLE IF EXISTS temp.late_clock_candidates',
            'DROP TABLE IF EXISTS temp.late_clock_files',
            self::CANDIDATES,
            self::LATE_CLOCK_FILES,
            'UPDATE mediainfo_text_tracks SET duration = duration - (SELECT l.start FROM temp.late_clock_files l WHERE l.media_file_id = mediainfo_text_tracks.media_file_id)
              WHERE media_file_id IN (SELECT media_file_id FROM temp.late_clock_files)
                AND duration > (SELECT l.start FROM temp.late_clock_files l WHERE l.media_file_id = mediainfo_text_tracks.media_file_id)',
            // MediaInfo gives a file's bit rate as its size over its length, so the bit rate follows
            // the length, from the size where it is known. SQLite reads every value of the row as it
            // was before the update, so `duration` here is the length that counts from 0.
            'UPDATE mediainfo_general_tracks SET duration = duration - (SELECT l.start FROM temp.late_clock_files l WHERE l.media_file_id = mediainfo_general_tracks.media_file_id),
                    overall_bit_rate = CASE
                        WHEN overall_bit_rate IS NULL THEN NULL
                        WHEN file_size > 0 THEN CAST(round(file_size * 8.0 / (duration - (SELECT l.start FROM temp.late_clock_files l WHERE l.media_file_id = mediainfo_general_tracks.media_file_id))) AS INTEGER)
                        ELSE CAST(round(overall_bit_rate * duration / (duration - (SELECT l.start FROM temp.late_clock_files l WHERE l.media_file_id = mediainfo_general_tracks.media_file_id))) AS INTEGER)
                    END
              WHERE media_file_id IN (SELECT media_file_id FROM temp.late_clock_files)',
        ];
        foreach ($statements as $sql) {
            /* sql-identifier: this class's literal SQL */
            if ($db->exec($sql) === false) {
                $failure = $db->lastErrorMsg();
                $db->exec('DROP TABLE IF EXISTS temp.late_clock_files');
                $db->exec('DROP TABLE IF EXISTS temp.late_clock_candidates');

                return Result::databaseFailure('Could not take the start of a late clock off the stored lengths: ' . $failure)->withCategory($category);
            }
        }
        $files = (int) $db->querySingle('SELECT COUNT(*) FROM temp.late_clock_files');
        $db->exec('DROP TABLE temp.late_clock_files');
        $db->exec('DROP TABLE temp.late_clock_candidates');

        return Result::success($files . ' file length(s) now count from the start of their clock.', LogLevel::Debug)->withCategory($category);
    }
}
