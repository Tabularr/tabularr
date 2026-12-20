<?php

declare(strict_types=1);

namespace Tests\Unit\Streaming;

use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Process\CommandLine;
use App\Core\Process\CommandRunner;
use App\Streaming\SourceFacts;
use App\Streaming\SourceProbe;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\ToolPaths;

/**
 * Where a file's clock starts and which video track is the film, from ffprobe's answer, in the
 * shapes ffmpeg 7.1 gave for the lab's files.
 */
final class SourceProbeTest extends TestCase
{
    /** @return iterable<string, array{string, float, float, int|null}> */
    public static function answers(): iterable
    {
        $video = '{"codec_name":"h264","codec_type":"video","nb_frames":"28771","disposition":{"attached_pic":0,"still_image":0}}';
        $sound = '{"codec_name":"ac3","codec_type":"audio","disposition":{"attached_pic":0,"still_image":0}}';
        $still = '{"codec_name":"mjpeg","codec_type":"video","nb_frames":"1","disposition":{"attached_pic":0,"still_image":0}}';
        $cover = '{"codec_name":"png","codec_type":"video","disposition":{"attached_pic":1,"still_image":0}}';
        $tsVideo = '{"codec_name":"h264","codec_type":"video","disposition":{"attached_pic":0}}';

        yield 'a recording whose clock starts at 40,001.4 seconds' => ['{"streams":[' . $tsVideo . ',' . $sound . '],"format":{"start_time":"40001.400000"}}', 40001.4, 40001.4, 0];
        yield 'a recording ffmpeg reads from below 0, as it does near the wrap' => ['{"streams":[' . $tsVideo . '],"format":{"start_time":"-21.617689"}}', -21.617689, -21.617689, 0];
        yield 'a transport stream that ffmpeg wrote' => ['{"streams":[' . $tsVideo . '],"format":{"start_time":"1.478000"}}', 1.478, 1.478, 0];
        yield 'an MKV whose sound starts a few milliseconds before 0' => ['{"streams":[' . $video . ',' . $sound . '],"format":{"start_time":"-0.005000"}}', -0.005, 0.0, 0];
        yield 'an MP4 whose first picture is two frames late' => ['{"streams":[' . $video . '],"format":{"start_time":"0.083000"}}', 0.083, 0.0, 0];
        yield 'a start just under the line' => ['{"streams":[' . $video . '],"format":{"start_time":"0.499000"}}', 0.499, 0.0, 0];
        yield 'a start on the line' => ['{"streams":[' . $video . '],"format":{"start_time":"0.500000"}}', 0.5, 0.5, 0];
        yield 'a still picture before the film' => ['{"streams":[' . $still . ',' . $video . ',' . $sound . '],"format":{"start_time":"0.000000"}}', 0.0, 0.0, 1];
        yield 'a cover flagged as one before the film' => ['{"streams":[' . $cover . ',' . $video . '],"format":{"start_time":"0.000000"}}', 0.0, 0.0, 1];
        yield 'two films, the first one played as before' => ['{"streams":[' . $video . ',' . $video . '],"format":{"start_time":"0.000000"}}', 0.0, 0.0, 0];
        yield 'pictures alone' => ['{"streams":[' . $still . ',' . $sound . ',' . $cover . '],"format":{"start_time":"0.000000"}}', 0.0, 0.0, null];
        yield 'no video at all' => ['{"streams":[' . $sound . '],"format":{"start_time":"0.000000"}}', 0.0, 0.0, null];
        yield 'Motion JPEG whose frames are not counted, as in an MKV' => ['{"streams":[{"codec_name":"mjpeg","codec_type":"video"}],"format":{"start_time":"0.000000"}}', 0.0, 0.0, 0];
        yield 'Motion JPEG of many frames, as in an AVI' => ['{"streams":[{"codec_name":"mjpeg","codec_type":"video","nb_frames":"2400"}],"format":{}}', 0.0, 0.0, 0];
        yield 'a still image flagged as one by a newer ffprobe' => ['{"streams":[{"codec_name":"hevc","codec_type":"video","disposition":{"still_image":1}},' . $video . '],"format":{}}', 0.0, 0.0, 1];
    }

    #[DataProvider('answers')]
    public function testTheAnswerGivesTheClockAndTheTrack(string $answer, float $start, float $shift, ?int $videoTrack): void
    {
        $facts = SourceProbe::parse($answer);

        self::assertNotNull($facts);
        self::assertEqualsWithDelta($start, $facts->start, 1e-9);
        self::assertEqualsWithDelta($shift, $facts->shift(), 1e-9);
        self::assertSame($videoTrack, $facts->videoTrack);
        self::assertEquals($facts, SourceFacts::parse($facts->serialize()));
    }

    /**
     * 694: ffmpeg counts a cover in an MP4's tags among the video tracks, before the film when the
     * tags come first, though the MP4 lists no track for it, so the film is the file's own first
     * track. A still picture that is a track of its own counts in both.
     */
    public function testACoverBeforeTheFilmIsNoTrackOfTheFile(): void
    {
        $cover = '{"codec_name":"mjpeg","codec_type":"video","disposition":{"attached_pic":1}}';
        $still = '{"codec_name":"mjpeg","codec_type":"video","nb_frames":"1","disposition":{"attached_pic":0}}';
        $film = '{"codec_name":"h264","codec_type":"video","nb_frames":"28771"}';

        $covered = SourceProbe::parse('{"streams":[' . $cover . ',' . $still . ',' . $film . '],"format":{}}');

        self::assertNotNull($covered);
        self::assertSame([2, 1], [$covered->videoTrack, $covered->trackInFile()]);
        self::assertEquals($covered, SourceFacts::parse($covered->serialize()));
        self::assertNull(SourceProbe::parse('{"streams":[' . $cover . '],"format":{}}')?->trackInFile());
        self::assertSame(0, SourceFacts::parse('start:1.500000 video:0')?->coversBefore, 'A session kept before the count still reads.');
    }

    /** A file ffprobe cannot read plays as before, on its own clock from its first video track. */
    public function testAnUnreadableFileIsPlayedAsBefore(): void
    {
        foreach (['', 'not json', '{}', '[]'] as $answer) {
            self::assertNull(SourceProbe::parse($answer), $answer);
        }
        $runner = self::createStub(CommandRunner::class);
        $runner->method('run')->willReturn(Result::commandFailure('Invalid data found when processing input'));
        $runner->method('output')->willReturn('{"format":{"start_time":"40001.4"}}');

        self::assertEquals(SourceFacts::unknown(), (new SourceProbe(self::createStub(LoggerInterface::class), ToolPaths::offPath(), $runner))->read('/media/rec.ts'));
        self::assertNull(SourceFacts::parse('start:x video:0'));
    }

    /**
     * ffprobe's length of the file runs from its first picture or sound, which an MP4 whose edit
     * list starts late plays for, and a session keeps it for its restarts.
     */
    public function testTheAnswerGivesTheLengthOfTheFileWhereFfprobeHasOne(): void
    {
        $facts = SourceProbe::parse('{"streams":[{"codec_type":"video","codec_name":"h264"}],"format":{"start_time":"9.978000","duration":"600.125000"}}');

        self::assertNotNull($facts);
        self::assertEqualsWithDelta(600.125, $facts->length, 1e-9);
        self::assertEquals($facts, SourceFacts::parse($facts->serialize()));
        self::assertNull(SourceProbe::parse('{"streams":[],"format":{"start_time":"1.4","duration":"N/A"}}')?->length);
        self::assertNull(SourceFacts::parse('start:1.500000 video:0')?->length, 'A session kept before the length still reads.');
    }

    /**
     * An MKV and an MP4 hold the decoding parameters of H.264 apart from its pictures, and a
     * transport stream holds them among the pictures, which ffprobe's `is_avc` tells. A session keeps
     * the answer for its restarts, and only the track that plays counts.
     */
    public function testTheAnswerSaysWhetherTheParametersOfH264AreHeldApart(): void
    {
        $apart = SourceProbe::parse('{"streams":[{"codec_type":"video","codec_name":"h264","is_avc":"true"}],"format":{"start_time":"0.000000"}}');

        self::assertNotNull($apart);
        self::assertTrue($apart->parametersApart);
        self::assertEquals($apart, SourceFacts::parse($apart->serialize()));
        self::assertFalse(SourceProbe::parse('{"streams":[{"codec_type":"video","codec_name":"h264","is_avc":"false"}],"format":{}}')?->parametersApart);
        self::assertFalse(SourceProbe::parse('{"streams":[{"codec_type":"video","codec_name":"hevc"}],"format":{}}')?->parametersApart);
        self::assertFalse(SourceProbe::parse('{"streams":[{"codec_type":"video","codec_name":"mjpeg","disposition":{"attached_pic":1},"is_avc":"true"},{"codec_type":"video","codec_name":"hevc"}],"format":{}}')?->parametersApart);
        self::assertFalse(SourceFacts::parse('start:1.500000 video:0 length:5.000000')?->parametersApart, 'A session kept before this still reads.');
    }

    public function testFfprobeIsAskedForTheStartAndTheVideoTracksAlone(): void
    {
        $argv = [];
        $runner = self::createStub(CommandRunner::class);
        $runner->method('run')->willReturnCallback(static function (CommandLine $command) use (&$argv): Result {
            $argv = $command->argv();

            return Result::success();
        });
        $runner->method('output')->willReturn('{"streams":[],"format":{"start_time":"40001.400000"}}');

        $facts = (new SourceProbe(self::createStub(LoggerInterface::class), ToolPaths::offPath(), $runner))->read('/media/100% rec!.ts');

        self::assertSame(['ffprobe', '-v', 'quiet', '-show_entries', 'format=start_time,duration:stream=codec_type,codec_name,nb_frames,is_avc:stream_disposition=attached_pic,still_image', '-print_format', 'json', '/media/100% rec!.ts'], $argv);
        self::assertSame('start:40001.400000 video:-', $facts->serialize());
    }
}
