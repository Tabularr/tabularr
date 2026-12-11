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

    /**
     * A step that stops partway, here because the second row's alerts cannot be deleted, keeps
     * nothing it did, so no check waits while its row keeps the kinds of alert of the old answer,
     * which a run again would pass by, because it takes only the checks that are kept.
     */
    public function testAStepThatStopsPartwayKeepsNothingAndTheRunAgainFinishes(): void
    {
        $main = new SqliteConnection(':memory:');
        self::assertTrue($main->exec("ATTACH DATABASE ':memory:' AS runtime"));
        self::assertTrue($main->exec('CREATE TABLE runtime.cache_speech_checks (subject_key TEXT PRIMARY KEY, new_subtitle_id INTEGER, audio_stream INTEGER, asked_at TEXT NOT NULL, checked_at TEXT, result_json TEXT)'));
        self::assertTrue($main->exec('CREATE TABLE runtime.cache_new_subtitle_alerts (new_subtitle_id INTEGER PRIMARY KEY, alert_kinds INTEGER NOT NULL)'));
        $twoParts = '[[[[1,170]],1.0,0,false],[[[171,171]],1.0,-150000,true]]';
        foreach (['a-first' => 1, 'b-second' => 2] as $key => $id) {
            $statement = $main->prepare("INSERT INTO runtime.cache_speech_checks VALUES (:key, :id, NULL, '2026-12-01 10:00:00', '2026-12-01 10:05:00', :json)");
            self::assertNotFalse($statement);
            $statement->bindValue(':key', $key, SQLITE3_TEXT);
            $statement->bindValue(':id', $id, SQLITE3_INTEGER);
            $statement->bindValue(':json', self::check($twoParts, self::DEFAULT_SPEEDS), SQLITE3_TEXT);
            self::assertNotFalse($statement->execute());
            self::assertTrue($main->exec("INSERT INTO runtime.cache_new_subtitle_alerts VALUES ($id, 64)"));
        }
        self::assertTrue($main->exec("CREATE TRIGGER runtime.stop_partway BEFORE DELETE ON cache_new_subtitle_alerts WHEN old.new_subtitle_id = 2 BEGIN SELECT RAISE(ABORT, 'stopped partway'); END"));
        $step = new R111KeptSpeechChecksMeetTheCrossingRule();
        $logger = self::createStub(LoggerInterface::class);

        self::assertTrue($step->apply($main, new RuntimeDdlOperations(), $logger)->isFailure());
        self::assertSame(0, $main->querySingle('SELECT COUNT(*) FROM runtime.cache_speech_checks WHERE checked_at IS NULL'));
        self::assertSame(2, $main->querySingle('SELECT COUNT(*) FROM runtime.cache_new_subtitle_alerts'));

        self::assertTrue($main->exec('DROP TRIGGER runtime.stop_partway'));
        self::assertTrue($step->apply($main, new RuntimeDdlOperations(), $logger)->isSuccess());
        self::assertSame(2, $main->querySingle('SELECT COUNT(*) FROM runtime.cache_speech_checks WHERE checked_at IS NULL'));
        self::assertSame(0, $main->querySingle('SELECT COUNT(*) FROM runtime.cache_new_subtitle_alerts'));
        $main->close();
    }

    /**
     * A kept check in parts of a video that was deleted, or that changed since, by its size and
     * modified time, is about a video that is gone, and nothing asks for a check under its key, so
     * it is taken away rather than checked again, which would read that video again for nothing.
     * Its row of New Subtitles is read again, because the kinds kept for it came from the old answer.
     * A check in one part of a changed video is not one the rule touches, so it stays.
     */
    public function testAKeptCheckInPartsOfAVideoThatIsGoneOrChangedIsTakenAway(): void
    {
        $main = new SqliteConnection(':memory:');
        self::assertTrue($main->exec("ATTACH DATABASE ':memory:' AS runtime"));
        self::assertTrue($main->exec('CREATE TABLE media_files (id INTEGER PRIMARY KEY, file_size INTEGER NOT NULL, file_mtime INTEGER NOT NULL, deleted_at TEXT)'));
        self::assertTrue($main->exec("INSERT INTO media_files VALUES (1, 1000, 1700000000, NULL), (2, 2000, 1800000000, NULL), (3, 1000, 1700000000, '2026-12-05 10:00:00')"));
        self::assertTrue($main->exec('CREATE TABLE runtime.cache_speech_checks (subject_key TEXT PRIMARY KEY, media_file_id INTEGER NOT NULL, video_stamp TEXT NOT NULL, new_subtitle_id INTEGER, audio_stream INTEGER, asked_at TEXT NOT NULL, checked_at TEXT, result_json TEXT)'));
        self::assertTrue($main->exec('CREATE TABLE runtime.cache_new_subtitle_alerts (new_subtitle_id INTEGER PRIMARY KEY, alert_kinds INTEGER NOT NULL)'));
        $twoParts = '[[[[1,170]],1.0,0,false],[[[171,171]],1.0,-150000,true]]';
        $rows = [
            ['video-as-it-was', 1, 10, $twoParts],
            ['video-changed', 2, 20, $twoParts],
            ['video-deleted', 3, 30, $twoParts],
            ['video-not-in-the-library', 4, 40, $twoParts],
            ['video-changed-one-part', 2, 50, '[[[[1,1]],1.0,2000,true]]'],
        ];
        foreach ($rows as [$key, $video, $id, $parts]) {
            $statement = $main->prepare("INSERT INTO runtime.cache_speech_checks VALUES (:key, :video, '1000:1700000000', :id, NULL, '2026-12-01 10:00:00', '2026-12-01 10:05:00', :json)");
            self::assertNotFalse($statement);
            $statement->bindValue(':key', $key, SQLITE3_TEXT);
            $statement->bindValue(':video', $video, SQLITE3_INTEGER);
            $statement->bindValue(':id', $id, SQLITE3_INTEGER);
            $statement->bindValue(':json', self::check($parts, self::DEFAULT_SPEEDS), SQLITE3_TEXT);
            self::assertNotFalse($statement->execute());
            self::assertTrue($main->exec("INSERT INTO runtime.cache_new_subtitle_alerts VALUES ($id, 64)"));
        }

        self::assertTrue((new R111KeptSpeechChecksMeetTheCrossingRule())->apply($main, new RuntimeDdlOperations(), self::createStub(LoggerInterface::class))->isSuccess());

        self::assertSame(
            'video-as-it-was:waits|video-changed-one-part:checked',
            $main->querySingle("SELECT group_concat(subject_key || ':' || CASE WHEN checked_at IS NULL THEN 'waits' ELSE 'checked' END, '|') FROM (SELECT * FROM runtime.cache_speech_checks ORDER BY subject_key)"),
        );
        self::assertSame('50', $main->querySingle('SELECT group_concat(new_subtitle_id) FROM runtime.cache_new_subtitle_alerts'), 'Each row whose check went is read again.');
        $main->close();
    }

    private static function check(string $parts, string $speeds): string
    {
        return '{"waiting":false,"refusal":' . ($parts === '[]' ? '"no_clear_offset"' : 'null') . ',"parts":' . $parts . ',"lineCount":213,"speedsTried":' . $speeds . '}';
    }
}
