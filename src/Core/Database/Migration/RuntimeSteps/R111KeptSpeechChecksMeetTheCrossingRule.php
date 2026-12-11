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
use App\Core\Utils\Json;
use App\Core\Utils\RowCast;

/**
 * Applies the rule that refuses an answer whose parts cross to every check kept from before it,
 * so a kept answer never offers a sync the rule would refuse. A check that moves the lines in one
 * part or none crosses nothing, and a check made under the rule holds `crossingLines`, so both
 * stay as they are. A check from before the rule that moves the lines in several parts holds no
 * times of the lines, which the rule counts by, so it waits to be checked again with the audio
 * track and the speeds it tried. The check then runs from the video's kept speech profile, which
 * reads no audio, and reads the video again only where that profile is gone. Its row of New
 * Subtitles is read again, because the kinds of alert kept for it came from the old answer.
 */
final class R111KeptSpeechChecksMeetTheCrossingRule implements RuntimeMigrationStep
{
    /** The speeds a check tries when a person chose none, which a waiting check asks for with no speeds. */
    private const array UNCHOSEN_SPEEDS = ['none', '25_23.976', '23.976_25', '25_24', '24_25'];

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
        $found = (new SqliteRunnerFactory())->createStatementRunner($main, $logger)->fetchAll(
            "SELECT subject_key, new_subtitle_id, json_extract(result_json, '$.speedsTried') AS speeds FROM \"runtime\".\"cache_speech_checks\"
              WHERE checked_at IS NOT NULL AND json_valid(result_json) AND json_type(result_json, '$.crossingLines') IS NULL
                AND json_array_length(result_json, '$.parts') > 1",
            [],
            'Read the kept checks against the audio in parts',
            $category,
        );
        if ($found->isFailure()) {
            return $found;
        }
        $checks = $found->getValue();

        $wait = $main->prepare('UPDATE "runtime"."cache_speech_checks" SET checked_at = NULL, result_json = :asked WHERE subject_key = :key AND checked_at IS NOT NULL');
        $reread = $main->prepare('DELETE FROM "runtime"."cache_new_subtitle_alerts" WHERE new_subtitle_id = :row');
        if ($wait === false || $reread === false) {
            return Result::databaseFailure('Could not prepare the checks in parts to be checked again: ' . $main->lastErrorMsg())->withCategory($category);
        }
        foreach ($checks as $check) {
            $asked = self::askedJson(RowCast::nullableString($check['speeds'] ?? null));
            $wait->reset();
            $wait->bindValue(':key', RowCast::string($check['subject_key']), SQLITE3_TEXT);
            $wait->bindValue(':asked', $asked, $asked === null ? SQLITE3_NULL : SQLITE3_TEXT);
            if ($wait->execute() === false) {
                $message = $main->lastErrorMsg();
                $wait->close();
                $reread->close();

                return Result::databaseFailure('Could not mark a kept check in parts to be checked again: ' . $message)->withCategory($category);
            }
            $row = RowCast::nullableInt($check['new_subtitle_id'] ?? null);
            if ($row === null) {
                continue;
            }
            $reread->reset();
            $reread->bindValue(':row', $row, SQLITE3_INTEGER);
            if ($reread->execute() === false) {
                $message = $main->lastErrorMsg();
                $wait->close();
                $reread->close();

                return Result::databaseFailure('Could not have a New Subtitles row read again: ' . $message)->withCategory($category);
            }
        }
        $wait->close();
        $reread->close();

        return Result::success(count($checks) . ' kept check(s) in parts wait to be checked again against the audio.', LogLevel::Info)->withCategory($category);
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
