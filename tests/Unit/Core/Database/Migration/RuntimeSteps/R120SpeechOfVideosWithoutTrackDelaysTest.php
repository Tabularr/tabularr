<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database\Migration\RuntimeSteps;

use App\Core\Database\Migration\RuntimeSteps\R120SpeechOfVideosWithoutTrackDelays;
use App\Core\Database\Schema\RuntimeDdlOperations;
use App\Core\Database\Schema\RuntimeSchema;
use App\Core\Database\SqliteConnection;
use App\Core\Logging\LoggerInterface;
use PHPUnit\Framework\TestCase;

/**
 * 699 6: the player and the speech reader take the start of a file's clock from ffprobe where
 * MediaInfo gives no track delay, as after a fast read, so a speech profile such a video kept from
 * before the clock from 0 may be on its own clock, which step 119 could not see. Its profile and its
 * settled checks are taken away by 119's rule, to be read again when asked for, and a check that
 * waits keeps its ask.
 */
final class R120SpeechOfVideosWithoutTrackDelaysTest extends TestCase
{
    /** A video of each kind, by its id, with the delays MediaInfo gives its video and audio tracks, or null for no track. */
    private const array VIDEOS = [
        // A video whose delays say its clock starts at 0.
        1 => [[0.0], [0.0]],
        // An MKV cut at 10:00, which step 119 took.
        2 => [[600.0], [600.0]],
        // A video read fast, whose tracks carry no delay.
        3 => [[null], [null]],
        // A video whose picture gives a delay and whose sound gives none.
        4 => [[0.067], [null]],
        // A video MediaInfo has not read, which has no track rows.
        5 => null,
    ];

    public function testTheSpeechOfEveryVideoWhoseTracksGiveNoDelayIsReadAgain(): void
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
        $step = new R120SpeechOfVideosWithoutTrackDelays();
        $logger = self::createStub(LoggerInterface::class);

        self::assertSame(120, $step->targetVersion());
        $applied = $step->apply($main, new RuntimeDdlOperations(), $logger);
        self::assertTrue($applied->isSuccess(), $applied->getMessage());
        self::assertStringStartsWith('2 speech profile(s)', $applied->getMessage());
        self::assertTrue($step->apply($main, new RuntimeDdlOperations(), $logger)->isSuccess(), 'A second run finds nothing more and changes nothing.');

        self::assertSame('1,2,4', $main->querySingle('SELECT group_concat(media_file_id) FROM (SELECT media_file_id FROM runtime.cache_speech_profiles ORDER BY 1)'));
        self::assertSame(
            'checked-1,checked-2,checked-4,waits-1,waits-2,waits-3,waits-4,waits-5',
            $main->querySingle('SELECT group_concat(subject_key) FROM (SELECT subject_key FROM runtime.cache_speech_checks ORDER BY 1)'),
        );
        self::assertSame('1,2,4', $main->querySingle('SELECT group_concat(new_subtitle_id) FROM (SELECT new_subtitle_id FROM runtime.cache_new_subtitle_alerts ORDER BY 1)'));
        $main->close();
    }

    /** A step that stops partway keeps nothing it did, so no row keeps the alerts of a check that is gone. */
    public function testAStepThatStopsPartwayKeepsNothing(): void
    {
        $main = self::database();
        self::assertTrue($main->exec("INSERT INTO runtime.cache_speech_profiles (media_file_id, file_size, file_mtime, audio_stream, audio_layout, audio_codec, audio_title, track_reason, channel, top_db, profile, read_at, read_ms, used_at)
            VALUES (3, 1000, 1700000000, 0, 'stereo', 'AAC', '', 'only', 'downmix', -10.0, x'00', '2026-12-10 10:00:00', 1, '2026-12-10 10:00:00')"));
        self::assertTrue($main->exec("INSERT INTO runtime.cache_speech_checks (subject_key, media_file_id, video_stamp, new_subtitle_id, asked_at, checked_at, result_json)
            VALUES ('checked-3', 3, '1000:1700000000', 3, '2026-12-10 10:00:00', '2026-12-10 10:05:00', '{}')"));
        self::assertTrue($main->exec('INSERT INTO runtime.cache_new_subtitle_alerts (new_subtitle_id, alert_kinds) VALUES (3, 64)'));
        self::assertTrue($main->exec("CREATE TRIGGER runtime.stop_partway BEFORE DELETE ON cache_speech_profiles BEGIN SELECT RAISE(ABORT, 'stopped partway'); END"));
        $step = new R120SpeechOfVideosWithoutTrackDelays();
        $logger = self::createStub(LoggerInterface::class);

        self::assertTrue($step->apply($main, new RuntimeDdlOperations(), $logger)->isFailure());
        self::assertSame([1, 1, 1], [
            $main->querySingle('SELECT COUNT(*) FROM runtime.cache_speech_profiles'),
            $main->querySingle('SELECT COUNT(*) FROM runtime.cache_speech_checks'),
            $main->querySingle('SELECT COUNT(*) FROM runtime.cache_new_subtitle_alerts'),
        ]);
        $main->close();
    }

    public function testADatabaseWithoutProfilesOrTracksIsLeftAsItIs(): void
    {
        $bare = new SqliteConnection(':memory:');
        self::assertTrue($bare->exec("ATTACH DATABASE ':memory:' AS runtime"));
        self::assertTrue((new R120SpeechOfVideosWithoutTrackDelays())->apply($bare, new RuntimeDdlOperations(), self::createStub(LoggerInterface::class))->isSuccess());
        $bare->close();

        $noTracks = new SqliteConnection(':memory:');
        self::assertTrue($noTracks->exec("ATTACH DATABASE ':memory:' AS runtime"));
        foreach ([...RuntimeSchema::speechProfileStatements(), ...RuntimeSchema::owedSpeechProfileStatements()] as $sql) {
            self::assertTrue($noTracks->exec($sql));
        }
        self::assertTrue($noTracks->exec("INSERT INTO runtime.cache_speech_profiles (media_file_id, file_size, file_mtime, audio_stream, audio_layout, audio_codec, audio_title, track_reason, channel, top_db, profile, read_at, read_ms, used_at)
            VALUES (3, 1000, 1700000000, 0, 'stereo', 'AAC', '', 'only', 'downmix', -10.0, x'00', '2026-12-10 10:00:00', 1, '2026-12-10 10:00:00')"));
        self::assertTrue((new R120SpeechOfVideosWithoutTrackDelays())->apply($noTracks, new RuntimeDdlOperations(), self::createStub(LoggerInterface::class))->isSuccess());
        self::assertSame(1, $noTracks->querySingle('SELECT COUNT(*) FROM runtime.cache_speech_profiles'), 'A database without MediaInfo tables says nothing of any clock.');
        $noTracks->close();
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
        foreach (self::VIDEOS as $id => $tracks) {
            [$video, $audio] = $tracks ?? [[], []];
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
