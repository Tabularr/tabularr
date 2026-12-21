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
use App\Core\Utils\CountFormatter;

/**
 * Takes away the kept speech profiles, and the settled checks against the audio, of every video
 * whose MediaInfo gives no delay to any of its video and audio tracks, so each is read again on the
 * clock that starts at 0 the next time something asks for it.
 *
 * Step 119 took the profiles of the videos whose track delays say their clock starts far from 0,
 * because a profile kept before the player counted from 0 was read on the file's own clock. A video
 * whose MediaInfo was read fast, or not read at all, gives no delay, so 119 could not see whether its
 * clock starts far from 0, and the player and the speech reader take that start from ffprobe, which
 * no step runs. Such a video is taken by 119's rule as one whose start is not known, so a profile
 * read on its own clock is read again, at the cost of reading again the few whose clock starts at 0.
 *
 * A check that still waits keeps its ask, because a person may have asked for it, and it runs once
 * the profile is read again. Every New Subtitles row of a settled check that is taken away is read
 * again, because its kinds of alert came from that check, so until Read New Subtitles reads it in
 * the background the row is under Not Read, and then under Audio Not Checked until its check runs
 * again. Tabularr can lose every row these tables keep, because each is read again when asked for.
 */
final class R120SpeechOfVideosWithoutTrackDelays implements RuntimeMigrationStep
{
    /**
     * The videos whose MediaInfo gives a finite delay to a video or audio track,
     * whose start step 119 judged. A delay that is not a finite number says nothing, as the
     * player's rule leaves it out.
     */
    private const string VIDEOS_THAT_NAME_THEIR_START = 'SELECT media_file_id FROM "main"."mediainfo_video_tracks" WHERE delay IS NOT NULL AND abs(delay) <= 1.7976931348623157e308
            UNION
            SELECT media_file_id FROM "main"."mediainfo_audio_tracks" WHERE delay IS NOT NULL AND abs(delay) <= 1.7976931348623157e308';

    public function targetVersion(): int
    {
        return 120;
    }

    public function describe(): string
    {
        return 'Reading again the speech of videos whose MediaInfo gives no track delay';
    }

    public function apply(SqliteConnection $main, RuntimeDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $category = LogCategory::forClass(self::class);
        if (!$ddl->columnExists($main, 'cache_speech_profiles', 'profile')) {
            return Result::success('There is no kept speech profile.', LogLevel::Debug)->withCategory($category);
        }
        // A main database without MediaInfo's track delays, such as a bare test database, says nothing
        // of any video's clock.
        $hasDelays = (int) $main->querySingle(
            "SELECT (SELECT COUNT(*) FROM pragma_table_info('mediainfo_video_tracks', 'main') WHERE name IN ('media_file_id', 'delay'))
                  + (SELECT COUNT(*) FROM pragma_table_info('mediainfo_audio_tracks', 'main') WHERE name IN ('media_file_id', 'delay'))",
        ) === 4;
        if (!$hasDelays) {
            return Result::success('No video was read by MediaInfo.', LogLevel::Debug)->withCategory($category);
        }
        // One transaction, because a step that stopped between the checks and their rows would
        // leave a row with the alerts of a check that is gone, and the step run again would find
        // no check to lead it to that row.
        if (!$main->exec('BEGIN IMMEDIATE')) {
            return Result::databaseFailure('Could not begin taking away the speech of videos without track delays: ' . $main->lastErrorMsg())->withCategory($category);
        }
        $taken = $this->takeAway($main, $ddl, $logger, $category);
        if ($taken->isFailure()) {
            $main->exec('ROLLBACK');

            return $taken;
        }
        if (!$main->exec('COMMIT')) {
            $message = $main->lastErrorMsg();
            $main->exec('ROLLBACK');

            return Result::databaseFailure('Could not commit taking away the speech of videos without track delays: ' . $message)->withCategory($category);
        }

        return Result::success(CountFormatter::withNoun($taken->getValue(), 'speech profile', 'speech profiles') . ' of videos whose MediaInfo gives no track delay will be read again when asked for.', LogLevel::Info)->withCategory($category);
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
                /* sql-identifier: VIDEOS_THAT_NAME_THEIR_START is this class's literal SQL */
                'DELETE FROM "runtime"."cache_new_subtitle_alerts" WHERE new_subtitle_id IN
                   (SELECT new_subtitle_id FROM "runtime"."cache_speech_checks"
                     WHERE checked_at IS NOT NULL AND new_subtitle_id IS NOT NULL AND media_file_id NOT IN (' . self::VIDEOS_THAT_NAME_THEIR_START . '))',
                [],
                'Have the New Subtitles rows of checks against the speech of videos without track delays read again',
                $category,
            );
            if ($reread->isFailure()) {
                return $reread;
            }
        }
        if ($hasChecks) {
            $checks = $runner->execute(
                /* sql-identifier: VIDEOS_THAT_NAME_THEIR_START is this class's literal SQL */
                'DELETE FROM "runtime"."cache_speech_checks" WHERE checked_at IS NOT NULL AND media_file_id NOT IN (' . self::VIDEOS_THAT_NAME_THEIR_START . ')',
                [],
                'Take away the checks against the speech of videos without track delays',
                $category,
            );
            if ($checks->isFailure()) {
                return $checks;
            }
        }

        return $runner->execute(
            /* sql-identifier: VIDEOS_THAT_NAME_THEIR_START is this class's literal SQL */
            'DELETE FROM "runtime"."cache_speech_profiles" WHERE media_file_id NOT IN (' . self::VIDEOS_THAT_NAME_THEIR_START . ')',
            [],
            'Take away the speech profiles of videos without track delays',
            $category,
        );
    }
}
