<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\RuntimeSteps;

use App\Core\Database\Migration\RuntimeSteps\R119SpeechReadOnTheClockFromZero;
use App\Core\Database\Schema\RuntimeDdlOperations;
use App\Core\Database\Schema\RuntimeSchema;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use App\Streaming\SourceFacts;
use PHPUnit\Framework\TestCase;

/**
 * 685 2: a speech profile kept before the player counted from 0 was read on the file's own clock,
 * so the profile and the settled checks of every video whose clock starts far from 0 are taken
 * away, to be read again when asked for. A video whose clock starts near 0 keeps both, a check that
 * waits keeps its ask, and the New Subtitles row of a check taken away is read again.
 */
final class R119SpeechReadOnTheClockFromZeroTest extends TestCase
{
    /** A video of each kind, by its id, with the delays MediaInfo gives its video and audio tracks. */
    private const array VIDEOS = [
        // An MKV cut at 10:00 out of a longer recording.
        1 => [[600.0], [600.0]],
        // A transport stream that ffmpeg wrote.
        2 => [[1.478], [1.4]],
        // An MKV whose picture starts after its sound by a few frames.
        3 => [[0.067], [0.0]],
        // A file whose sound starts a second after its picture, so its clock starts at 0.
        4 => [[0.0], [1.0]],
        // A recording that starts just before its clock wraps, which MediaInfo reads below 0.
        5 => [[-21.6], [-21.6]],
        // A clock that starts exactly at the line.
        6 => [[0.5], [0.5]],
        // A file whose MediaInfo gives no delay, which says nothing of its clock.
        7 => [[null], [null]],
    ];

    public function testTheSpeechOfEveryVideoWhoseClockStartsFarFromZeroIsReadAgain(): void
    {
        $main = self::database();
        foreach (array_keys(self::VIDEOS) as $id) {
            self::assertTrue($main->exec("INSERT INTO runtime.cache_speech_profiles (media_file_id, file_size, file_mtime, audio_stream, audio_layout, audio_codec, audio_title, track_reason, channel, top_db, profile, read_at, read_ms, used_at)
                VALUES ($id, 1000, 1700000000, 0, 'stereo', 'AAC', '', 'only', 'downmix', -10.0, x'00', '2026-12-10 10:00:00', 1, '2026-12-10 10:00:00')"));
            self::assertTrue($main->exec("INSERT INTO runtime.cache_speech_checks (subject_key, media_file_id, video_stamp, new_subtitle_id, asked_at, checked_at, result_json)
                VALUES ('checked-$id', $id, '1000:1700000000', $id, '2026-12-10 10:00:00', '2026-12-10 10:05:00', '{}'),
                       ('waits-$id', $id, '1000:1700000000', NULL, '2026-12-10 10:00:00', NULL, '{\"asked\":true,\"speeds\":[\"none\"]}')"));
            self::assertTrue($main->exec("INSERT INTO runtime.cache_new_subtitle_alerts (new_subtitle_id, alert_kinds) VALUES ($id, 64)"));
        }
        $step = new R119SpeechReadOnTheClockFromZero();
        $logger = self::createStub(LoggerInterface::class);

        self::assertSame(119, $step->targetVersion());
        $applied = $step->apply($main, new RuntimeDdlOperations(), $logger);
        self::assertTrue($applied->isSuccess(), $applied->getMessage());
        self::assertStringStartsWith('4 speech profile(s)', $applied->getMessage());
        self::assertTrue($step->apply($main, new RuntimeDdlOperations(), $logger)->isSuccess(), 'A second run finds nothing more and changes nothing.');

        self::assertSame('3,4,7', $main->querySingle('SELECT group_concat(media_file_id) FROM (SELECT media_file_id FROM runtime.cache_speech_profiles ORDER BY 1)'));
        self::assertSame(
            'checked-3,checked-4,checked-7,waits-1,waits-2,waits-3,waits-4,waits-5,waits-6,waits-7',
            $main->querySingle('SELECT group_concat(subject_key) FROM (SELECT subject_key FROM runtime.cache_speech_checks ORDER BY 1)'),
        );
        self::assertSame('3,4,7', $main->querySingle('SELECT group_concat(new_subtitle_id) FROM (SELECT new_subtitle_id FROM runtime.cache_new_subtitle_alerts ORDER BY 1)'));
        $main->close();
    }

    /** The step takes the files the player plays from 0, by the same line. */
    public function testTheStepDrawsThePlayersLine(): void
    {
        self::assertSame(SourceFacts::FAR_SECONDS, R119SpeechReadOnTheClockFromZero::FAR_SECONDS);
    }

    /** A step that stops partway keeps nothing it did, so no row keeps the alerts of a check that is gone. */
    public function testAStepThatStopsPartwayKeepsNothing(): void
    {
        $main = self::database();
        self::assertTrue($main->exec("INSERT INTO runtime.cache_speech_profiles (media_file_id, file_size, file_mtime, audio_stream, audio_layout, audio_codec, audio_title, track_reason, channel, top_db, profile, read_at, read_ms, used_at)
            VALUES (1, 1000, 1700000000, 0, 'stereo', 'AAC', '', 'only', 'downmix', -10.0, x'00', '2026-12-10 10:00:00', 1, '2026-12-10 10:00:00')"));
        self::assertTrue($main->exec("INSERT INTO runtime.cache_speech_checks (subject_key, media_file_id, video_stamp, new_subtitle_id, asked_at, checked_at, result_json)
            VALUES ('checked-1', 1, '1000:1700000000', 1, '2026-12-10 10:00:00', '2026-12-10 10:05:00', '{}')"));
        self::assertTrue($main->exec('INSERT INTO runtime.cache_new_subtitle_alerts (new_subtitle_id, alert_kinds) VALUES (1, 64)'));
        self::assertTrue($main->exec("CREATE TRIGGER runtime.stop_partway BEFORE DELETE ON cache_speech_profiles BEGIN SELECT RAISE(ABORT, 'stopped partway'); END"));
        $step = new R119SpeechReadOnTheClockFromZero();
        $logger = self::createStub(LoggerInterface::class);

        self::assertTrue($step->apply($main, new RuntimeDdlOperations(), $logger)->isFailure());
        self::assertSame([1, 1, 1], [
            $main->querySingle('SELECT COUNT(*) FROM runtime.cache_speech_profiles'),
            $main->querySingle('SELECT COUNT(*) FROM runtime.cache_speech_checks'),
            $main->querySingle('SELECT COUNT(*) FROM runtime.cache_new_subtitle_alerts'),
        ]);

        self::assertTrue($main->exec('DROP TRIGGER runtime.stop_partway'));
        self::assertTrue($step->apply($main, new RuntimeDdlOperations(), $logger)->isSuccess());
        self::assertSame(0, $main->querySingle('SELECT COUNT(*) FROM runtime.cache_speech_profiles'));
        $main->close();
    }

    public function testADatabaseWithoutProfilesOrDelaysIsLeftAsItIs(): void
    {
        $bare = new SqliteConnection(':memory:');
        self::assertTrue($bare->exec("ATTACH DATABASE ':memory:' AS runtime"));
        self::assertTrue((new R119SpeechReadOnTheClockFromZero())->apply($bare, new RuntimeDdlOperations(), self::createStub(LoggerInterface::class))->isSuccess());
        $bare->close();

        $noDelays = new SqliteConnection(':memory:');
        self::assertTrue($noDelays->exec("ATTACH DATABASE ':memory:' AS runtime"));
        foreach ([...RuntimeSchema::speechProfileStatements(), ...RuntimeSchema::owedSpeechProfileStatements()] as $sql) {
            self::assertTrue($noDelays->exec($sql));
        }
        self::assertTrue((new R119SpeechReadOnTheClockFromZero())->apply($noDelays, new RuntimeDdlOperations(), self::createStub(LoggerInterface::class))->isSuccess());
        $noDelays->close();
    }

    private static function database(): SqliteConnection
    {
        $main = new SqliteConnection(':memory:');
        self::assertTrue($main->exec("ATTACH DATABASE ':memory:' AS runtime"));
        foreach ([...RuntimeSchema::speechProfileStatements(), ...RuntimeSchema::owedSpeechProfileStatements(), ...RuntimeSchema::speechCheckStatements()] as $sql) {
            self::assertTrue($main->exec($sql));
        }
        self::assertTrue($main->exec('CREATE TABLE runtime.cache_new_subtitle_alerts (new_subtitle_id INTEGER PRIMARY KEY, alert_kinds INTEGER NOT NULL)'));
        self::assertTrue($main->exec('CREATE TABLE mediainfo_video_tracks (id INTEGER PRIMARY KEY, media_file_id INTEGER NOT NULL, delay REAL)'));
        self::assertTrue($main->exec('CREATE TABLE mediainfo_audio_tracks (id INTEGER PRIMARY KEY, media_file_id INTEGER NOT NULL, delay REAL)'));
        foreach (self::VIDEOS as $id => [$video, $audio]) {
            foreach ($video as $delay) {
                self::assertTrue($main->exec(sprintf('INSERT INTO mediainfo_video_tracks (media_file_id, delay) VALUES (%d, %s)', $id, $delay === null ? 'NULL' : (string) $delay)));
            }
            foreach ($audio as $delay) {
                self::assertTrue($main->exec(sprintf('INSERT INTO mediainfo_audio_tracks (media_file_id, delay) VALUES (%d, %s)', $id, $delay === null ? 'NULL' : (string) $delay)));
            }
        }

        return $main;
    }
}
