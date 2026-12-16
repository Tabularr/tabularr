<?php

declare(strict_types=1);

namespace App\Core\Database\Migration\RuntimeSteps;

use App\Core\Database\Migration\RuntimeMigrationStep;
use App\Core\Database\Schema\RuntimeDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;

/**
 * Takes away the kept speech profiles, and the settled checks against the audio, of every video
 * whose clock starts half a second or more from 0, so each is read again on the clock that starts
 * at 0 the next time something asks for it.
 *
 * The player, the subtitles, and the speech profile of such a file count from its first time, as
 * `App\Streaming\SourceFacts` says, but a profile kept before that rule was read on the file's own
 * clock, so Sync to Audio and the check of New Subtitles moved or judged a subtitle by the file's
 * start: ten minutes for an MKV cut out of a longer recording, 1.4 seconds for a transport stream
 * that ffmpeg wrote. A file is taken by the rule the player uses for direct play: the earliest delay of
 * its MediaInfo video and audio tracks is at least {@see FAR_SECONDS} from 0.
 *
 * A check that still waits keeps its ask, because a person may have asked for it, and it runs once
 * the profile is read again. Every New Subtitles row of a settled check that is taken away is read
 * again, because its kinds of alert came from that check, so until Read New Subtitles reads it in
 * the background the row is under Not Read, and then under Audio Not Checked until its check runs
 * again. Tabularr can lose every row these tables keep, because each is read again when asked for.
 */
final class R119SpeechReadOnTheClockFromZero implements RuntimeMigrationStep
{
    /**
     * How far from 0 a clock starts to be played from 0, the line of `SourceFacts::FAR_SECONDS`
     * when the step was written. A step keeps its own copy, so a later change of that line changes
     * nothing this step did.
     */
    public const float FAR_SECONDS = 0.5;

    /**
     * The videos whose clock starts far from 0, by the earliest delay MediaInfo gives their video
     * and audio tracks. A delay that is not a finite number says nothing, as the player's rule
     * leaves it out. The line is {@see FAR_SECONDS}, written into the SQL by
     * {@see farFromZero()}, because a bound number reaches SQLite as text, which compares above
     * every number.
     */
    private const string FAR_FROM_ZERO = 'SELECT media_file_id FROM (
            SELECT media_file_id, delay FROM "main"."mediainfo_video_tracks" WHERE delay IS NOT NULL AND abs(delay) <= 1.7976931348623157e308
            UNION ALL
            SELECT media_file_id, delay FROM "main"."mediainfo_audio_tracks" WHERE delay IS NOT NULL AND abs(delay) <= 1.7976931348623157e308
        ) GROUP BY media_file_id HAVING abs(min(delay)) >= %.6F';

    public function targetVersion(): int
    {
        return 119;
    }

    public function describe(): string
    {
        return 'Reading again the speech of videos whose clock starts far from 0';
    }

    public function apply(SqliteConnection $main, RuntimeDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $category = LogCategory::forClass(self::class);
        if (!$ddl->columnExists($main, 'cache_speech_profiles', 'profile')) {
            return Result::success('There is no kept speech profile.', LogLevel::Debug)->withCategory($category);
        }
        // A main database without MediaInfo's track delays, such as a bare test database, names no
        // video whose clock starts far from 0.
        $hasDelays = (int) $main->querySingle(
            "SELECT (SELECT COUNT(*) FROM pragma_table_info('mediainfo_video_tracks', 'main') WHERE name IN ('media_file_id', 'delay'))
                  + (SELECT COUNT(*) FROM pragma_table_info('mediainfo_audio_tracks', 'main') WHERE name IN ('media_file_id', 'delay'))",
        ) === 4;
        if (!$hasDelays) {
            return Result::success('No video says where its clock starts.', LogLevel::Debug)->withCategory($category);
        }
        // One transaction, because a step that stopped between the checks and their rows would
        // leave a row with the alerts of a check that is gone, and the step run again would find
        // no check to lead it to that row.
        if (!$main->exec('BEGIN IMMEDIATE')) {
            return Result::databaseFailure('Could not begin taking away the speech read on a clock far from 0: ' . $main->lastErrorMsg())->withCategory($category);
        }
        $taken = $this->takeAway($main, $ddl, $logger, $category);
        if ($taken->isFailure()) {
            $main->exec('ROLLBACK');

            return $taken;
        }
        if (!$main->exec('COMMIT')) {
            $message = $main->lastErrorMsg();
            $main->exec('ROLLBACK');

            return Result::databaseFailure('Could not commit taking away the speech read on a clock far from 0: ' . $message)->withCategory($category);
        }

        return Result::success($taken->getValue() . ' speech profile(s) of videos whose clock starts far from 0 will be read again when asked for.', LogLevel::Info)->withCategory($category);
    }

    /**
     * Has the New Subtitles rows of the settled checks read again, then takes away those checks
     * and the profiles, inside the transaction {@see apply()} holds.
     *
     * @return Result<int> How many profiles it took away.
     */
    private function takeAway(SqliteConnection $main, RuntimeDdlOperations $ddl, LoggerInterface $logger, string $category): Result
    {
        $runner = (new SqliteRunnerFactory())->createStatementRunner($main, $logger);
        $hasChecks = $ddl->columnExists($main, 'cache_speech_checks', 'checked_at');
        if ($hasChecks && $ddl->columnExists($main, 'cache_new_subtitle_alerts', 'new_subtitle_id')) {
            $reread = $runner->execute(
                /* sql-identifier: farFromZero() is this class's literal SQL with a constant number */
                'DELETE FROM "runtime"."cache_new_subtitle_alerts" WHERE new_subtitle_id IN
                   (SELECT new_subtitle_id FROM "runtime"."cache_speech_checks"
                     WHERE checked_at IS NOT NULL AND new_subtitle_id IS NOT NULL AND media_file_id IN (' . self::farFromZero() . '))',
                [],
                'Have the New Subtitles rows of checks against speech read far from 0 read again',
                $category,
            );
            if ($reread->isFailure()) {
                return $reread;
            }
        }
        if ($hasChecks) {
            $checks = $runner->execute(
                /* sql-identifier: farFromZero() is this class's literal SQL with a constant number */
                'DELETE FROM "runtime"."cache_speech_checks" WHERE checked_at IS NOT NULL AND media_file_id IN (' . self::farFromZero() . ')',
                [],
                'Take away the checks against speech read far from 0',
                $category,
            );
            if ($checks->isFailure()) {
                return $checks;
            }
        }

        return $runner->execute(
            /* sql-identifier: farFromZero() is this class's literal SQL with a constant number */
            'DELETE FROM "runtime"."cache_speech_profiles" WHERE media_file_id IN (' . self::farFromZero() . ')',
            [],
            'Take away the speech profiles read far from 0',
            $category,
        );
    }

    /** {@see FAR_FROM_ZERO} with its line. */
    private static function farFromZero(): string
    {
        return sprintf(self::FAR_FROM_ZERO, self::FAR_SECONDS);
    }
}
