<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\RuntimeSteps;

use App\Core\Database\Migration\RuntimeSteps\R111KeptSpeechChecksMeetTheCrossingRule;
use App\Core\Database\Schema\RuntimeDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use PHPUnit\Framework\TestCase;

/**
 * A kept check whose answer moves the lines in several parts was made before the rule that refuses
 * parts that cross, and it holds no times of the lines, so it waits to be checked again with the
 * same audio track and speeds, and its New Subtitles row is read again. A check that moves the
 * lines in one part or none crosses nothing, and one made under the rule holds its count, so both
 * stay as they are.
 */
final class R111KeptSpeechChecksMeetTheCrossingRuleTest extends TestCase
{
    private const string DEFAULT_SPEEDS = '["none","25_23.976","23.976_25","25_24","24_25"]';

    public function testAKeptCheckInSeveralPartsWaitsToBeCheckedAgainAndTheOthersStay(): void
    {
        $main = new SqliteConnection(':memory:');
        self::assertTrue($main->exec("ATTACH DATABASE ':memory:' AS runtime"));
        self::assertTrue($main->exec('CREATE TABLE runtime.cache_speech_checks (subject_key TEXT PRIMARY KEY, new_subtitle_id INTEGER, audio_stream INTEGER, asked_at TEXT NOT NULL, checked_at TEXT, result_json TEXT)'));
        self::assertTrue($main->exec('CREATE TABLE runtime.cache_new_subtitle_alerts (new_subtitle_id INTEGER PRIMARY KEY, alert_kinds INTEGER NOT NULL)'));
        $twoParts = '[[[[1,170]],1.0,0,false],[[[171,171]],1.0,-150000,true]]';
        $rows = [
            ['parts-default', 1, 2, self::check($twoParts, self::DEFAULT_SPEEDS)],
            ['parts-chosen', 2, null, self::check($twoParts, '["none"]')],
            ['one-part', 3, null, self::check('[[[[1,1]],1.0,2000,true]]', self::DEFAULT_SPEEDS)],
            ['refused', 4, null, self::check('[]', self::DEFAULT_SPEEDS)],
            ['under-the-rule', 5, null, substr(self::check($twoParts, self::DEFAULT_SPEEDS), 0, -1) . ',"crossingLines":0}'],
        ];
        foreach ($rows as [$key, $id, $audio, $json]) {
            $statement = $main->prepare("INSERT INTO runtime.cache_speech_checks VALUES (:key, :id, :audio, '2026-12-01 10:00:00', '2026-12-01 10:05:00', :json)");
            self::assertNotFalse($statement);
            $statement->bindValue(':key', $key, SQLITE3_TEXT);
            $statement->bindValue(':id', $id, SQLITE3_INTEGER);
            $statement->bindValue(':audio', $audio, $audio === null ? SQLITE3_NULL : SQLITE3_INTEGER);
            $statement->bindValue(':json', $json, SQLITE3_TEXT);
            self::assertNotFalse($statement->execute());
            self::assertTrue($main->exec("INSERT INTO runtime.cache_new_subtitle_alerts VALUES ($id, 64)"));
        }
        $step = new R111KeptSpeechChecksMeetTheCrossingRule();
        $logger = self::createStub(LoggerInterface::class);

        self::assertSame(111, $step->targetVersion());
        self::assertTrue($step->apply($main, new RuntimeDdlOperations(), $logger)->isSuccess());
        self::assertTrue($step->apply($main, new RuntimeDdlOperations(), $logger)->isSuccess());

        self::assertSame(
            'one-part:checked|parts-chosen:waits {"asked":true,"speeds":["none"]}|parts-default:waits track 2|refused:checked|under-the-rule:checked',
            $main->querySingle("SELECT group_concat(subject_key || ':' || CASE WHEN checked_at IS NULL THEN 'waits' || COALESCE(' ' || result_json, '') || COALESCE(' track ' || audio_stream, '') ELSE 'checked' END, '|') FROM (SELECT * FROM runtime.cache_speech_checks ORDER BY subject_key)"),
        );
        self::assertSame('3,4,5', $main->querySingle('SELECT group_concat(new_subtitle_id) FROM (SELECT new_subtitle_id FROM runtime.cache_new_subtitle_alerts ORDER BY new_subtitle_id)'));
        $main->close();
    }

    private static function check(string $parts, string $speeds): string
    {
        return '{"waiting":false,"refusal":' . ($parts === '[]' ? '"no_clear_offset"' : 'null') . ',"parts":' . $parts . ',"lineCount":213,"speedsTried":' . $speeds . '}';
    }
}
