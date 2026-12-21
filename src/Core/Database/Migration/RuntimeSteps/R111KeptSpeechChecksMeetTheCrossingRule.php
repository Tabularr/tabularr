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
 * Applies the rule that refuses an answer whose parts cross to every check kept from before it,
 * so a kept answer never offers a sync the rule would refuse. A check that moves the lines in one
 * part or none crosses nothing, and a check made under the rule holds `crossingLines`, so both
 * stay as they are. A check from before the rule that moves the lines in several parts holds no
 * times of the lines, which the rule counts by, so it waits to be checked again with the audio
 * track and the speeds it tried. The check then runs from the video's kept speech profile, which
 * reads no audio, and reads the video again only where that profile is gone. A check whose video
 * was deleted, or changed since by its size and modified time, is about a video that is gone, and
 * nothing asks for a check under its key, so it is taken away rather than checked again. Its row
 * of New Subtitles is read again either way, because the kinds of alert kept for it came from the
 * old answer.
 */
final class R111KeptSpeechChecksMeetTheCrossingRule implements RuntimeMigrationStep
{
    /** The speeds a check tries when a person chose none, which a waiting check asks for with no speeds. */
    private const array UNCHOSEN_SPEEDS = ['none', '25_23.976', '23.976_25', '25_24', '24_25'];

    /**
     * Whether the video of the kept check `c` is gone: no live file in the library, or one whose
     * size and modified time are no longer the ones its key holds, which the check listened to.
     */
    private const string VIDEO_GONE = "NOT EXISTS (SELECT 1 FROM \"main\".\"media_files\" mf
              WHERE mf.id = c.media_file_id AND mf.deleted_at IS NULL AND c.video_stamp = mf.file_size || ':' || mf.file_mtime)";

    public function targetVersion(): int
    {
        return 111;
    }

    public function describe(): string
    {
        return 'Checking again the kept checks against the audio whose parts may cross';
    }

    public function apply(SqliteConnection $main, RuntimeDdlOperations $ddl, LoggerInterface $logger): Result
    {
        $category = LogCategory::forClass(self::class);
        if (!$ddl->columnExists($main, 'cache_speech_checks', 'result_json')) {
            return Result::success('There is no kept check against the audio.', LogLevel::Debug)->withCategory($category);
        }
        // One transaction, because a step that stopped between a check and its row would leave the
        // check waiting while its row keeps the alerts of the old answer, and the step run again
        // takes only the checks that are kept, so it would pass that row by.
        if (!$main->exec('BEGIN IMMEDIATE')) {
            return Result::databaseFailure('Could not begin checking again the kept checks in parts: ' . $main->lastErrorMsg())->withCategory($category);
        }
        $waiting = $this->waitAgain($main, $logger, $category);
        if ($waiting->isFailure()) {
            $main->exec('ROLLBACK');

            return $waiting;
        }
        if (!$main->exec('COMMIT')) {
            $message = $main->lastErrorMsg();
            $main->exec('ROLLBACK');

            return Result::databaseFailure('Could not commit the kept checks in parts that wait to be checked again: ' . $message)->withCategory($category);
        }

        return Result::success(CountFormatter::withNoun($waiting->getValue(), 'kept check', 'kept checks') . ' in parts wait to be checked again against the audio.', LogLevel::Info)->withCategory($category);
    }

    /**
     * Sets every kept check in parts made before the rule to wait again, and has its row of New
     * Subtitles read again, inside the transaction {@see apply()} holds.
     *
     * @return Result<int> How many checks wait again.
     */
    private function waitAgain(SqliteConnection $main, LoggerInterface $logger, string $category): Result
    {
        // A main database without the media files' sizes and times, such as a bare test database,
        // has no video to tell gone, so every check in parts waits again.
        $hasVideos = (int) $main->querySingle(
            "SELECT COUNT(*) FROM pragma_table_info('media_files', 'main') WHERE name IN ('file_size', 'file_mtime', 'deleted_at')",
        ) === 3;
        $gone = $hasVideos ? self::VIDEO_GONE : '0';
        $found = (new SqliteRunnerFactory())->createStatementRunner($main, $logger)->fetchAll(
            /* sql-identifier: VIDEO_GONE is this class's literal SQL */
            "SELECT c.subject_key, c.new_subtitle_id, json_extract(c.result_json, '$.speedsTried') AS speeds, " . $gone . " AS gone FROM \"runtime\".\"cache_speech_checks\" c
              WHERE c.checked_at IS NOT NULL AND json_valid(c.result_json) AND json_type(c.result_json, '$.crossingLines') IS NULL
                AND json_array_length(c.result_json, '$.parts') > 1",
            [],
            'Read the kept checks against the audio in parts',
            $category,
        );
        if ($found->isFailure()) {
            return $found;
        }
        $checks = $found->getValue();

        $wait = $main->prepare('UPDATE "runtime"."cache_speech_checks" SET checked_at = NULL, result_json = :asked WHERE subject_key = :key AND checked_at IS NOT NULL');
        $drop = $main->prepare('DELETE FROM "runtime"."cache_speech_checks" WHERE subject_key = :key AND checked_at IS NOT NULL');
        $reread = $main->prepare('DELETE FROM "runtime"."cache_new_subtitle_alerts" WHERE new_subtitle_id = :row');
        if ($wait === false || $drop === false || $reread === false) {
            return Result::databaseFailure('Could not prepare the checks in parts to be checked again: ' . $main->lastErrorMsg())->withCategory($category);
        }
        $closeAll = static function () use ($wait, $drop, $reread): void {
            $wait->close();
            $drop->close();
            $reread->close();
        };
        $waiting = 0;
        foreach ($checks as $check) {
            $key = RowCast::string($check['subject_key']);
            if (RowCast::int($check['gone'] ?? 0) === 1) {
                $drop->reset();
                $drop->bindValue(':key', $key, SQLITE3_TEXT);
                $done = $drop->execute();
                $failed = 'Could not take away a kept check in parts of a video that is gone or changed: ';
            } else {
                $asked = self::askedJson(RowCast::nullableString($check['speeds'] ?? null));
                $wait->reset();
                $wait->bindValue(':key', $key, SQLITE3_TEXT);
                $wait->bindValue(':asked', $asked, $asked === null ? SQLITE3_NULL : SQLITE3_TEXT);
                $done = $wait->execute();
                $failed = 'Could not mark a kept check in parts to be checked again: ';
                $waiting++;
            }
            if ($done === false) {
                $message = $main->lastErrorMsg();
                $closeAll();

                return Result::databaseFailure($failed . $message)->withCategory($category);
            }
            $row = RowCast::nullableInt($check['new_subtitle_id'] ?? null);
            if ($row === null) {
                continue;
            }
            $reread->reset();
            $reread->bindValue(':row', $row, SQLITE3_INTEGER);
            if ($reread->execute() === false) {
                $message = $main->lastErrorMsg();
                $closeAll();

                return Result::databaseFailure('Could not have a New Subtitles row read again: ' . $message)->withCategory($category);
            }
        }
        $closeAll();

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
