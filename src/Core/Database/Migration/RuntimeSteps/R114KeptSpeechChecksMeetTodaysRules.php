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
use App\Core\Utils\Json;
use App\Core\Utils\RowCast;

/**
 * Has every check against the audio kept from before the step checked again under today's rules,
 * because a check is settled once and kept, and the rules changed after many were settled: the
 * verdict lines up only the spoken lines within a quarter of a second, an ASS Comment event is no
 * spoken line, and a subtitle whose every line shares time with another is read by its lines. A
 * check settled before them can show a green check on a subtitle today's rule reads 0.3 s early,
 * or Too few lines on a subtitle in two languages. Each kept check waits again with the audio
 * track and the speeds it tried, and runs again from the video's kept speech profile, which reads
 * no audio, and reads the video again only where that profile is gone. A check whose video was
 * deleted, or changed since by its size and modified time, is about a video that is gone, and
 * nothing asks for a check under its key, so it is taken away. Every New Subtitles row of a kept
 * check is read again, because its kinds of alert came from the old answer. A check that waits
 * already keeps its ask. Only an install that ran a development build since the checks came in
 * holds any, and {@see R111KeptSpeechChecksMeetTheCrossingRule} did the same for one rule before.
 */
final class R114KeptSpeechChecksMeetTodaysRules implements RuntimeMigrationStep
{
    /** The speeds a check tries when a person chose none, which a waiting check asks for with no speeds. */
    private const array UNCHOSEN_SPEEDS = ['none', '25_23.976', '23.976_25', '25_24', '24_25'];

    /**
     * Whether the video of the kept check `c` is gone: no live file in the library, or one whose
     * size and modified time are no longer the ones its key holds, which the check listened to.
     */
    private const string VIDEO_GONE = "NOT EXISTS (SELECT 1 FROM \"main\".\"media_files\" mf
              WHERE mf.id = c.media_file_id AND mf.deleted_at IS NULL AND c.video_stamp = mf.file_size || ':' || mf.file_mtime)";

    /** The speeds a kept check tried, as the JSON text of their list, or null when it holds none. */
    private const string SPEEDS_TRIED = "CASE WHEN json_valid(c.result_json) THEN json_extract(c.result_json, '$.speedsTried') END";

    public function targetVersion(): int
    {
        return 114;
    }

    public function describe(): string
    {
        return 'Checking again every kept check against the audio under the current rules';
    }

    public function apply(SqliteConnection $main, RuntimeDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $category = LogCategory::forClass(self::class);
        if (!$ddl->columnExists($main, 'cache_speech_checks', 'result_json')) {
            return Result::success('There is no kept check against the audio.', LogLevel::Debug)->withCategory($category);
        }
        // One transaction, because a step that stopped between the checks and their rows would
        // leave a check waiting while its row keeps the alerts of the old answer, and the step run
        // again takes only the checks that are kept, so it would pass that row by.
        if (!$main->exec('BEGIN IMMEDIATE')) {
            return Result::databaseFailure('Could not begin checking again the kept checks against the audio: ' . $main->lastErrorMsg())->withCategory($category);
        }
        $waiting = $this->waitAgain($main, $logger, $category);
        if ($waiting->isFailure()) {
            $main->exec('ROLLBACK');

            return $waiting;
        }
        if (!$main->exec('COMMIT')) {
            $message = $main->lastErrorMsg();
            $main->exec('ROLLBACK');

            return Result::databaseFailure('Could not commit the kept checks that wait to be checked again: ' . $message)->withCategory($category);
        }

        return Result::success(CountFormatter::withNoun($waiting->getValue(), 'kept check', 'kept checks') . ($waiting->getValue() === 1 ? ' waits' : ' wait') . ' to be checked again against the audio under the current rules.', LogLevel::Info)->withCategory($category);
    }

    /**
     * Has the rows of the kept checks read again, takes away the checks of videos that are gone,
     * and sets the rest to wait with the speeds each tried, inside the transaction {@see apply()}
     * holds. The speeds are written once for each list of them, so the step makes a few writes
     * however many checks are kept.
     *
     * @return Result<int> How many checks wait again.
     */
    private function waitAgain(SqliteConnection $main, LoggerInterface $logger, string $category): Result
    {
        // A main database without the media files' sizes and times, such as a bare test database,
        // has no video to tell gone, so every kept check waits again.
        $hasVideos = (int) $main->querySingle(
            "SELECT COUNT(*) FROM pragma_table_info('media_files', 'main') WHERE name IN ('file_size', 'file_mtime', 'deleted_at')",
        ) === 3;
        $runner = (new SqliteRunnerFactory())->createStatementRunner($main, $logger);
        $reread = $runner->execute(
            'DELETE FROM "runtime"."cache_new_subtitle_alerts" WHERE new_subtitle_id IN
               (SELECT new_subtitle_id FROM "runtime"."cache_speech_checks" WHERE checked_at IS NOT NULL AND new_subtitle_id IS NOT NULL)',
            [],
            'Have the New Subtitles rows of the kept checks against the audio read again',
            $category,
        );
        if ($reread->isFailure()) {
            return $reread;
        }
        if ($hasVideos) {
            $dropped = $runner->execute(
                /* sql-identifier: VIDEO_GONE is this class's literal SQL */
                'DELETE FROM "runtime"."cache_speech_checks" AS c WHERE c.checked_at IS NOT NULL AND ' . self::VIDEO_GONE,
                [],
                'Take away the kept checks against the audio of videos that are gone or changed',
                $category,
            );
            if ($dropped->isFailure()) {
                return $dropped;
            }
        }
        $lists = $runner->fetchAll(
            /* sql-identifier: SPEEDS_TRIED is this class's literal SQL */
            'SELECT DISTINCT ' . self::SPEEDS_TRIED . ' AS speeds FROM "runtime"."cache_speech_checks" c WHERE c.checked_at IS NOT NULL',
            [],
            'Read the speeds the kept checks against the audio tried',
            $category,
        );
        if ($lists->isFailure()) {
            return $lists;
        }
        $waiting = 0;
        foreach ($lists->getValue() as $list) {
            $speeds = RowCast::nullableString($list['speeds'] ?? null);
            $asked = self::askedJson($speeds);
            $wait = $runner->execute(
                /* sql-identifier: SPEEDS_TRIED is this class's literal SQL */
                'UPDATE "runtime"."cache_speech_checks" AS c SET checked_at = NULL, result_json = :asked
                  WHERE c.checked_at IS NOT NULL AND ' . self::SPEEDS_TRIED . ' IS :speeds',
                [
                    ':asked' => [$asked, $asked === null ? SQLITE3_NULL : SQLITE3_TEXT],
                    ':speeds' => [$speeds, $speeds === null ? SQLITE3_NULL : SQLITE3_TEXT],
                ],
                'Mark the kept checks against the audio to be checked again',
                $category,
            );
            if ($wait->isFailure()) {
                return $wait;
            }
            $waiting += $wait->getValue();
        }

        return Result::successWithInt($waiting, '', LogLevel::Debug)->withCategory($category);
    }

    /**
     * What `result_json` holds while the check waits: null when it tried the speeds a check tries
     * when a person chose none, and otherwise the speeds it tried, as a person's ask writes them.
     */
    private static function askedJson(?string $speedsJson): ?string
    {
        $speeds = $speedsJson === null ? [] : array_values(array_filter(Json::decodeArrayOrEmpty($speedsJson), 'is_string'));
        $sorted = $speeds;
        $default = self::UNCHOSEN_SPEEDS;
        sort($sorted);
        sort($default);

        return $speeds === [] || $sorted === $default ? null : Json::encodeValue(['asked' => true, 'speeds' => $speeds]);
    }
}
