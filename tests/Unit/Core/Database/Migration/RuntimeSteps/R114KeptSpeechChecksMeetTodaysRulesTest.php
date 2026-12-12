<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\RuntimeSteps;

use App\Core\Database\Migration\RuntimeSteps\R114KeptSpeechChecksMeetTodaysRules;
use App\Core\Database\Schema\RuntimeDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use PHPUnit\Framework\TestCase;

/**
 * Every check against the audio kept from before the step was settled under an older rule, so
 * it waits to be checked again with the same audio track and speeds, and its New Subtitles row is
 * read again, so no row keeps a green check or a Too few lines that today's rule does not give.
 * A check that waits already keeps its ask, and a check of a video that is gone is taken away.
 */
final class R114KeptSpeechChecksMeetTodaysRulesTest extends TestCase
{
    private const string DEFAULT_SPEEDS = '["none","25_23.976","23.976_25","25_24","24_25"]';

    public function testEveryKeptCheckWaitsToBeCheckedAgainAndItsRowIsReadAgain(): void
    {
        $main = self::database();
        $twoParts = '[[[[1,170]],1.0,0,false],[[[171,171]],1.0,-150000,true]]';
        $rows = [
            ['in-sync', 1, 2, '2026-12-01 10:05:00', self::check('[[[[1,1]],1.0,0,true]]', self::DEFAULT_SPEEDS)],
            ['too-few-lines', 2, null, '2026-12-01 10:05:00', self::check('[]', self::DEFAULT_SPEEDS, 'too_few_lines')],
            ['parts-under-the-crossing-rule', 3, null, '2026-12-01 10:05:00', substr(self::check($twoParts, self::DEFAULT_SPEEDS), 0, -1) . ',"crossingLines":0}'],
            ['speeds-chosen', 4, null, '2026-12-01 10:05:00', self::check('[[[[1,1]],1.0,300,true]]', '["none"]')],
            ['speeds-reordered', 5, null, '2026-12-01 10:05:00', self::check('[[[[1,1]],1.0,300,true]]', '["24_25","none","25_23.976","23.976_25","25_24"]')],
            ['not-json', 6, null, '2026-12-01 10:05:00', 'not json'],
            ['waits-already', 7, null, null, '{"asked":true,"speeds":["none"]}'],
            ['no-row', null, null, '2026-12-01 10:05:00', self::check('[]', self::DEFAULT_SPEEDS, 'too_few_lines')],
        ];
        self::insert($main, $rows);
        $step = new R114KeptSpeechChecksMeetTodaysRules();
        $logger = self::createStub(LoggerInterface::class);

        self::assertSame(114, $step->targetVersion());
        $applied = $step->apply($main, new RuntimeDdlOperations(), $logger);
        self::assertTrue($applied->isSuccess(), $applied->getMessage());
        self::assertStringStartsWith('7 kept check(s)', $applied->getMessage());
        self::assertTrue($step->apply($main, new RuntimeDdlOperations(), $logger)->isSuccess(), 'A second run finds nothing kept and changes nothing.');

        self::assertSame(
            'in-sync:waits track 2|no-row:waits|not-json:waits|parts-under-the-crossing-rule:waits|speeds-chosen:waits {"asked":true,"speeds":["none"]}'
            . '|speeds-reordered:waits|too-few-lines:waits|waits-already:waits {"asked":true,"speeds":["none"]}',
            $main->querySingle("SELECT group_concat(subject_key || ':' || CASE WHEN checked_at IS NULL THEN 'waits' || COALESCE(' ' || result_json, '') || COALESCE(' track ' || audio_stream, '') ELSE 'checked' END, '|') FROM (SELECT * FROM runtime.cache_speech_checks ORDER BY subject_key)"),
        );
        self::assertSame('7', $main->querySingle('SELECT group_concat(new_subtitle_id) FROM runtime.cache_new_subtitle_alerts'), 'Only the row whose check waited already keeps its kinds of alert.');
        $main->close();
    }

    /**
     * A kept check of a video that was deleted, or that changed since by its size and modified
     * time, is about a video that is gone, and nothing asks for a check under its key, so it is
     * taken away rather than checked again, which would read that video for nothing. Its row is
     * read again, because the kinds kept for it came from the old answer.
     */
    public function testAKeptCheckOfAVideoThatIsGoneOrChangedIsTakenAway(): void
    {
        $main = self::database(withVideos: true);
        self::assertTrue($main->exec("INSERT INTO media_files VALUES (1, 1000, 1700000000, NULL), (2, 2000, 1800000000, NULL), (3, 1000, 1700000000, '2026-12-05 10:00:00')"));
        $kept = self::check('[[[[1,1]],1.0,0,true]]', self::DEFAULT_SPEEDS);
        self::insert($main, [
            ['video-as-it-was', 10, null, '2026-12-01 10:05:00', $kept, 1],
            ['video-changed', 20, null, '2026-12-01 10:05:00', $kept, 2],
            ['video-deleted', 30, null, '2026-12-01 10:05:00', $kept, 3],
            ['video-not-in-the-library', 40, null, '2026-12-01 10:05:00', $kept, 4],
        ]);

        self::assertTrue((new R114KeptSpeechChecksMeetTodaysRules())->apply($main, new RuntimeDdlOperations(), self::createStub(LoggerInterface::class))->isSuccess());

        self::assertSame('video-as-it-was:waits', $main->querySingle("SELECT group_concat(subject_key || ':' || CASE WHEN checked_at IS NULL THEN 'waits' ELSE 'checked' END, '|') FROM runtime.cache_speech_checks"));
        self::assertSame(0, $main->querySingle('SELECT COUNT(*) FROM runtime.cache_new_subtitle_alerts'));
        $main->close();
    }

    /**
     * A step that stops partway keeps nothing it did, so no row keeps the kinds of alert of an
     * answer whose check waits again, which a run again would pass by, because it takes only the
     * kept checks.
     */
    public function testAStepThatStopsPartwayKeepsNothingAndTheRunAgainFinishes(): void
    {
        $main = self::database();
        self::insert($main, [
            ['a-first', 1, null, '2026-12-01 10:05:00', self::check('[]', self::DEFAULT_SPEEDS, 'too_few_lines')],
            ['b-second', 2, null, '2026-12-01 10:05:00', self::check('[]', self::DEFAULT_SPEEDS, 'too_few_lines')],
        ]);
        self::assertTrue($main->exec("CREATE TRIGGER runtime.stop_partway BEFORE UPDATE ON cache_speech_checks WHEN old.subject_key = 'b-second' BEGIN SELECT RAISE(ABORT, 'stopped partway'); END"));
        $step = new R114KeptSpeechChecksMeetTodaysRules();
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

    public function testARuntimeDatabaseWithoutChecksIsLeftAsItIs(): void
    {
        $main = new SqliteConnection(':memory:');
        self::assertTrue($main->exec("ATTACH DATABASE ':memory:' AS runtime"));

        self::assertTrue((new R114KeptSpeechChecksMeetTodaysRules())->apply($main, new RuntimeDdlOperations(), self::createStub(LoggerInterface::class))->isSuccess());
        $main->close();
    }

    private static function database(bool $withVideos = false): SqliteConnection
    {
        $main = new SqliteConnection(':memory:');
        self::assertTrue($main->exec("ATTACH DATABASE ':memory:' AS runtime"));
        if ($withVideos) {
            self::assertTrue($main->exec('CREATE TABLE media_files (id INTEGER PRIMARY KEY, file_size INTEGER NOT NULL, file_mtime INTEGER NOT NULL, deleted_at TEXT)'));
        }
        self::assertTrue($main->exec('CREATE TABLE runtime.cache_speech_checks (subject_key TEXT PRIMARY KEY, media_file_id INTEGER NOT NULL, video_stamp TEXT NOT NULL, new_subtitle_id INTEGER, audio_stream INTEGER, asked_by_person INTEGER NOT NULL DEFAULT 0, asked_at TEXT NOT NULL, checked_at TEXT, result_json TEXT)'));
        self::assertTrue($main->exec('CREATE TABLE runtime.cache_new_subtitle_alerts (new_subtitle_id INTEGER PRIMARY KEY, alert_kinds INTEGER NOT NULL)'));

        return $main;
    }

    /** @param list<array{0: string, 1: int|null, 2: int|null, 3: string|null, 4: string, 5?: int}> $rows */
    private static function insert(SqliteConnection $main, array $rows): void
    {
        foreach ($rows as $row) {
            [$key, $id, $audio, $checkedAt, $json] = $row;
            $statement = $main->prepare("INSERT INTO runtime.cache_speech_checks (subject_key, media_file_id, video_stamp, new_subtitle_id, audio_stream, asked_at, checked_at, result_json)
                VALUES (:key, :video, '1000:1700000000', :id, :audio, '2026-12-01 10:00:00', :checked, :json)");
            self::assertNotFalse($statement);
            $statement->bindValue(':key', $key, SQLITE3_TEXT);
            $statement->bindValue(':video', $row[5] ?? 1, SQLITE3_INTEGER);
            $statement->bindValue(':id', $id, $id === null ? SQLITE3_NULL : SQLITE3_INTEGER);
            $statement->bindValue(':audio', $audio, $audio === null ? SQLITE3_NULL : SQLITE3_INTEGER);
            $statement->bindValue(':checked', $checkedAt, $checkedAt === null ? SQLITE3_NULL : SQLITE3_TEXT);
            $statement->bindValue(':json', $json, SQLITE3_TEXT);
            self::assertNotFalse($statement->execute());
            if ($id !== null) {
                self::assertTrue($main->exec("INSERT INTO runtime.cache_new_subtitle_alerts VALUES ($id, 64)"));
            }
        }
    }

    private static function check(string $parts, string $speeds, ?string $refusal = null): string
    {
        $refused = $refusal ?? ($parts === '[]' ? 'no_clear_offset' : null);

        return '{"waiting":false,"refusal":' . ($refused === null ? 'null' : '"' . $refused . '"') . ',"parts":' . $parts . ',"lineCount":213,"speedsTried":' . $speeds . '}';
    }
}
