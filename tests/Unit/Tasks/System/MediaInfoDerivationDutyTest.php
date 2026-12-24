<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\System;

use App\Config\Config;
use App\Core\Database\MainDatabase;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\RowCast;
use App\Core\Utils\SystemMonotonicClock;
use App\Library\Exclusions\ScanExclusionPolicy;
use App\Library\Exclusions\ScanExclusionPolicyFactory;
use App\MediaInfo\Database\MediaInfoRepository;
use App\MediaInfo\MediaInfoDerivation;
use App\MediaInfo\Models\MediaInfoRecord;
use App\MediaInfo\Services\MediaInfoReadFollowUp;
use App\Tasks\Jobs\ActiveLibraryScans;
use App\Tasks\Jobs\TaskJobRepository;
use App\Tasks\System\MediaInfoDerivationDuty;
use Override;
use PHPUnit\Framework\TestCase;
use Tests\Support\Clock\SettableMonotonicClock;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Mirrors: src/Tasks/System/MediaInfoDerivationDuty.php
 *
 * 762 1 VERSIONED-DERIVATION: a database of a released version holds the values MediaInfo gave, and
 * the duty works them out by the present rules to the values the retired steps 341, 342, 344, and 346
 * gave the same rows, with the rows of those steps' own tests: the lab's films whose clock starts at
 * 10:00 (2026-12-16), the MP4 whose edit list starts at 10:00 and its variable frame rate copy, read
 * by MediaInfo 24.01 (2026-12-17), and the bitrate shapes of 735's item 5 on lab guest 1433. A second
 * pass changes nothing, no MediaInfo History snapshot is taken, and the duty waits while a library
 * scan runs or waits.
 */
final class MediaInfoDerivationDutyTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const string NOW = '2026-12-17 00:00:00';

    private MainDatabase $main;

    private SqliteConnection $db;

    private SettableMonotonicClock $clock;

    private SpyLogger $logger;

    private bool $scanning = false;

    private int $running = 0;

    private int $queued = 0;

    /** @var list<int> How long the duty rested after each batch, in milliseconds. */
    private array $rests = [];

    /** @var (\Closure(): void)|null What a task does while the duty rests. */
    private ?\Closure $onRest = null;

    private ?MediaInfoReadFollowUp $followUp = null;

    /** @var list<int> The files the follow-up of a read was given. */
    private array $followedUp = [];

    protected function setUp(): void
    {
        $dir = $this->createTemporaryDirectory('mediainfo-derivation-duty');
        $config = self::createStub(Config::class);
        $config->method('getDbDir')->willReturn($dir);
        $this->logger = new SpyLogger();
        $this->main = new MainDatabase(new SystemMonotonicClock(), $config, $this->logger);
        $this->db = $this->main->getDb();
        (new CurrentSchema($this->main, new SchemaDdlOperations($this->main, $this->logger)))->create();
        $this->clock = new SettableMonotonicClock();
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    /** The files of the retired step 341's test: an MKV made by FFmpeg and by mkvmerge whose clock starts at 10:00. */
    public function testAReleasedMkvWhoseClockStartsLateGetsTheLengthsStep341Gave(): void
    {
        // [file, length, [video length, video delay], [audio length, audio delay], text lengths]
        $files = [
            1 => [720.0, [119.995, 600.0], [120.021, 599.979], [704.0]],    // ffmpeg's MKV at 10:00
            2 => [120.021, [119.995, 600.021], [120.021, 600.0], [101.0]],  // mkvmerge's MKV at 10:00
            3 => [120.421, [119.995, 0.421], [120.021, 0.4], [104.421]],    // a clock at 0.4 s
            4 => [720.0, [719.995, null], [720.0, null], []],                // an MP4 MediaInfo gives no start
            5 => [7200.0, [6599.0, 600.0], [6600.0, 600.0], [0.3, 7190.0]], // a short subtitle track
        ];
        foreach ($files as $id => [$length, [$videoLength, $videoDelay], [$audioLength, $audioDelay], $texts]) {
            $this->released($id, ['duration' => $length, 'file_size' => 1_580_088, 'overall_bit_rate' => (int) round(1_580_088 * 8 / $length)]);
            $this->insert('mediainfo_video_tracks', ['media_file_id' => $id, 'duration' => $videoLength, 'delay' => $videoDelay]);
            $this->insert('mediainfo_audio_tracks', ['media_file_id' => $id, 'duration' => $audioLength, 'delay' => $audioDelay]);
            foreach ($texts as $text) {
                $this->insert('mediainfo_text_tracks', ['media_file_id' => $id, 'duration' => $text]);
            }
        }

        $this->runToTheEnd();

        self::assertEqualsWithDelta([
            1 => [120.021, [104.021]],
            2 => [120.021, [101.0]],
            3 => [120.421, [104.421]],
            4 => [720.0, []],
            5 => [6600.0, [0.3, 6590.0]],
        ], $this->lengths(), 0.0005);
        foreach ($this->column('mediainfo_general_tracks', 'overall_bit_rate', 'duration') as $id => [$bitRate, $length]) {
            self::assertSame((int) round(1_580_088 * 8 / RowCast::float($length)), $bitRate, 'The bit rate of file ' . $id . ' is its size over the length it keeps.');
        }
        self::assertSame(['duration' => 720.0, 'overall_bit_rate' => 17_557], $this->given('mediainfo_general_tracks', 1), "The row keeps MediaInfo's own length and bit rate.");
        self::assertSame('{}', $this->db->querySingle('SELECT given_json FROM mediainfo_general_tracks WHERE media_file_id = 2'), 'A file whose rules changed nothing keeps no value, and its row says its own values are known.');
        $this->assertASecondPassChangesNothing();
    }

    /** The files of the retired step 342's test: an MP4 whose edit list starts at 10:00, as MediaInfo 24.01 gave it. */
    public function testAReleasedMp4WhoseEditListStartsLateGetsTheTimesStep342Gave(): void
    {
        $source = static fn(string $delayMs, string $length): array => [
            '{"Source_Delay":"' . $delayMs . '","Source_Delay_Source":"Container","CodecConfigurationBox":"avcC"}',
            '{"Source_Duration":"' . $length . '","Source_StreamSize":"74395"}',
        ];
        // [file, length, [video length, video delay, extra, misc], [audio length, audio delay, extra, misc], text lengths]
        $files = [
            1 => [720.0, [719.995, null, ...$source('600000', '119.995')], [720.0, null, ...$source('599978', '120.021')], [704.0]], // the MP4 at 10:00
            2 => [720.0, [719.995, 0.0, ...$source('600000', '119.995')], [720.0, 0.0, ...$source('599978', '120.021')], []],      // tracks that give a delay
            3 => [1200.083, [1200.0, null, ...$source('83', '1200.0')], [1200.083, null, ...$source('0', '1200.083')], []],       // an MP4 from 0
            4 => [720.0, [719.995, null, '{"Source_Delay":"none"}', null], [720.0, null, null, null], []],                      // no number
            5 => [120.021, [119.995, null, null, null], [120.021, null, null, null], []],                                          // no source times
        ];
        foreach ($files as $id => [$length, $video, $audio, $texts]) {
            $this->released($id, ['duration' => $length, 'file_size' => 1_581_251, 'overall_bit_rate' => (int) round(1_581_251 * 8 / $length)]);
            foreach (['mediainfo_video_tracks' => $video, 'mediainfo_audio_tracks' => $audio] as $table => [$trackLength, $delay, $extra, $misc]) {
                $this->insert($table, ['media_file_id' => $id, 'duration' => $trackLength, 'delay' => $delay, 'extra_json' => $extra, 'misc_json' => $misc]);
            }
            foreach ($texts as $text) {
                $this->insert('mediainfo_text_tracks', ['media_file_id' => $id, 'duration' => $text]);
            }
        }

        $this->runToTheEnd();

        // [file => [length, text lengths]], then [file => [video delay, video length, video delay source]] and [file => [audio delay, audio length]]
        self::assertEqualsWithDelta([1 => [120.022, [104.022]], 2 => [720.0, []], 3 => [1200.083, []], 4 => [720.0, []], 5 => [120.021, []]], $this->lengths(), 0.0005);
        self::assertEqualsWithDelta([
            1 => [600.0, 119.995, 'Container'],
            2 => [0.0, 719.995, null],
            3 => [0.083, 1200.0, 'Container'],
            4 => [null, 719.995, null],
            5 => [null, 119.995, null],
        ], $this->column('mediainfo_video_tracks', 'delay', 'duration', 'delay_source'), 0.0005);
        self::assertEqualsWithDelta([1 => [599.978, 120.021], 2 => [0.0, 720.0], 3 => [0.0, 1200.083], 4 => [null, 720.0], 5 => [null, 120.021]], $this->column('mediainfo_audio_tracks', 'delay', 'duration'), 0.0005);
        self::assertSame(['delay' => null, 'delay_source' => null, 'duration' => 719.995], $this->given('mediainfo_video_tracks', 1));
        $this->assertASecondPassChangesNothing();
    }

    /** The files of the retired step 344's test: the frames of a late edit list's own length, and a variable frame rate copy. */
    public function testAReleasedLateEditListGetsTheFramesStep344Gave(): void
    {
        $extra = static fn(string $delayMs): string => '{"Source_Delay":"' . $delayMs . '","Source_Delay_Source":"Container"}';
        $misc = static fn(string $length): string => '{"Source_Duration":"' . $length . '"}';
        // [file frames, [video delay, frame rate, frame rate mode, frames, extra, misc]]
        $files = [
            1 => [17263, [null, 23.976, null, 17263, $extra('600000'), $misc('119.995')]],  // the MP4 at 10:00
            2 => [2400, [null, 20.0, null, 2400, $extra('600000'), $misc('120.000')]],      // already right
            3 => [17263, [0.0, 23.976, null, 17263, $extra('600000'), $misc('119.995')]],   // a delay of its own
            4 => [17263, [null, 23.976, null, 17263, $extra('600000'), null]],              // no source length
            6 => [null, [null, 23.976, null, 17263, $extra('600000'), $misc('119.995')]],   // the file named no frames
            7 => [172805, [null, 24.001, 'VFR', 172805, $extra('600000'), $misc('7200.000')]], // variable frame rate
        ];
        foreach ($files as $id => [$fileFrames, [$delay, $rate, $mode, $frames, $extraJson, $miscJson]]) {
            $this->released($id, ['duration' => 720.0, 'frame_count' => $fileFrames]);
            $this->insert('mediainfo_video_tracks', ['media_file_id' => $id, 'duration' => 719.995, 'delay' => $delay, 'frame_rate' => $rate, 'frame_rate_mode' => $mode, 'frame_count' => $frames, 'extra_json' => $extraJson, 'misc_json' => $miscJson]);
        }

        $this->runToTheEnd();

        // [file => [file frames, video frames]]
        self::assertSame([1 => [2877, 2877], 2 => [2400, 2400], 3 => [17263, 17263], 4 => [17263, 17263], 6 => [null, 2877], 7 => [172805, 172805]], $this->frames());
        $this->assertASecondPassChangesNothing();
    }

    /** The shapes of the retired step 346's test that its own assertions named, and a file that waits for the writer of its statistics tags. */
    public function testAReleasedVideoTrackGetsTheBitrateFigureStep346Gave(): void
    {
        $mkvmerge = "mkvmerge v82.0 ('I'm The President') 64-bit";
        $files = [
            1 => [['format' => 'Matroska', 'encoded_application' => $mkvmerge, 'overall_bit_rate' => 3_507_899], ['format' => 'AC-3', 'bit_rate_mode' => 'CBR', 'bit_rate' => 448_000, 'stream_size' => 3_363_584]],
            2 => [['format' => 'Matroska', 'encoded_application' => 'Lavf60.16.100', 'overall_bit_rate' => 2_117_488], ['format' => 'AAC', 'bit_rate' => 448_000, 'stream_size' => 3_363_584]],
            3 => [['format' => 'Matroska', 'encoded_application' => 'Lavf60.16.100', 'overall_bit_rate' => 2_627_991], ['format' => 'AC-3', 'bit_rate_mode' => ' cbr ', 'bit_rate' => 640_000, 'stream_size' => 3_363_584]],
        ];
        foreach ($files as $id => [$general, $audio]) {
            $this->released($id, $general);
            $this->insert('mediainfo_video_tracks', ['media_file_id' => $id, 'bit_rate' => 3_071_294, 'stream_size' => 23_057_744, 'width' => 1920, 'height' => 1080]);
            $this->insert('mediainfo_audio_tracks', ['media_file_id' => $id, ...$audio]);
        }
        $this->released(5, ['format' => 'MPEG-4', 'overall_bit_rate' => 16_240_000]);
        $this->insert('mediainfo_video_tracks', ['media_file_id' => 5, 'bit_rate' => 4_000_000, 'width' => 1920, 'height' => 1080]);
        $this->insert('mediainfo_audio_tracks', ['media_file_id' => 5, 'format' => 'AAC', 'bit_rate' => 128_000]);

        $this->runToTheEnd();

        self::assertSame([
            1 => [3_071_294, null],
            2 => [2_117_488, 'file_copied'],
            3 => [1_987_991, 'file_copied'],
            5 => [16_112_000, 'file_far'],
        ], $this->column('mediainfo_video_tracks', 'bit_rate_figure', 'bit_rate_figure_source'));
        self::assertSame([1 => [0], 2 => [1], 3 => [1], 5 => [0]], $this->column('mediainfo_general_tracks', 'waits_for_read'), 'An FFmpeg MKV waits for the program that wrote its statistics tags.');
        $this->assertASecondPassChangesNothing();
    }

    /**
     * A row of version 1 that came through the length rule before its row kept MediaInfo's own values
     * keeps the lengths it has, because the rule would take the start off a second time.
     */
    public function testARowWhoseLengthRuleRanBeforeItsOwnValuesWereKeptKeepsItsLengths(): void
    {
        $this->released(1, ['duration' => 120.021, 'derivation_version' => 1]);
        $this->insert('mediainfo_video_tracks', ['media_file_id' => 1, 'duration' => 119.995, 'delay' => 600.0]);
        $this->insert('mediainfo_audio_tracks', ['media_file_id' => 1, 'duration' => 120.021, 'delay' => 599.979]);
        $this->insert('mediainfo_text_tracks', ['media_file_id' => 1, 'duration' => 104.021]);
        $stored = self::assertSucceededRecord($this->repository()->findStoredRecordByMediaFileId(1));

        $again = MediaInfoDerivation::again($stored);

        self::assertEqualsWithDelta([120.021, 104.021], [$again->general?->duration, $again->textTracks[0]->duration], 0.0005);
    }

    public function testTheDutyWaitsWhileALibraryScanRunsOrWaits(): void
    {
        $this->released(1, ['format' => 'Matroska', 'duration' => 720.0]);
        $duty = $this->duty();
        $this->clock->advance(MediaInfoDerivationDuty::FIRST_LOOK_SECONDS);
        $this->scanning = true;

        self::assertTrue($duty->tick()->isNoOp());
        self::assertSame(0, $this->db->querySingle('SELECT derivation_version FROM mediainfo_general_tracks'));
        self::assertSame(MediaInfoDerivationDuty::SCAN_WAIT_SECONDS, $duty->secondsUntilNextTick());

        $this->scanning = false;
        $this->clock->advance(MediaInfoDerivationDuty::SCAN_WAIT_SECONDS);
        self::assertTrue($duty->tick()->isSuccess());
        self::assertSame(MediaInfoDerivation::VERSION, $this->db->querySingle('SELECT derivation_version FROM mediainfo_general_tracks'));
    }

    /**
     * 966 6: while a task is at work the duty rests after each batch, so the task keeps most of its
     * speed, and the pass still ends. A task that only waits in the queue holds nothing.
     */
    public function testTheDutyRestsAfterEachBatchWhileATaskIsAtWork(): void
    {
        for ($id = 1; $id <= 2 * MediaInfoDerivationDuty::BATCH + 1; $id++) {
            $this->released($id, ['format' => 'Matroska', 'duration' => 720.0]);
        }
        $this->queued = 1;
        $duty = $this->duty();
        $this->clock->advance(MediaInfoDerivationDuty::FIRST_LOOK_SECONDS);
        $this->running = 1;

        self::assertTrue($duty->tick()->isSuccess());

        self::assertSame([MediaInfoDerivationDuty::REST_MILLISECONDS, MediaInfoDerivationDuty::REST_MILLISECONDS, MediaInfoDerivationDuty::REST_MILLISECONDS], $this->rests);
        self::assertSame(0, $this->db->querySingle('SELECT COUNT(*) FROM mediainfo_general_tracks WHERE derivation_version < ' . MediaInfoDerivation::VERSION));

        $this->db->exec('UPDATE mediainfo_general_tracks SET derivation_version = 0');
        $this->rests = [];
        $this->running = 0;
        $this->clock->advance(MediaInfoDerivationDuty::SETTLED_SECONDS);
        self::assertTrue($duty->tick()->isSuccess());

        self::assertSame([], $this->rests, 'With no task at work it does not rest.');
        self::assertSame(0, $this->db->querySingle('SELECT COUNT(*) FROM mediainfo_general_tracks WHERE derivation_version < ' . MediaInfoDerivation::VERSION));
    }

    /**
     * 762 2 OPUS-BIT-RATE-MODE: an Opus track's bit rate mode comes from its encoder options by the
     * derivation, so a file stored before the rule knew an option gets the mode without a read, and
     * keeps the mode MediaInfo gave.
     */
    public function testAnOpusTrackTakesItsModeFromItsEncoderOptionsWithoutARead(): void
    {
        $this->released(1, ['duration' => 60.0, 'derivation_version' => 1, 'given_json' => '{}']);
        $this->insert('mediainfo_audio_tracks', ['media_file_id' => 1, 'format' => 'Opus', 'bit_rate_mode' => null, 'extra_json' => '{"ENCODER_OPTIONS":"--hard-cbr --bitrate 96"}']);
        $this->insert('mediainfo_audio_tracks', ['media_file_id' => 1, 'format' => 'Opus', 'bit_rate_mode' => 'CBR', 'extra_json' => '{"ENCODER_OPTIONS":"--other"}']);

        $this->runToTheEnd();

        self::assertSame([['CBR'], ['CBR']], array_values(array_map(static fn(array $row): array => $row, $this->allRows('mediainfo_audio_tracks', 'bit_rate_mode'))));
        self::assertSame(['bit_rate_mode' => null], $this->given('mediainfo_audio_tracks', 1), 'The track keeps the mode MediaInfo gave, which was none.');
        $this->assertASecondPassChangesNothing();
    }

    /**
     * 782 8 OPUS-MODE-FROM-OPUSENC-DEFAULT: a track whose opusenc options name no mode, such as
     * `--bitrate 192`, gets VBR, opusenc's default, in the background on an install already at
     * version 3, and a track with no options keeps none.
     */
    public function testAnOpusTrackWhoseOpusencOptionsNameNoModeGetsVbrAtVersionThree(): void
    {
        $this->released(1, ['duration' => 60.0, 'derivation_version' => 3, 'given_json' => '{}']);
        $this->insert('mediainfo_audio_tracks', ['media_file_id' => 1, 'format' => 'Opus', 'bit_rate_mode' => null, 'extra_json' => '{"ENCODER_OPTIONS":"--bitrate 192"}']);
        $this->insert('mediainfo_audio_tracks', ['media_file_id' => 1, 'format' => 'Opus', 'bit_rate_mode' => null, 'extra_json' => '{}']);

        $this->runToTheEnd();

        self::assertSame([['VBR'], [null]], array_values($this->allRows('mediainfo_audio_tracks', 'bit_rate_mode')));
        self::assertSame(MediaInfoDerivation::VERSION, $this->db->querySingle('SELECT derivation_version FROM mediainfo_general_tracks'));
        $this->assertASecondPassChangesNothing();
    }

    /**
     * 762 3 PROMOTED-FIELDS-LEFT-IN-MISC-JSON: a track read before step 192 kept the common video and
     * audio fields in `misc_json`, and the derivation moves them into their columns without a read,
     * leaving every other field there.
     */
    public function testFieldsAReadBeforeStep192KeptInMiscMoveToTheirColumns(): void
    {
        $this->released(1, ['duration' => 60.0, 'derivation_version' => 1, 'given_json' => '{}']);
        $this->insert('mediainfo_video_tracks', ['media_file_id' => 1, 'format' => 'AVC', 'misc_json' => '{"BitRate_Mode":"VBR","BitRate_Maximum":"25000000","BitRate_Nominal":"8000000","BufferSize":"30000000","FrameRate_Mode_Original":"VFR","FrameRate_Original":"23.976","Stored_Width":"1920","Stored_Height":"1088","Format_Settings_GOP":"M=3, N=24","Kept":"yes"}']);
        $this->insert('mediainfo_audio_tracks', ['media_file_id' => 1, 'format' => 'AAC', 'misc_json' => '{"BitRate_Minimum":"64000","Encoded_Library_Settings":"-q 5"}']);

        $this->runToTheEnd();

        self::assertSame(
            [1 => ['VBR', 25000000, 8000000, 30000000, 'VFR', 23.976, 1920, 1088, 'M=3, N=24', '{"Kept":"yes"}']],
            $this->column('mediainfo_video_tracks', 'bit_rate_mode', 'bit_rate_maximum', 'bit_rate_nominal', 'buffer_size', 'frame_rate_mode_original', 'frame_rate_original', 'stored_width', 'stored_height', 'format_settings_gop', 'misc_json'),
        );
        self::assertSame([1 => [64000, '-q 5', null]], $this->column('mediainfo_audio_tracks', 'bit_rate_minimum', '(SELECT value FROM shared_strings WHERE id = encoded_library_settings_id)', 'misc_json'));
        $this->assertASecondPassChangesNothing();
    }

    /**
     * 762 1 MUSIC-TAGS-IN-THE-DERIVATION: a song's music values are worked out again by the present
     * rules from the tags MediaInfo gave, which its row keeps, here a release type that a joined tag
     * names, and the song goes through what follows a read, so it moves to the track its tags name.
     */
    public function testASongsMusicTagsAreWorkedOutAgainFromTheTagsMediaInfoGave(): void
    {
        $this->released(1, ['duration' => 200.0, 'derivation_version' => 4, 'given_json' => '{}']);
        $this->insert('mediainfo_music_tags', ['media_file_id' => 1, 'album' => 'Album', 'release_type' => 'album / compilation', 'track_position' => 3,
            'given_json' => '{"album":["Album"],"releasetype":["album / compilation"],"tracknumber":["4/12"]}']);
        $this->followUp = $this->createMock(MediaInfoReadFollowUp::class);
        $this->followUp->expects(self::atLeastOnce())->method('filesRead')->willReturnCallback(function (array $ids): void {
            foreach ($ids as $id) {
                $this->followedUp[] = RowCast::int($id);
            }
        });

        $this->runToTheEnd();

        self::assertSame([1 => ['Album', 'Album', 4, 12]], $this->column('mediainfo_music_tags', 'album', 'release_type', 'track_position', 'track_position_total'));
        self::assertSame([1], $this->followedUp, 'The song goes through what follows a read.');
        $this->assertASecondPassChangesNothing();
    }

    /**
     * A song stored before Tabularr kept the tags MediaInfo gave is worked out from the values its row
     * holds, which the row keeps as its tags from then on, and what the present rules leave as it was
     * stays.
     */
    public function testASongStoredBeforeItsTagsWereKeptIsWorkedOutFromTheValuesItHolds(): void
    {
        $this->released(1, ['duration' => 200.0, 'derivation_version' => 4, 'given_json' => '{}']);
        $this->insert('mediainfo_music_tags', ['media_file_id' => 1, 'album' => 'Album', 'album_performer' => 'A; B', 'release_type' => 'ep',
            'track_position' => 3, 'part_position' => 2, 'musicbrainz_recording_id' => 'rec', 'musicbrainz_track_id' => 'trk', 'original_released_date' => '1997-05-06', 'cover' => 1]);

        $this->runToTheEnd();

        self::assertSame(
            [1 => ['Album', 'A; B', 'EP', 3, 2, 'rec', 'trk', 1997, 1]],
            $this->column('mediainfo_music_tags', 'album', 'album_performer', 'release_type', 'track_position', 'part_position', 'musicbrainz_recording_id', 'musicbrainz_track_id', 'original_year', 'cover'),
        );
        self::assertStringContainsString('"musicbrainz_trackid":["rec"]', RowCast::string($this->db->querySingle('SELECT given_json FROM mediainfo_music_tags')));
        $this->assertASecondPassChangesNothing();
    }

    /** A file a scan or a task read again after the duty read its rows keeps the new read. */
    public function testAFileReadAgainMeanwhileKeepsItsNewRead(): void
    {
        $this->released(1, ['duration' => 720.0]);
        $this->insert('mediainfo_video_tracks', ['media_file_id' => 1, 'duration' => 119.995, 'delay' => 600.0]);
        $repository = $this->repository();
        $stored = self::assertSucceededRecord($repository->findStoredRecordByMediaFileId(1));
        $this->db->exec("UPDATE mediainfo_general_tracks SET updated_at = '2026-12-18 00:00:00', duration = 5.0");

        $counts = $repository->storeDerived([['stored' => $stored, 'derived' => MediaInfoDerivation::again($stored)]]);

        self::assertTrue($counts->isSuccess(), $counts->getMessage());
        self::assertSame(['stored' => 0, 'changed' => 0, 'music' => []], $counts->getValue());
        self::assertSame([5.0, 0], [$this->db->querySingle('SELECT duration FROM mediainfo_general_tracks'), $this->db->querySingle('SELECT derivation_version FROM mediainfo_general_tracks')]);
    }

    /**
     * A file read again in the same second as the duty read its rows, which leaves the time of its
     * last write as it was, keeps the new read, because the new read wrote another hash.
     */
    public function testAFileReadAgainInTheSameSecondKeepsItsNewRead(): void
    {
        $this->released(1, ['duration' => 720.0, 'mediainfo_hash' => 'first']);
        $this->insert('mediainfo_video_tracks', ['media_file_id' => 1, 'duration' => 119.995, 'delay' => 600.0]);
        $repository = $this->repository();
        $stored = self::assertSucceededRecord($repository->findStoredRecordByMediaFileId(1));
        $this->db->exec("UPDATE mediainfo_general_tracks SET duration = 5.0, mediainfo_hash = 'second'");

        $counts = $repository->storeDerived([['stored' => $stored, 'derived' => MediaInfoDerivation::again($stored)]]);

        self::assertTrue($counts->isSuccess(), $counts->getMessage());
        self::assertSame(['stored' => 0, 'changed' => 0, 'music' => []], $counts->getValue());
        self::assertSame(5.0, $this->db->querySingle('SELECT duration FROM mediainfo_general_tracks'));
    }

    /**
     * The writer of a file's statistics tags that a task stored after the duty read the file's rows
     * keeps its bitrate figure, and the file waits for no other read, because the duty leaves the
     * file to the next pass rather than write the figure and the mark it worked out without it.
     */
    public function testAStatisticsWriterStoredMeanwhileKeepsItsFigure(): void
    {
        $this->released(1, ['duration' => 600.0, 'overall_bit_rate' => 9_000_000, 'file_size' => 675_000_000, 'encoded_application' => 'Lavf60.3.100']);
        $this->insert('mediainfo_video_tracks', ['media_file_id' => 1, 'format' => 'AVC', 'duration' => 600.0, 'stream_size' => 600_000_000, 'bit_rate' => 8_000_000, 'extra_json' => '{"BPS":"8000000","NUMBER_OF_BYTES":"600000000","_STATISTICS_WRITING_APP":"mkvmerge v80.0"}']);
        $repository = $this->repository();
        $stored = self::assertSucceededRecord($repository->findStoredRecordByMediaFileId(1));
        $writer = $repository->storeStatisticsWriter($stored, 'mkvmerge');
        self::assertTrue($writer->isSuccess() && $writer->getValue() === true, $writer->getMessage());
        $afterWriter = $this->column('mediainfo_video_tracks', 'statistics_writer', 'bit_rate_figure', 'bit_rate_figure_source');

        $counts = $repository->storeDerived([['stored' => $stored, 'derived' => MediaInfoDerivation::again($stored)]]);

        self::assertTrue($counts->isSuccess(), $counts->getMessage());
        self::assertSame(['stored' => 0, 'changed' => 0, 'music' => []], $counts->getValue());
        self::assertSame($afterWriter, $this->column('mediainfo_video_tracks', 'statistics_writer', 'bit_rate_figure', 'bit_rate_figure_source'));
        self::assertSame(0, $this->db->querySingle('SELECT waits_for_read FROM mediainfo_general_tracks'));
    }

    /**
     * A statistics writer a task read for a file whose values the duty worked out again after the
     * task read the file's rows is not stored over them, so the file keeps the values of the present
     * rules, and StatisticsWriterBackfillDuty reads its writer again from the rows as they are.
     */
    public function testAWriterReadOverValuesWorkedOutMeanwhileIsNotStored(): void
    {
        $this->released(1, ['duration' => 720.0, 'mediainfo_hash' => 'first']);
        $this->insert('mediainfo_video_tracks', ['media_file_id' => 1, 'duration' => 119.995, 'delay' => 600.0]);
        $repository = $this->repository();
        $stored = self::assertSucceededRecord($repository->findStoredRecordByMediaFileId(1));
        $counts = $repository->storeDerived([['stored' => $stored, 'derived' => MediaInfoDerivation::again($stored)]]);
        self::assertSame(['stored' => 1, 'changed' => 1, 'music' => []], $counts->getValue());

        $writer = $repository->storeStatisticsWriter($stored, 'mkvmerge');

        self::assertTrue($writer->isSuccess(), $writer->getMessage());
        self::assertFalse($writer->getValue());
        self::assertSame([null], $this->column('mediainfo_video_tracks', 'statistics_writer')[1]);
    }

    /**
     * The duty works inside the background runner, which starts a new runner once it holds three
     * quarters of PHP's 128 MB memory limit, 96 MB, and a runner on lab guest 1501 (Debian 13,
     * 2026-12-18) held about 70 MB once the duty had worked a batch. A batch of 500 files there raised
     * the memory the runner holds past 96 MB on every pass, so the runner started again every minute
     * and the duty waited a minute after each start. A pass therefore keeps its batch within 12 MB.
     */
    public function testAPassKeepsItsBatchWithinWhatTheRunnerCanSpare(): void
    {
        $misc = json_encode(['Format_Settings_CABAC' => 'Yes', 'Format_Settings_RefFrames' => '4', 'colour_description_present' => 'Yes', 'colour_range' => 'Limited', 'Encoded_Library_Settings' => str_repeat('cabac=1 ref=4 deblock=1:-1:-1 analyse=0x3:0x113 ', 12)]);
        $extra = json_encode(['BPS' => '8000000', 'DURATION' => '00:42:10.000000000', 'NUMBER_OF_FRAMES' => '60600', 'NUMBER_OF_BYTES' => '2530000000', '_STATISTICS_WRITING_APP' => 'mkvmerge v80.0', '_STATISTICS_TAGS' => 'BPS DURATION NUMBER_OF_FRAMES NUMBER_OF_BYTES']);
        for ($id = 1; $id <= 2 * MediaInfoDerivationDuty::BATCH; $id++) {
            $this->released($id, ['duration' => 2530.0, 'overall_bit_rate' => 8_400_000, 'derivation_version' => 1, 'given_json' => '{}', 'format' => 'Matroska', 'misc_json' => $misc, 'extra_json' => $extra]);
            $this->insert('mediainfo_video_tracks', ['media_file_id' => $id, 'format' => 'AVC', 'duration' => 2530.0, 'bit_rate' => 8_000_000, 'width' => 1920, 'height' => 1080, 'frame_rate' => 23.976, 'misc_json' => $misc, 'extra_json' => $extra]);
            foreach ([0, 1] as $order) {
                $this->insert('mediainfo_audio_tracks', ['media_file_id' => $id, 'stream_order' => $order + 1, 'format' => 'E-AC-3', 'duration' => 2530.0, 'bit_rate' => 640_000, 'channels' => 6, 'language' => 'en', 'misc_json' => $misc, 'extra_json' => $extra]);
                $this->insert('mediainfo_text_tracks', ['media_file_id' => $id, 'stream_order' => $order + 3, 'format' => 'UTF-8', 'language' => 'en', 'title' => 'English SDH', 'misc_json' => $misc, 'extra_json' => $extra]);
            }
        }
        $duty = $this->duty();
        $this->clock->advance(MediaInfoDerivationDuty::FIRST_LOOK_SECONDS);
        self::assertTrue($duty->tick()->isSuccess());
        $this->db->exec('UPDATE mediainfo_general_tracks SET derivation_version = 1');
        $duty = $this->duty();
        $this->clock->advance(MediaInfoDerivationDuty::FIRST_LOOK_SECONDS);
        gc_collect_cycles();
        $before = memory_get_usage();
        memory_reset_peak_usage();

        self::assertTrue($duty->tick()->isSuccess());

        $held = memory_get_peak_usage() - $before;
        self::assertLessThan(12 * 1024 * 1024, $held, sprintf('A pass held %.1f MB above what it started with.', $held / 1048576));
        self::assertSame(0, $this->db->querySingle('SELECT COUNT(*) FROM mediainfo_general_tracks WHERE derivation_version < ' . MediaInfoDerivation::VERSION), 'The pass worked out every file.');
    }

    /** A run gives a file it moves a new row above the one the duty began with, and its values wait on there. */
    public function testAFileThatMovesWhileTheDutyWorksIsWorkedOutBeforeItSettles(): void
    {
        $this->released(1, ['duration' => 60.0]);
        $this->running = 1;
        $this->onRest = function (): void {
            if ($this->db->querySingle('SELECT COUNT(*) FROM mediainfo_general_tracks') === 1) {
                $this->released(9, ['duration' => 60.0]);
            }
        };

        $this->runToTheEnd();

        self::assertSame(2, $this->db->querySingle('SELECT COUNT(*) FROM mediainfo_general_tracks'));
    }

    private function runToTheEnd(): void
    {
        $duty = $this->duty();
        $this->clock->advance(MediaInfoDerivationDuty::FIRST_LOOK_SECONDS);
        self::assertTrue($duty->tick()->isSuccess());
        self::assertTrue($duty->tick()->isNoOp(), 'Nothing is left, so the duty settles.');
        self::assertFalse($duty->hasBacklog());
        self::assertSame(0, $this->db->querySingle('SELECT COUNT(*) FROM mediainfo_general_tracks WHERE derivation_version < ' . MediaInfoDerivation::VERSION));
        self::assertSame(0, $this->db->querySingle('SELECT COUNT(*) FROM media_file_snapshots'), 'A re-derivation takes no MediaInfo History snapshot.');
    }

    /** Every row, stamped older again, is worked out to the values it holds. */
    private function assertASecondPassChangesNothing(): void
    {
        $before = $this->everything();
        $this->db->exec('UPDATE mediainfo_general_tracks SET derivation_version = 0');
        $this->runToTheEnd();

        self::assertSame($before, $this->everything());
        self::assertNotEmpty(array_filter($this->logger->messagesAt(LogLevel::Info), static fn(string $line): bool => str_contains($line, 'of which 0 changed')), 'A second pass changes nothing.');
    }

    private function duty(): MediaInfoDerivationDuty
    {
        $scans = self::createStub(ActiveLibraryScans::class);
        $scans->method('any')->willReturnCallback(fn(): Result => Result::successWithBool($this->scanning));

        $jobs = self::createStub(TaskJobRepository::class);
        $jobs->method('countUnfinished')->willReturnCallback(fn(): Result => Result::successWithArray(['queued' => $this->queued, 'running' => $this->running]));

        return new MediaInfoDerivationDuty($this->repository(), $scans, $this->clock, new ResultHandler($this->logger), $this->logger, $this->followUp ?? self::createStub(MediaInfoReadFollowUp::class), $jobs, function (int $milliseconds): void {
            $this->rests[] = $milliseconds;
            if ($this->onRest !== null) {
                ($this->onRest)();
            }
            $this->clock->advance($milliseconds / 1000);
        });
    }

    private function repository(): MediaInfoRepository
    {
        $exclusions = new class extends ScanExclusionPolicyFactory {
            public function __construct() {}

            #[Override]
            public function current(): ScanExclusionPolicy
            {
                return ScanExclusionPolicy::none();
            }
        };

        return new MediaInfoRepository($this->main, $this->logger, new ResultHandler($this->logger), new SqliteRunnerFactory(), $exclusions);
    }

    /**
     * A file as a database of a released version holds it: MediaInfo's own values, stamped 0, with no
     * values of MediaInfo's own kept.
     *
     * @param array<string, scalar|null> $general
     */
    private function released(int $id, array $general): void
    {
        $this->insert('media_files', ['id' => $id, 'file_path' => '/films/' . $id . '.mkv', 'filename' => $id . '.mkv', 'file_extension' => 'mkv', 'file_size' => 1, 'file_mtime' => 1, 'created_at' => self::NOW]);
        $this->insert('mediainfo_general_tracks', ['media_file_id' => $id, 'source_mtime' => 1, 'source_size' => 1, 'created_at' => self::NOW, 'updated_at' => self::NOW, ...$general]);
    }

    /** @param array<string, scalar|null> $values */
    private function insert(string $table, array $values): void
    {
        $sql = 'INSERT INTO ' . $table . ' (' . implode(', ', array_keys($values)) . ') VALUES (' . implode(', ', array_map(
            static fn(mixed $value): string => match (true) {
                $value === null => 'NULL',
                is_float($value) => sprintf('%.6F', $value),
                is_int($value) => (string) $value,
                default => "'" . str_replace("'", "''", (string) $value) . "'",
            },
            $values,
        )) . ')';
        self::assertTrue($this->db->exec($sql), $sql . ': ' . $this->db->lastErrorMsg());
    }

    /**
     * The values of `$columns` of `$table`, by file, of its first row.
     *
     * @return array<int, list<mixed>>
     */
    private function column(string $table, string ...$columns): array
    {
        $values = [];
        $read = $this->db->query('SELECT media_file_id, ' . implode(', ', $columns) . ' FROM ' . $table . ' ORDER BY media_file_id, rowid');
        self::assertNotFalse($read);
        while (($row = $read->fetchArray(SQLITE3_NUM)) !== false) {
            $values[RowCast::int($row[0])] ??= array_slice($row, 1);
        }

        return $values;
    }

    /**
     * Every row's values of `$columns`, in the order of the rows.
     *
     * @return list<list<mixed>>
     */
    private function allRows(string $table, string ...$columns): array
    {
        $values = [];
        $read = $this->db->query('SELECT ' . implode(', ', $columns) . ' FROM ' . $table . ' ORDER BY media_file_id, rowid');
        self::assertNotFalse($read);
        while (($row = $read->fetchArray(SQLITE3_NUM)) !== false) {
            $values[] = $row;
        }

        return $values;
    }

    /** @return array<int, array{float|null, list<float|null>}> */
    private function lengths(): array
    {
        $texts = [];
        $text = $this->db->query('SELECT media_file_id, duration FROM mediainfo_text_tracks ORDER BY media_file_id, rowid');
        self::assertNotFalse($text);
        while (($row = $text->fetchArray(SQLITE3_NUM)) !== false) {
            $texts[RowCast::int($row[0])][] = RowCast::nullableFloat($row[1]);
        }
        $lengths = [];
        foreach ($this->column('mediainfo_general_tracks', 'duration') as $id => [$length]) {
            $lengths[$id] = [RowCast::nullableFloat($length), $texts[$id] ?? []];
        }

        return $lengths;
    }

    /** @return array<int, array{int|null, int|null}> the file's frame count and its video track's */
    private function frames(): array
    {
        $frames = [];
        $video = $this->column('mediainfo_video_tracks', 'frame_count');
        foreach ($this->column('mediainfo_general_tracks', 'frame_count') as $id => [$count]) {
            $frames[$id] = [RowCast::nullableInt($count), RowCast::nullableInt($video[$id][0] ?? null)];
        }

        return $frames;
    }

    /** @return array<string, mixed> MediaInfo's own values the first row of the file keeps */
    private function given(string $table, int $id): array
    {
        $json = $this->db->querySingle('SELECT given_json FROM ' . $table . ' WHERE media_file_id = ' . $id . ' ORDER BY rowid LIMIT 1');
        self::assertIsString($json);
        $given = json_decode($json, true, 8, JSON_THROW_ON_ERROR);
        self::assertIsArray($given);
        $values = [];
        foreach ($given as $key => $value) {
            $values[(string) $key] = $value;
        }

        return $values;
    }

    /** @return array<string, list<array<string, mixed>>> every row of the MediaInfo tables but their times of writing */
    private function everything(): array
    {
        $all = [];
        foreach (['mediainfo_general_tracks', 'mediainfo_video_tracks', 'mediainfo_audio_tracks', 'mediainfo_text_tracks', 'mediainfo_music_tags'] as $table) {
            $read = $this->db->query('SELECT * FROM ' . $table . ' ORDER BY media_file_id, rowid');
            self::assertNotFalse($read);
            while (($row = $read->fetchArray(SQLITE3_ASSOC)) !== false) {
                unset($row['updated_at']);
                $all[$table][] = $row;
            }
        }

        return $all;
    }

    /**
     * @param Result<MediaInfoRecord|null> $result
     */
    private static function assertSucceededRecord(Result $result): MediaInfoRecord
    {
        self::assertTrue($result->isSuccess(), $result->getMessage());
        $record = $result->getValue();
        self::assertInstanceOf(MediaInfoRecord::class, $record);

        return $record;
    }
}
