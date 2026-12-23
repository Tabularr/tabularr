<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Pipeline\Processors;

use App\Core\Models\Result;
use App\Core\Process\CommandLine;
use App\Core\Process\CommandRunner;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Pipeline\Processors\FfprobeClient;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\ToolPaths;

/**
 * Covers {@see FfprobeClient}, previously untested.
 *
 * Two things here are easy to break and invisible once broken. The first is the flag
 * set: `-select_streams a` is what makes audioStreams() audio-only, and losing it turns
 * a two-channel answer into every stream in the file without any error. The second is
 * `clearOutput()`. CommandRunner accumulates output across runs, so a probe that
 * forgets to clear hands the *previous* file's JSON to the next caller, which parses
 * perfectly and describes the wrong file.
 *
 * The failure policy is deliberately asymmetric and pinned as such: a non-zero exit
 * that still printed something is NOT a failure (ffprobe warns on nearly every real
 * file), while a non-zero exit with no output at all is.
 */
final class FfprobeClientTest extends TestCase
{
    private const string PATH = '/media/movies/Film (2020)/Film.mkv';

    private CommandRunner&Stub $runner;
    private FfprobeClient $client;

    /** @var list<string> */
    private array $commands = [];

    private int $clearCalls = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->runner = self::createStub(CommandRunner::class);
        $this->runner->method('clearOutput')->willReturnCallback(function (): void {
            $this->clearCalls++;
        });
        $this->client = new FfprobeClient($this->runner, new ResultHandler(new SpyLogger()), ToolPaths::offPath());
    }

    // Command shapes

    public function testShowStreamsProbesWithoutFormatByDefault(): void
    {
        $this->runReturns(Result::success('ok'), 'codec_type=audio');

        $result = $this->client->showStreams(self::PATH);

        self::assertTrue($result->isSuccess());
        self::assertSame(
            'ffprobe -v error -show_streams ' . escapeshellarg(self::PATH),
            $this->commands[0],
        );
    }

    public function testShowStreamsAddsShowFormatOnlyWhenAsked(): void
    {
        $this->runReturns(Result::success('ok'), 'codec_type=audio');

        self::assertTrue($this->client->showStreams(self::PATH, true)->isSuccess());
        self::assertSame(
            'ffprobe -v error -show_streams -show_format ' . escapeshellarg(self::PATH),
            $this->commands[0],
        );
    }

    /**
     * `-select_streams a` is the whole difference between "the audio streams" and
     * "every stream". Dropping it still returns valid JSON that decodes cleanly, so
     * nothing downstream would notice.
     */
    public function testAudioStreamsSelectsAudioOnlyAndAsksForJson(): void
    {
        $this->runReturns(Result::success('ok'), '{"streams":[{"index":1}]}');

        self::assertTrue($this->client->audioStreams(self::PATH)->isSuccess());
        self::assertSame(
            'ffprobe -v error -show_streams -select_streams a -print_format json '
            . escapeshellarg(self::PATH),
            $this->commands[0],
        );
    }

    /** streamData is the opposite: every stream, plus format, no stream selector. */
    public function testStreamDataAsksForEveryStreamPlusFormat(): void
    {
        $this->runReturns(Result::success('ok'), '{"streams":[{"index":0}]}');

        self::assertTrue($this->client->streamData(self::PATH)->isSuccess());
        self::assertSame(
            'ffprobe -v error -show_streams -show_format -print_format json '
            . escapeshellarg(self::PATH),
            $this->commands[0],
        );
        self::assertStringNotContainsString(
            '-select_streams',
            $this->commands[0],
            'streamData needs the complete inventory, not just audio.',
        );
    }

    // Output buffer hygiene

    /**
     * Every probe must clear the shared CommandRunner buffer. Without it the next
     * probe reads this one's leftovers. Valid JSON describing the wrong file, which
     * is far worse than an error.
     */
    public function testEveryProbeClearsTheSharedOutputBuffer(): void
    {
        $this->runReturns(Result::success('ok'), '{"streams":[]}');

        self::assertTrue($this->client->showStreams(self::PATH)->isSuccess());
        self::assertTrue($this->client->audioStreams(self::PATH)->isSuccess());
        self::assertTrue($this->client->streamData(self::PATH)->isSuccess());

        self::assertSame(3, $this->clearCalls, 'One clearOutput() per probe, always.');
    }

    // The asymmetric failure policy

    /**
     * ffprobe exits non-zero on almost every real-world file (unknown tags, minor
     * container complaints) while still printing a complete probe. Treating that as a
     * failure would break audio processing across the library, so output wins over
     * exit code.
     */
    public function testANonZeroExitThatStillPrintedOutputIsNotAFailure(): void
    {
        $this->runReturns(Result::commandFailure('exit 1'), 'codec_type=audio');

        $result = $this->client->showStreams(self::PATH);

        self::assertTrue($result->isSuccess(), 'Output present means the probe ran.');
        self::assertSame('codec_type=audio', $result->getValue());
    }

    /** No output *and* a non-zero exit means ffprobe never ran, that is a failure. */
    public function testANonZeroExitWithNoOutputIsAFailure(): void
    {
        $this->runReturns(Result::commandFailure('not found'), '');

        $result = $this->client->showStreams(self::PATH);

        self::assertTrue($result->isFailure());
        self::assertStringContainsString(self::PATH, $result->getMessage());
    }

    /**
     * A successful exit with empty output is still success for showStreams. The
     * contract hands the text back and lets the caller judge it. Pinned so the
     * `&& $output === ''` half of the guard cannot be widened into "empty is failure"
     * without a deliberate decision.
     */
    public function testAnEmptyOutputOnASuccessfulExitIsStillHandedBack(): void
    {
        $this->runReturns(Result::success('ok'), '');

        $result = $this->client->showStreams(self::PATH);

        self::assertTrue($result->isSuccess());
        self::assertSame('', $result->getValue());
    }

    // JSON handling

    public function testAudioStreamsReturnsTheDecodedStreamListReindexed(): void
    {
        $this->runReturns(
            Result::success('ok'),
            '{"streams":{"3":{"index":3,"codec_name":"aac"},"7":{"index":7,"codec_name":"ac3"}}}',
        );

        $result = $this->client->audioStreams(self::PATH);

        self::assertTrue($result->isSuccess());
        // array_values(): callers index positionally, so the ffprobe keys must not leak.
        self::assertSame([0, 1], array_keys($result->getValue()));
        self::assertSame('aac', $result->getValue()[0]['codec_name']);
    }

    public function testAudioStreamsFailsWhenTheJsonCarriesNoStreamsKey(): void
    {
        $this->runReturns(Result::success('ok'), '{"format":{"duration":"1.0"}}');

        $result = $this->client->audioStreams(self::PATH);

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('no audio streams', $result->getMessage());
    }

    public function testAudioStreamsFailsOnUndecodableOutput(): void
    {
        $this->runReturns(Result::success('ok'), 'not json at all');

        self::assertTrue($this->client->audioStreams(self::PATH)->isFailure());
    }

    /**
     * The two JSON probes report bad output differently. AudioStreams as a command
     * failure, streamData as an invalid-JSON failure. That distinction is what lets a
     * caller tell "this file has no audio" from "ffprobe emitted garbage", so it is
     * pinned rather than left to drift together.
     */
    public function testStreamDataReportsBadJsonAsAnInvalidJsonFailureNotACommandFailure(): void
    {
        $this->runReturns(Result::success('ok'), 'not json at all');

        $result = $this->client->streamData(self::PATH);

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('invalid stream data', $result->getMessage());
    }

    /**
     * The asymmetric failure policy belongs to all three probes, not only showStreams.
     * An Infection baseline left the `isFailure() && $output === ''` guard in the
     * two JSON probes escaped in both directions.
     */
    public function testAJsonProbesNonZeroExitThatStillPrintedJsonIsNotAFailure(): void
    {
        $this->runReturns(Result::commandFailure('exit 1'), '{"streams":[{"index":1}]}');

        self::assertTrue($this->client->audioStreams(self::PATH)->isSuccess());
    }

    public function testAJsonProbeWithNoOutputAndANonZeroExitNamesTheFileItFailedOn(): void
    {
        $this->runReturns(Result::commandFailure('not found'), '');

        $result = $this->client->audioStreams(self::PATH);

        self::assertTrue($result->isFailure());
        // The path is the only actionable part of the message. An operator reading it
        // needs to know WHICH file ffprobe could not open.
        self::assertSame('ffprobe (json) produced no output for: ' . self::PATH, $result->getMessage());
    }

    public function testAnEmptyOutputOnASuccessfulExitIsAJsonFailureNotAnEmptyStreamList(): void
    {
        // The exit code says fine, so the "no output" guard does not fire; the decode
        // does. Reporting an empty list here would tell the caller the file has no
        // audio at all.
        $this->runReturns(Result::success('ok'), '');

        self::assertTrue($this->client->audioStreams(self::PATH)->isFailure());
    }

    public function testStreamDataWithNoOutputAndANonZeroExitNamesTheFileItFailedOn(): void
    {
        $this->runReturns(Result::commandFailure('not found'), '');

        $result = $this->client->streamData(self::PATH);

        self::assertTrue($result->isFailure());
        self::assertSame('ffprobe produced no stream data for: ' . self::PATH, $result->getMessage());
    }

    public function testStreamDataAcceptsANonZeroExitThatStillPrintedJson(): void
    {
        $this->runReturns(Result::commandFailure('exit 1'), '{"streams":[{"index":0}]}');

        self::assertTrue($this->client->streamData(self::PATH)->isSuccess());
    }

    public function testVerificationRefusesANonZeroExitEvenWithStreamJson(): void
    {
        $this->runReturns(Result::commandFailure('exit 1'), '{"streams":[{"index":0}]}');
        self::assertTrue($this->client->streamData(self::PATH, true)->isFailure());
        self::assertSame(1, $this->clearCalls);
    }

    /**
     * The failure built from ffprobe's own carries it as its cause, so the Events page folds the
     * two into one row, as it folds each layer above that adds what it was doing.
     */
    public function testAFailureBuiltFromFfprobesOwnCarriesItAsItsCause(): void
    {
        $exit = Result::commandFailure('exit 1');
        $this->runReturns($exit, '{"streams":[{"index":0}]}');
        self::assertSame($exit, $this->client->streamData(self::PATH, true)->getCause());
    }

    /** A probe that printed nothing carries ffprobe's own failure as its cause too. */
    public function testAProbeThatPrintedNothingCarriesFfprobesFailureAsItsCause(): void
    {
        $none = Result::commandFailure('not found');
        $this->runReturns($none, '');
        self::assertSame($none, $this->client->streamData(self::PATH)->getCause());
    }

    /**
     * ffprobe exits 0 with valid JSON and still prints decoder warnings to stderr. Job
     * 37532 failed 48 files this way when the merged output was decoded.
     */
    public function testStreamDataDecodesStdoutAloneWhenStderrCarriesWarnings(): void
    {
        $this->runReturns(Result::success('ok'), '{"streams":[{"index":0}]}', '[eac3 @ 0x1] exponent 25 is out-of-range');

        $result = $this->client->streamData(self::PATH, true);

        self::assertTrue($result->isSuccess());
        self::assertSame(0, $result->getValue()[0]['index']);
    }

    public function testAudioStreamsDecodesStdoutAloneWhenStderrCarriesWarnings(): void
    {
        $this->runReturns(Result::success('ok'), '{"streams":[{"index":1}]}', '[hevc @ 0x1] VPS 0 does not exist');

        self::assertTrue($this->client->audioStreams(self::PATH)->isSuccess());
    }

    /** Warnings alone on stderr are not stream data, although the merged output is not empty. */
    public function testStreamDataFailsWhenOnlyStderrPrintedAnything(): void
    {
        $this->runReturns(Result::success('ok'), '', '[matroska @ 0x1] EBML header parsing failed');

        $result = $this->client->streamData(self::PATH);

        self::assertTrue($result->isFailure());
        self::assertSame('ffprobe returned invalid stream data for: ' . self::PATH, $result->getMessage());
    }

    public function testStreamDataFailsWhenTheStreamsKeyIsNotAList(): void
    {
        // Decodable JSON with a `streams` that is not an array. `?? null` makes the
        // missing case and the wrong-type case the same refusal.
        $this->runReturns(Result::success('ok'), '{"streams":"none"}');

        $result = $this->client->streamData(self::PATH);

        self::assertTrue($result->isFailure());
        self::assertSame('ffprobe returned invalid stream data for: ' . self::PATH, $result->getMessage());
    }

    public function testStreamDataFailsWhenThereIsNoStreamsKeyAtAll(): void
    {
        $this->runReturns(Result::success('ok'), '{"format":{"duration":"1.0"}}');

        self::assertTrue($this->client->streamData(self::PATH)->isFailure());
    }

    public function testStreamDataReindexesTheStreamsPositionally(): void
    {
        $this->runReturns(
            Result::success('ok'),
            '{"streams":{"2":{"index":2,"codec_type":"video"},"5":{"index":5,"codec_type":"audio"}}}',
        );

        $result = $this->client->streamData(self::PATH);

        self::assertTrue($result->isSuccess());
        // Track-edit snapshots address streams by position; leaking ffprobe's own keys
        // would make `$streams[0]` miss.
        self::assertSame([0, 1], array_keys($result->getValue()));
        self::assertSame('video', $result->getValue()[0]['codec_type']);
    }

    public function testAudioStreamsFailureNamesTheFileToo(): void
    {
        $this->runReturns(Result::success('ok'), '{"format":{}}');

        self::assertSame(
            'ffprobe returned no audio streams for: ' . self::PATH,
            $this->client->audioStreams(self::PATH)->getMessage(),
        );
    }

    public function testShowStreamsFailureNamesTheFileToo(): void
    {
        $this->runReturns(Result::commandFailure('not found'), '');

        self::assertSame(
            'ffprobe produced no output for: ' . self::PATH,
            $this->client->showStreams(self::PATH)->getMessage(),
        );
    }

    // Helpers

    /** Each chapter's start comes back in seconds and ascending, whatever order ffprobe printed. */
    public function testChapterStartsReadsEachChapterStartInOrder(): void
    {
        $this->runReturns(Result::success('ok'), '{"chapters":[{"start_time":"740.139400"},{"start_time":"0.000000"},{"start_time":"730.129400"}]}', '[hevc @ 0x1] Duplicate POC');

        $result = $this->client->chapterStarts(self::PATH);

        self::assertTrue($result->isSuccess());
        self::assertSame([0.0, 730.1294, 740.1394], $result->getValue());
        self::assertSame('ffprobe -v error -show_chapters -print_format json ' . escapeshellarg(self::PATH), $this->commands[0]);
    }

    /**
     * Keyframes are counted from the video stream's start time, as the split's stream copy counts
     * them, with the length of one frame from the stream's frame rate, and the window is read in
     * the file's own timestamps, which start there.
     */
    public function testKeyframeTimesCountFromTheVideoStreamsStart(): void
    {
        $this->runAnswers([
            '{"streams":[{"r_frame_rate":"25/1","start_time":"0.040000"}]}',
            '{"packets":[{"pts_time":"140.040000","flags":"K__"},{"pts_time":"150.040000","flags":"K__"},{"pts_time":"155.040000","flags":"___"},{"pts_time":"160.040000","flags":"K_D"},{"pts_time":"170.040000","flags":"K__"}]}',
        ]);

        $result = $this->client->keyframeTimes(self::PATH, 145.0, 165.0);

        self::assertTrue($result->isSuccess());
        self::assertSame(['times' => [150.0, 160.0], 'frame' => 0.04, 'video_start' => 0.0], $result->getValue());
        self::assertStringContainsString('-read_intervals 145.040%165.040', $this->commands[1]);
    }

    /**
     * The answer says how far after the start of the file its video starts, which a browser counts
     * its times from: in an MP4 whose sound starts at zero and whose video 21 milliseconds later, the
     * preview shows the frame at a time from the video's start that much later in the browser's own.
     */
    public function testKeyframeTimesSayHowFarAfterTheFilesStartItsVideoStarts(): void
    {
        $this->runAnswers([
            '{"streams":[{"r_frame_rate":"25/1","start_time":"0.021333"}],"format":{"start_time":"0.000000"}}',
            '{"packets":[{"pts_time":"62.421333","flags":"K__"}]}',
        ]);

        $result = $this->client->keyframeTimes(self::PATH, 45.0, 75.0);

        self::assertTrue($result->isSuccess());
        self::assertSame(0.021333, $result->getValue()['video_start']);
        self::assertSame([62.4], $result->getValue()['times']);
        self::assertStringContainsString('stream=r_frame_rate,start_time:format=start_time', $this->commands[0]);
    }

    /** A packet that names only a decoding time, or none, shows its frame at no known time, which an exact cut asks about. */
    public function testPacketsWithNoTimeToShowTheirFrameAreCounted(): void
    {
        $this->runAnswers([
            '{"streams":[{"r_frame_rate":"25/1","start_time":"0.000000"}],"format":{"start_time":"0.000000"}}',
            '{"packets":[{"pts_time":"0.000000","dts_time":"0.000000","flags":"K__"},{"dts_time":"0.040000","flags":"___"},{"flags":"___"}]}',
        ]);

        $read = $this->client->videoPackets(self::PATH, null, 10.0)->getValue();

        self::assertSame([[0.0, true], [0.04, false]], $read['packets']);
        self::assertSame(2, $read['untimed']);
    }

    /**
     * A video FFprobe gives no start time starts with its file, because a recording whose sound starts
     * three hours in holds its video there too, and a cut counted from zero is in none of it.
     */
    public function testAVideoWithNoStartTimeStartsWithItsFile(): void
    {
        $cases = [
            ['{"streams":[{"r_frame_rate":"25/1"}],"format":{"start_time":"10800.021000"}}', 10800.021, 10800.021],
            ['{"streams":[{"r_frame_rate":"25/1","start_time":"0.500000"}],"format":{}}', 0.5, 0.5],
            ['{"streams":[{"r_frame_rate":"25/1"}],"format":{}}', 0.0, 0.0],
            ['{"streams":[{"r_frame_rate":"25/1","start_time":"0.000000"}],"format":{"start_time":"-0.021000"}}', 0.0, -0.021],
        ];
        $this->runAnswers(array_column($cases, 0));
        foreach ($cases as [, $start, $fileStart]) {
            self::assertSame(['start' => $start, 'fileStart' => $fileStart, 'frame' => 0.04], $this->client->videoTiming(self::PATH)->getValue());
        }
    }

    /**
     * A file whose timestamps start far from zero, as a recording from a television tuner's
     * transport stream does, has its window read where its own timestamps put it. Reading the
     * window as if they started at zero found no keyframe at all.
     */
    public function testKeyframeTimesOfAFileWhoseTimestampsStartAtTenHours(): void
    {
        $this->runAnswers([
            '{"streams":[{"r_frame_rate":"24/1","start_time":"36001.400000"}]}',
            '{"packets":[{"pts_time":"36093.400000","flags":"K__"},{"pts_time":"36097.400000","flags":"K__"},{"pts_time":"36099.400000","flags":"K__"}]}',
        ]);

        $result = $this->client->keyframeTimes(self::PATH, 80.0, 110.0);

        self::assertTrue($result->isSuccess());
        self::assertSame(['times' => [92.0, 96.0, 98.0], 'frame' => 0.041667, 'video_start' => 0.0], $result->getValue());
        self::assertStringContainsString('-read_intervals 36081.400%36111.400', $this->commands[1]);
    }

    /**
     * The start time and the frame rate come from a read of the stream alone, because a read that
     * skips all but the keyframes reports a Matroska file's video as starting with its audio, 21
     * milliseconds early, at a thousand frames a second. Its keyframes then read 21 milliseconds
     * late, and a cut sent a thousandth before one starts the part on the next keyframe.
     */
    public function testKeyframeTimesTakeTheStartAndTheFrameRateFromAPlainRead(): void
    {
        $this->runAnswers([
            '{"streams":[{"r_frame_rate":"24/1","start_time":"0.000000"}]}',
            '{"packets":[{"pts_time":"94.000000","flags":"K__"},{"pts_time":"96.000000","flags":"K__"}]}',
        ]);

        $result = $this->client->keyframeTimes(self::PATH, 81.0, 111.0);

        self::assertTrue($result->isSuccess());
        self::assertSame(['times' => [94.0, 96.0], 'frame' => 0.041667, 'video_start' => 0.0], $result->getValue());
        self::assertStringNotContainsString('-skip_frame', $this->commands[0]);
        self::assertStringNotContainsString('-read_intervals', $this->commands[0]);
        self::assertStringNotContainsString('stream=', $this->commands[1]);
    }

    /**
     * A keyframe is a packet flagged as one, which is where the split's segment muxer can start a
     * part, and no frame is decoded. A read that decoded only the keyframes passed over HEVC packets
     * flagged as keyframes, so a part started on one farther from its cut, 8.26 seconds before the
     * episode's start on a real file.
     */
    public function testKeyframeTimesAreThePacketsFlaggedAsKeyframes(): void
    {
        $this->runAnswers([
            '{"streams":[{"r_frame_rate":"24000/1001","start_time":"0.000000"}]}',
            '{"packets":[{"pts_time":"837.503000","flags":"K__"},{"pts_time":"840.000000","flags":"___"},{"pts_time":"847.930000","flags":"K__"},{"dts_time":"850.000000","flags":"K__"}]}',
        ]);

        $result = $this->client->keyframeTimes(self::PATH, 830.97, 860.97);

        self::assertTrue($result->isSuccess());
        self::assertSame([837.503, 847.93, 850.0], $result->getValue()['times']);
        self::assertStringContainsString('-show_entries packet=pts_time,dts_time,flags', $this->commands[1]);
        self::assertStringNotContainsString('-skip_frame', $this->commands[1]);
    }

    /**
     * An exact cut reads every packet near its cut in decoding order, keyframes and the rest, each
     * with its time from the video stream's start, because which frames a copy can keep depends on
     * the order the frames are decoded in.
     */
    public function testVideoPacketsAreEveryPacketInDecodingOrderFromTheStreamsStart(): void
    {
        $this->runAnswers([
            '{"streams":[{"r_frame_rate":"25/1","start_time":"0.021000"}]}',
            '{"packets":[{"pts_time":"57.621000","flags":"K__","pos":"4000","size":"900"},{"pts_time":"57.781000","flags":"___"},{"pts_time":"57.701000","flags":"___"},{"flags":"___"},{"dts_time":"57.741000","flags":"___"}]}',
        ]);

        $result = $this->client->videoPackets(self::PATH, 45.0, 75.0);

        self::assertTrue($result->isSuccess());
        self::assertSame(['start' => 0.021, 'fileStart' => 0.021, 'frame' => 0.04, 'packets' => [[57.6, true], [57.76, false], [57.68, false], [57.72, false]], 'places' => [[4000, 900], null, null, null], 'untimed' => 2], $result->getValue());
        self::assertStringContainsString('-read_intervals 45.021%75.021', $this->commands[1]);
    }

    /**
     * The video an exact cut re-encodes is read with its side data, the stream's and its first
     * frame's, and with the start of the whole file, which a seek counts from.
     */
    public function testVideoFactsReadTheStreamItsHdrSideDataAndTheFilesStart(): void
    {
        $this->runAnswers([
            '{"frames":[{"side_data_list":[{"side_data_type":"Mastering display metadata","red_x":"34000/50000"},{"side_data_type":"Content light level metadata","max_content":1000}]}],'
            . '"streams":[{"index":0,"codec_name":"hevc","profile":"Main 10","side_data_list":[{"side_data_type":"DOVI configuration record","dv_profile":8}]}],"format":{"start_time":"-0.021000","duration":"120.021000","nb_streams":3}}',
        ]);

        $result = $this->client->videoFacts(self::PATH);

        self::assertTrue($result->isSuccess());
        $facts = $result->getValue();
        self::assertSame('hevc', $facts['stream']['codec_name']);
        self::assertSame(['DOVI configuration record', 'Mastering display metadata', 'Content light level metadata'], array_keys($facts['sideData']));
        self::assertSame('34000/50000', $facts['sideData']['Mastering display metadata']['red_x']);
        self::assertSame(-0.021, $facts['formatStart']);
        self::assertEqualsWithDelta(120.0, $facts['formatEnd'], 0.0001);
        self::assertSame(3, $facts['streamCount']);
        self::assertStringContainsString('-select_streams v:0 -read_intervals %+#1 -show_streams -show_format -show_frames', self::unquoted($this->commands[0]));
    }

    /**
     * The pictures and the sound come in the order they are stored, in the file's own times, without the
     * packets of a cover or of a subtitle and without one that names no time. An end is always named, because
     * FFprobe read nothing of some files on a lab guest for a range without one.
     */
    public function testThePicturesAndTheSoundAreReadInTheOrderTheyAreStored(): void
    {
        $streams = '"streams":[{"index":0,"codec_type":"video","disposition":{"attached_pic":1}},{"index":1,"codec_type":"audio","disposition":{"attached_pic":0}},{"index":2,"codec_type":"video","disposition":{"attached_pic":0}},{"index":3,"codec_type":"subtitle"},{"index":4,"codec_type":"audio"}]';
        $this->runAnswers([
            '{"packets":[{"stream_index":0,"pts_time":"0.0","flags":"K__"},{"stream_index":2,"pts_time":"58.040000","flags":"K__"},{"stream_index":1,"pts_time":"58.010000","flags":"K__"},{"stream_index":2,"flags":"___"},{"stream_index":3,"pts_time":"58.0","flags":"K__"},{"stream_index":2,"pts_time":"58.000000","flags":"___"},{"stream_index":4,"pts_time":"58.020000","flags":"K__"}],' . $streams . '}',
            '{"packets":[],' . $streams . '}',
        ]);

        $read = $this->client->pictureAndSoundPackets(self::PATH, 58.0);

        self::assertTrue($read->isSuccess(), $read->getMessage());
        self::assertSame(['video' => 2, 'audio' => [1, 4], 'packets' => [[2, 58.04, true], [1, 58.01, true], [2, 58.0, false], [4, 58.02, true]]], $read->getValue());
        self::assertStringContainsString('-read_intervals 58.000%10000058.000', $this->commands[0]);
        self::assertSame([], $this->client->pictureAndSoundPackets(self::PATH, 1.5, 4.25)->getValue()['packets']);
        self::assertStringContainsString('-read_intervals 1.500%4.250', $this->commands[1]);
    }

    /** A file whose video stream cannot be read answers a failure, and its keyframes are not read. */
    public function testKeyframeTimesFailWhenTheStreamCannotBeRead(): void
    {
        $this->runner->method('run')->willReturnCallback(function (CommandLine $command): Result {
            $this->commands[] = $command->render();

            return Result::commandFailure('exit 1');
        });
        $this->runner->method('stdout')->willReturn('');

        self::assertTrue($this->client->keyframeTimes(self::PATH, 80.0, 110.0)->isFailure());
        self::assertCount(1, $this->commands);
    }

    /** Each chapter carries its title, and one with none has an empty one. */
    public function testChaptersCarryTheirTitlesInOrder(): void
    {
        $this->runReturns(Result::success('ok'), '{"chapters":[{"start_time":"5.5","tags":{"title":"Middle"}},{"start_time":"0.000000"},{"tags":{"title":"No start"}}]}');

        self::assertSame(
            [['start' => 0.0, 'title' => ''], ['start' => 5.5, 'title' => 'Middle']],
            $this->client->chapters(self::PATH)->getValue(),
        );
    }

    /** A file with no chapters answers an empty list, and a failed probe is a failure. */
    public function testChapterStartsOfAFileWithoutChaptersIsEmptyAndAFailedProbeFails(): void
    {
        $this->runReturns(Result::success('ok'), '{"chapters":[]}');
        self::assertSame([], $this->client->chapterStarts(self::PATH)->getValue());

        $failing = self::createStub(CommandRunner::class);
        $failing->method('run')->willReturn(Result::commandFailure('exit 1'));
        $client = new FfprobeClient($failing, new ResultHandler(new SpyLogger()), ToolPaths::offPath());
        self::assertTrue($client->chapterStarts(self::PATH)->isFailure());
    }

    /** `-select_streams s` keeps the list to subtitle streams, in the order `-map 0:s:N` counts. */
    public function testSubtitleStreamsSelectsSubtitlesOnlyInOrder(): void
    {
        $this->runReturns(Result::success('ok'), '{"streams":{"3":{"index":2,"codec_name":"mov_text"},"4":{"index":3,"codec_name":"subrip"}}}', '[h264 @ 0x1] warning');

        $result = $this->client->subtitleStreams(self::PATH);

        self::assertTrue($result->isSuccess());
        self::assertSame([2, 3], array_column($result->getValue(), 'index'));
        self::assertSame('ffprobe -v error -show_streams -select_streams s -print_format json ' . escapeshellarg(self::PATH), $this->commands[0]);
        self::assertSame(1, $this->clearCalls);
    }

    /** A file with no subtitle streams answers an empty list, and bad JSON or a failed run fails. */
    public function testSubtitleStreamsOfAFileWithoutThemIsEmptyAndAFailedProbeFails(): void
    {
        $this->runReturns(Result::success('ok'), '{"streams":[]}');
        self::assertSame([], $this->client->subtitleStreams(self::PATH)->getValue());

        $garbled = self::createStub(CommandRunner::class);
        $garbled->method('run')->willReturn(Result::success('ok'));
        $garbled->method('stdout')->willReturn('not json');
        $client = new FfprobeClient($garbled, new ResultHandler(new SpyLogger()), ToolPaths::offPath());
        self::assertTrue($client->subtitleStreams(self::PATH)->isFailure());

        $failing = self::createStub(CommandRunner::class);
        $failing->method('run')->willReturn(Result::commandFailure('exit 1'));
        $failing->method('stdout')->willReturn('{"streams":[]}');
        $client = new FfprobeClient($failing, new ResultHandler(new SpyLogger()), ToolPaths::offPath());
        self::assertTrue($client->subtitleStreams(self::PATH)->isFailure());
    }

    /**
     * $output is stdout followed by $stderr, as the runner merges them.
     *
     * @param Result<mixed> $execResult
     */
    private function runReturns(Result $execResult, string $stdout, string $stderr = ''): void
    {
        $this->runner->method('run')->willReturnCallback(
            function (CommandLine $command) use ($execResult): Result {
                $this->commands[] = $command->render();

                return $execResult;
            },
        );
        $this->runner->method('output')->willReturn(trim($stdout . "\n" . $stderr));
        $this->runner->method('stdout')->willReturn($stdout);
    }

    /**
     * Each run succeeds and prints the next of `$stdouts`, which stdout() then answers.
     *
     * @param list<string> $stdouts
     */
    private function runAnswers(array $stdouts): void
    {
        $last = '';
        $this->runner->method('run')->willReturnCallback(
            function (CommandLine $command) use (&$stdouts, &$last): Result {
                $this->commands[] = $command->render();
                $last = array_shift($stdouts) ?? '';

                return Result::success('ok');
            },
        );
        $this->runner->method('stdout')->willReturnCallback(static function () use (&$last): string {
            return $last;
        });
    }

    /**
     * The frames an MP4's edit list hides before its first picture have times below zero, and a seek
     * to the start passes over them, so a read from the file's first packet names no start time.
     */
    public function testVideoPacketsFromTheFilesFirstPacketAreReadWithNoSeek(): void
    {
        $this->runAnswers([
            '{"streams":[{"r_frame_rate":"25/1","start_time":"0.000000"}]}',
            '{"packets":[{"pts_time":"-1.280000","flags":"KD_"},{"pts_time":"0.000000","flags":"___"},{"pts_time":"3.520000","flags":"K__"}]}',
        ]);

        $result = $this->client->videoPackets(self::PATH, null, 15.0);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame([[-1.28, true], [0.0, false], [3.52, true]], $result->getValue()['packets']);
        self::assertStringContainsString('-read_intervals %15.000', $this->commands[1]);
    }

    /** A first packet before the stream's own start is one the edit list hides. */
    public function testAFileHidesItsFirstFramesWhenItsFirstPacketComesBeforeTheStreamsStart(): void
    {
        $this->runAnswers([
            '{"packets":[{"pts_time":"-1.280000"}],"streams":[{"start_time":"0.000000"}]}',
            '{"packets":[{"pts_time":"0.080000"}],"streams":[{"start_time":"0.080000"}]}',
        ]);

        self::assertTrue($this->client->hidesFirstFrames(self::PATH)->getValue());
        self::assertFalse($this->client->hidesFirstFrames(self::PATH)->getValue());
        self::assertStringContainsString('-read_intervals %+#1', self::unquoted($this->commands[0]));
    }

    /** A command without the quotes that a shell on Linux needs around some arguments. */
    private static function unquoted(string $command): string
    {
        return str_replace("'", '', $command);
    }
}
