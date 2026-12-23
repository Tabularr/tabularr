<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Splitting;

use App\Core\Models\Result;
use App\Core\Models\RunStop;
use App\Core\Process\CommandLine;
use App\Core\Process\CommandRunner;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Pipeline\Processors\FfprobeClient;
use App\MediaProcessing\Splitting\ExactCutEncoder;
use App\MediaProcessing\Splitting\ExactCutFiles;
use App\MediaProcessing\Splitting\ExactCutPlan;
use App\MediaProcessing\Splitting\ExactCutPoint;
use App\MediaProcessing\Splitting\ExactCutter;
use App\MediaProcessing\Splitting\MatroskaVideoMerge;
use PHPUnit\Framework\TestCase;
use Tests\Support\FileTransferFactory;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Support\ToolPaths;

/**
 * The commands an exact cut runs, as the lab measured them to start a part on the frame at its cut
 * and end the part before it on the frame before (the private verify/exact-cuts-measured-then-built-2026-12-22).
 */
final class ExactCutterTest extends TestCase
{
    use CreatesTemporaryDirectories;

    /** @var list<list<string>> */
    private array $ran = [];

    /** @var list<array{string, string, int, string}> */
    private array $merged = [];

    /** How many commands a time limit ends before they start. */
    private int $stopped = 0;

    /** The time FFprobe reads of the first packet of the copied piece, the keyframe at 62.4 seconds in the file's own times, 10 seconds later. */
    private string $firstPacket = '72.421000,';

    /**
     * The times of the first and the last frame FFmpeg re-encoded, in the file's own times, or null for
     * the frames the command asked for.
     *
     * @var list<float>|null
     */
    private ?array $shown = null;

    /** What `ffmpeg -bsfs`, `-protocols`, and `-encoders` print. */
    private string $listing = "noise\nsetts\n concatf\n V....D libx264 H.264\n V....D libx265 H.265\n";

    /** An MP4 whose video starts at 0.021 seconds, cut at 60.2 seconds from the start of its video. */
    private function plan(): ExactCutPlan
    {
        return new ExactCutPlan(
            ['index' => 0, 'codec_name' => 'h264', 'profile' => 'High', 'level' => 31, 'pix_fmt' => 'yuv420p', 'codec_tag_string' => 'avc1'],
            [],
            0.021,
            0.0,
            [new ExactCutPoint(60.2, 62.4, 55, 60.2, 0, 57.6)],
        );
    }

    public function testThePartAfterTheCutReencodesFromTheCutAnchoredToTheCopiedKeyframeAndCopiesTheRestWithoutItsLeadingPictures(): void
    {
        $dir = $this->createTemporaryDirectory('exact-cutter');
        $written = [];
        $result = $this->cutter()->writeVideo('/media/Show.mp4', $this->plan(), 0, null, $dir . '/part.mp4.tabularr-part', function (string $path) use (&$written): void {
            $written[] = basename($path);
        });

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(['part.mp4-copy.ts.tabularr-part', 'part.mp4-head.ts.tabularr-part', 'part.mp4-pieces.txt.tabularr-part'], $written);
        $copy = $this->command('-copy.ts');
        // Packets shown before the keyframe at 62.4 are left out, in the file's own times, 0.021 later.
        self::assertContains("noise=drop='lt(pts*tb\\,62.420500)',setts=pts=PTS+10/TB:dts=DTS+10/TB", $copy);
        $head = $this->command('-head.ts');
        // The keyframe before the cut is shown at 57.621, and the seek goes a second before it.
        self::assertSame(['-ss', '56.621000', '-i'], array_slice($head, (int) array_search('-ss', $head, true), 3));
        self::assertNotContains('-seek_timestamp', $head);
        self::assertContains("select='gte(t\\,60.220500)',split[kept][told];[told]select='eq(n\\,0)+eq(n\\,54)',showinfo,nullsink;[kept]null", $head);
        self::assertSame('55', $head[array_search('-frames:v', $head, true) + 1]);
        // The copied keyframe is read at 72.421, its own time 10 seconds later, so the head starts 2.2 seconds before it.
        self::assertContains('setts=pts=PTS-STARTPTS+70.221000/TB:dts=DTS-STARTPTS+70.221000/TB', $head);
        self::assertContains('1/90000', $head);
        $pieces = (string) file_get_contents($dir . '/part.mp4-pieces.txt.tabularr-part');
        self::assertSame(["'" . $dir . "/part.mp4-head.ts.tabularr-part'", "'" . $dir . "/part.mp4-copy.ts.tabularr-part'"], array_values(array_filter(explode("\n", $pieces))));
    }

    /** A file that starts at 0.08 seconds is sought that much less far, because FFmpeg counts a seek and the frames it drops from the file's own start. */
    public function testTheReencodeOfAFileThatStartsAfterZeroIsSoughtFromItsStart(): void
    {
        $this->firstPacket = '62.880000,';
        $plan = new ExactCutPlan(['index' => 0, 'codec_name' => 'h264', 'profile' => 'High'], [], 0.08, 0.08, [new ExactCutPoint(50.72, 52.8, 52, 50.6, 3, 48.0)]);
        $dir = $this->createTemporaryDirectory('exact-cutter');
        self::assertTrue($this->cutter()->writeVideo('/media/joined.mkv', $plan, 0, null, $dir . '/part.mkv.tabularr-part', static function (): void {})->isSuccess());

        $head = $this->command('-head.ts');
        self::assertSame(['-ss', '47.000000', '-i'], array_slice($head, (int) array_search('-ss', $head, true), 3));
        self::assertStringStartsWith("select='gte(t\\,50.799500)',", $head[array_search('-vf', $head, true) + 1]);
    }

    /** A part that starts after the file's last keyframe is re-encoded to the end, and nothing of it is copied. */
    public function testAPartAfterTheLastKeyframeIsReencodedToTheEnd(): void
    {
        $plan = new ExactCutPlan(['index' => 0, 'codec_name' => 'h264', 'profile' => 'High'], [], 0.0, 0.0, [new ExactCutPoint(115.4, 120.08, 117, 115.4, 0, 115.2, true)]);
        $dir = $this->createTemporaryDirectory('exact-cutter');
        $written = [];
        $result = $this->cutter()->writeVideo('/media/Show.mkv', $plan, 0, null, $dir . '/part.mkv.tabularr-part', function (string $path) use (&$written): void {
            $written[] = basename($path);
        });

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(['part.mkv-head.ts.tabularr-part', 'part.mkv-pieces.txt.tabularr-part'], $written);
        self::assertSame('117', $this->command('-head.ts')[array_search('-frames:v', $this->command('-head.ts'), true) + 1]);
    }

    public function testAReencodedPieceTakesTheTimesTheCopyReadsWhereTheyDifferFromFfprobes(): void
    {
        $this->firstPacket = '72.400000,';
        $dir = $this->createTemporaryDirectory('exact-cutter');
        self::assertTrue($this->cutter()->writeVideo('/media/Show.mp4', $this->plan(), 0, null, $dir . '/part.mp4.tabularr-part', static function (): void {})->isSuccess());

        self::assertContains('setts=pts=PTS-STARTPTS+70.200000/TB:dts=DTS-STARTPTS+70.200000/TB', $this->command('-head.ts'));
    }

    public function testThePartReadsItsOtherTracksFromTheCutByTheFilesOwnTimesAndItsVideoFromThePieces(): void
    {
        $plan = new ExactCutPlan(
            ['index' => 1, 'codec_name' => 'hevc', 'profile' => 'Main 10', 'codec_tag_string' => 'hvc1'],
            [],
            0.0,
            -0.021,
            [new ExactCutPoint(60.24, 62.4, 54, 60.24, 0, 57.6), new ExactCutPoint(120.0, 120.0, 0, 120.0, 0, 115.2)],
        );
        $streams = [
            ['index' => 0, 'codec_type' => 'audio', 'tags' => ['language' => 'fre']],
            ['index' => 1, 'codec_type' => 'video', 'tags' => ['language' => 'eng', 'title' => 'Picture', 'BPS' => '1', 'DURATION' => '1']],
            ['index' => 2, 'codec_type' => 'subtitle'],
            ['index' => 3, 'codec_type' => 'video', 'disposition' => ['attached_pic' => 1]],
        ];

        $argv = $this->cutter()->partCommand('/media/Show.mp4', $plan, 0, 1, $streams, '/tmp/pieces.txt', '/tmp/part.mp4')->argv();

        self::assertSame(['-seek_timestamp', '1', '-itsoffset', '-60.240000', '-ss', '60.240000', '-i', '/media/Show.mp4'], array_slice($argv, 3, 8));
        self::assertSame(['-itsoffset', '-70.240000', '-i', 'concatf:/tmp/pieces.txt'], array_slice($argv, 11, 4));
        self::assertSame(['-map', '0:0', '-map', '1:v:0', '-map', '0:2', '-metadata:s:v:0', 'language=eng', '-metadata:s:v:0', 'title=Picture'], array_slice($argv, 15, 10));
        // One map of a stream's metadata stops FFmpeg copying the tags of every other stream.
        self::assertSame([], array_values(array_filter($argv, static fn(string $argument): bool => str_starts_with($argument, '-map_metadata'))));
        // What mkvmerge measured over the whole file is not true of a part.
        self::assertSame([], array_values(array_intersect(['BPS=1', 'DURATION=1'], $argv)));
        // The part ends at the next cut on the output's own times, never on the input's.
        self::assertSame(['-copypriorss', '0', '-tag:v', 'hvc1', '-bsf:s', "setts=duration='min(DURATION\\,max(0\\,59.760000/TB-PTS))'", '-t', '59.760000', '-avoid_negative_ts', 'make_zero', '/tmp/part.mp4'], array_slice($argv, -11));
        self::assertSame(1, count(array_keys($argv, '-t', true)));
    }

    public function testAnFfmpegWithoutTheFiltersOrTheEncoderKeepsTheCutACopyMakes(): void
    {
        $ffprobe = self::createStub(FfprobeClient::class);
        $ffprobe->method('videoFacts')->willReturn(Result::successWithArray(['stream' => ['codec_name' => 'hevc', 'profile' => 'Main'], 'sideData' => [], 'formatStart' => 0.0, 'streamCount' => 2]));
        $this->listing = "noise\nsetts\n concatf\n V....D libx264 H.264\n";
        self::assertSame('because the FFmpeg Tabularr runs has no H.265 encoder, libx265', $this->cutter($ffprobe)->refusal('/media/Show.mkv'));

        $this->listing = "noise\n concatf\n V....D libx264 H.264\n V....D libx265 H.265\n";
        self::assertSame('because the FFmpeg Tabularr runs cannot join re-encoded video to copied video, which FFmpeg 7.1 can', $this->cutter($ffprobe)->refusal('/media/Show.mkv'));

        $this->listing = "noise\nsetts\n concatf\n V....D libx264 H.264\n V....D libx265 H.265\n";
        self::assertNull($this->cutter($ffprobe)->refusal('/media/Show.mkv'));
    }

    /**
     * A part of a Dolby Vision file takes its video from transport stream pieces, which keep the
     * metadata in every frame and drop the configuration record a player reads to show Dolby Vision,
     * as a lab guest measured, so FFmpeg's dovi_rpu filter writes the record again, with each frame's
     * metadata as it is, and an MP4 is written with the box that holds it, which FFmpeg writes only
     * when told to.
     */
    public function testAPartOfADolbyVisionFileGetsItsConfigurationRecordBack(): void
    {
        $plan = new ExactCutPlan(
            ['index' => 0, 'codec_name' => 'hevc', 'profile' => 'Main 10', 'codec_tag_string' => 'hvc1'],
            [ExactCutEncoder::DOLBY_VISION => ['dv_profile' => 8, 'dv_bl_signal_compatibility_id' => 1]],
            0.0,
            0.0,
            [new ExactCutPoint(60.24, 62.4, 54, 60.24, 0, 57.6)],
        );
        $streams = [['index' => 0, 'codec_type' => 'video'], ['index' => 1, 'codec_type' => 'audio']];

        $mp4 = $this->cutter()->partCommand('/media/Show.mp4', $plan, 0, null, $streams, '/tmp/pieces.txt', '/tmp/.part.mp4.tabularr-part')->argv();
        $plain = $this->cutter()->partCommand('/media/Show.mp4', $this->plan(), 0, null, $streams, '/tmp/pieces.txt', '/tmp/part.mp4')->argv();
        $this->firstPacket = '72.400000,';
        $dir = $this->createTemporaryDirectory('exact-cutter');
        self::assertTrue($this->cutter()->writePart('/media/Show.mkv', $plan, 0, null, $streams, $dir . '/part.mkv.tabularr-part', $this->files())->isSuccess());
        $mkv = $this->command('-video.mkv');

        self::assertSame('dovi_rpu=compression=none', $mkv[array_search('-bsf:v:1', $mkv, true) + 1]);
        self::assertNotContains('-strict', $mkv);
        self::assertSame('dovi_rpu=compression=none', $mp4[array_search('-bsf:v', $mp4, true) + 1]);
        self::assertSame('unofficial', $mp4[array_search('-strict', $mp4, true) + 1]);
        self::assertNotContains('-bsf:v', $plain);
    }

    /**
     * FFmpeg stores the video of one input apart from the sound of another, so the source's tracks and
     * the video each go to a file of their own, the video's track with the number the first file gives
     * it, and the merge puts them together. What the part was made from goes as soon as it is used.
     */
    public function testAMatroskaPartIsMergedFromAFileOfTheTracksAndAFileOfTheVideo(): void
    {
        $plan = new ExactCutPlan(['index' => 1, 'codec_name' => 'h264', 'profile' => 'High'], [], 0.0, 0.0, [new ExactCutPoint(60.2, 62.4, 55, 60.2, 0, 57.6), new ExactCutPoint(120.0, 120.0, 0, 120.0, 0, 115.2)]);
        $streams = [
            ['index' => 0, 'codec_type' => 'audio', 'tags' => ['language' => 'eng']],
            ['index' => 1, 'codec_type' => 'video', 'tags' => ['title' => 'Picture', 'NUMBER_OF_FRAMES' => '9'], 'disposition' => ['default' => 1, 'original' => 1, 'forced' => 0]],
            ['index' => 2, 'codec_type' => 'attachment'],
            ['index' => 3, 'codec_type' => 'video', 'disposition' => ['attached_pic' => 1]],
        ];
        $dir = $this->createTemporaryDirectory('exact-cutter');
        $part = $dir . '/part.mkv.tabularr-part';
        $prepared = [];

        $result = $this->cutter()->writePart('/media/Show.mkv', $plan, 0, 1, $streams, $part, $this->files(), static function (CommandLine $command) use (&$prepared): Result {
            $prepared[] = $command->argv();

            return Result::successWithObject($command);
        });

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $tracks = $this->command('-tracks.mkv');
        self::assertSame([$tracks], $prepared, 'the caller adds to the command that copies the source, alone');
        self::assertSame(['/media/Show.mkv', '-map', '0:0', '-map', '0:1', '-map', '0:2', '-map_chapters'], array_slice($tracks, (int) array_search('-i', $tracks, true) + 1, 8));
        self::assertSame('noise=drop=1', $tracks[array_search('-bsf:v:0', $tracks, true) + 1]);
        self::assertSame('59.800000', $tracks[array_search('-t', $tracks, true) + 1]);
        $video = $this->command('-video.mkv');
        self::assertSame(1, count(array_keys($video, '-i', true)));
        self::assertSame(['-map', '0:v:0', '-map', '0:v:0', '-bsf:v:0', 'noise=drop=1', '-metadata:s:v:1', 'title=Picture'], array_slice($video, (int) array_search('-map', $video, true), 8));
        self::assertSame('default+original', $video[array_search('-disposition:v:1', $video, true) + 1]);
        foreach ([$tracks, $video] as $argv) {
            self::assertSame('500', $argv[array_search('-cluster_time_limit', $argv, true) + 1]);
            self::assertSame('disabled', $argv[array_search('-avoid_negative_ts', $argv, true) + 1]);
        }
        self::assertSame([[$dir . '/part.mkv-tracks.mkv.tabularr-part', $dir . '/part.mkv-video.mkv.tabularr-part', 2, $part]], $this->merged);
        self::assertSame(['part.mkv.tabularr-part'], array_values(array_diff(scandir($dir) ?: [], ['.', '..'])));
    }

    /**
     * A subtitle line is one packet that keeps its whole length past the part's end, and mkvmerge starts
     * the next stretch only where that line ends, so each line is ended at the cut, on the part's own
     * times. A part that runs to the end of the file, and one with no subtitle track, change no line.
     */
    public function testASubtitleLineThatRunsPastTheEndOfAPartEndsAtTheCut(): void
    {
        $plan = new ExactCutPlan(['index' => 0, 'codec_name' => 'h264', 'profile' => 'High'], [], 0.5, 0.0, [new ExactCutPoint(60.2, 62.4, 55, 60.2, 0, 57.6), new ExactCutPoint(120.0, 120.0, 0, 120.0, 0, 115.2)]);
        $streams = [['index' => 0, 'codec_type' => 'video'], ['index' => 1, 'codec_type' => 'subtitle'], ['index' => 2, 'codec_type' => 'subtitle']];
        $ended = function (?int $from, ?int $to, string $extension, bool $hasLines = true) use ($plan, $streams): ?string {
            $this->ran = [];
            $part = $this->createTemporaryDirectory('exact-cutter') . '/part.' . $extension . '.tabularr-part';
            self::assertTrue($this->cutter()->writePart('/media/Show.' . $extension, $plan, $from, $to, $hasLines ? $streams : [$streams[0]], $part, $this->files())->isSuccess());
            $argv = $extension === 'mkv' ? $this->command('-tracks.mkv') : array_last($this->ran) ?? [];
            $at = array_search('-bsf:s', $argv, true);

            return $at === false ? null : $argv[$at + 1];
        };
        foreach (['mkv', 'mp4'] as $extension) {
            // The first part starts with the file, whose video starts half a second in.
            self::assertSame("setts=duration='min(DURATION\\,max(0\\,60.700000/TB-PTS))'", $ended(null, 0, $extension));
            self::assertSame("setts=duration='min(DURATION\\,max(0\\,59.800000/TB-PTS))'", $ended(0, 1, $extension));
            self::assertNull($ended(1, null, $extension));
            self::assertNull($ended(0, 1, $extension, false));
        }
    }

    /** An MP4, M4V, or MOV part is one command, because the caller's next copy reads it by its index, in the order of time. */
    public function testAnMp4PartIsWrittenByOneCommand(): void
    {
        foreach (['mp4', 'm4v', 'mov'] as $extension) {
            $this->ran = [];
            $dir = $this->createTemporaryDirectory('exact-cutter');
            $part = $dir . '/part.' . $extension . '.tabularr-part';
            self::assertTrue($this->cutter()->writePart('/media/Show.' . $extension, $this->plan(), 0, null, [['index' => 0], ['index' => 1]], $part, $this->files())->isSuccess());
            self::assertSame($part, array_last(array_last($this->ran) ?? []));
            self::assertSame([], $this->merged);
            self::assertSame([basename($part)], array_values(array_diff(scandir($dir) ?: [], ['.', '..'])));
        }
    }

    /**
     * FFmpeg reads each line of the list with its own quoting, where an apostrophe opens a quote, a
     * backslash escapes what follows, and a space at the end is dropped, so the path stands in quotes.
     */
    public function testEachPieceIsNamedSoThatFfmpegReadsItsPathAsItIs(): void
    {
        $dir = $this->createTemporaryDirectory('exact-cutter') . "/Grey's Anatomy, [100%] é";
        mkdir($dir);
        self::assertTrue($this->cutter()->writeVideo('/media/Show.mkv', $this->plan(), 0, null, $dir . '/part.mkv.tabularr-part', static function (): void {})->isSuccess());

        $lines = array_values(array_filter(explode("\n", (string) file_get_contents($dir . '/part.mkv-pieces.txt.tabularr-part'))));
        self::assertSame("'" . str_replace("'", "'\\''", $dir) . "/part.mkv-head.ts.tabularr-part'", $lines[0]);
        self::assertSame([$dir . '/part.mkv-head.ts.tabularr-part', $dir . '/part.mkv-copy.ts.tabularr-part'], array_map(self::readAsFfmpegDoes(...), $lines));
        self::assertSame('C:\\it\'s\\a ', self::readAsFfmpegDoes("'C:\\it'\\''s\\a '"), 'the reading itself');
    }

    /** One word as FFmpeg's av_get_token() reads it. */
    private static function readAsFfmpegDoes(string $line): string
    {
        $read = '';
        $kept = 0;
        for ($at = 0; $at < strlen($line); $at++) {
            if ($line[$at] === '\\' && isset($line[$at + 1])) {
                $read .= $line[++$at];
                $kept = strlen($read);
            } elseif ($line[$at] === "'") {
                $end = strpos($line, "'", $at + 1);
                $end = $end === false ? strlen($line) : $end;
                $read .= substr($line, $at + 1, $end - $at - 1);
                $kept = strlen($read);
                $at = $end;
            } else {
                $read .= $line[$at];
            }
        }

        return substr($read, 0, $kept) . rtrim(substr($read, $kept), " \n\t\r");
    }

    /** Files that go from the disk when a cut is done with them. */
    private function files(): ExactCutFiles
    {
        return new ExactCutFiles(static function (): void {}, static function (string $path): void {
            @unlink($path);
        });
    }

    private function merge(): MatroskaVideoMerge
    {
        $merge = self::createStub(MatroskaVideoMerge::class);
        $merge->method('videoTrackNumber')->willReturn(Result::successWithInt(2));
        $merge->method('merge')->willReturnCallback(function (string $tracks, string $video, int $number, string $output): Result {
            $this->merged[] = [$tracks, $video, $number, $output];
            file_put_contents($output, 'merged');

            return Result::success();
        });

        return $merge;
    }

    /**
     * A Dolby Vision file needs an FFmpeg whose libx265 writes Dolby Vision and which has the
     * dovi_rpu filter, and a profile 5 file keeps the keyframe cut whatever the FFmpeg.
     */
    public function testADolbyVisionFileNeedsAnFfmpegThatKeepsItsMetadata(): void
    {
        $ffprobe = self::createStub(FfprobeClient::class);
        $sideData = [ExactCutEncoder::DOLBY_VISION => ['dv_profile' => 8, 'dv_bl_signal_compatibility_id' => 1]];
        $ffprobe->method('videoFacts')->willReturnCallback(static function () use (&$sideData): Result {
            return Result::successWithArray(['stream' => ['codec_name' => 'hevc', 'profile' => 'Main 10'], 'sideData' => $sideData, 'formatStart' => 0.0, 'streamCount' => 2]);
        });
        $this->listing = "noise\nsetts\n concatf\n V....D libx265 H.265\n";
        self::assertSame(
            'because the FFmpeg Tabularr runs cannot keep the Dolby Vision metadata of this file in the seconds it re-encodes, which FFmpeg 7.1 can',
            $this->cutter($ffprobe)->refusal('/media/Show.mkv'),
        );

        $this->listing = "noise\nsetts\ndovi_rpu\n concatf\n V....D libx265 H.265\n  -dolbyvision       <boolean>    E..V....... Enable Dolby Vision RPU coding (default auto)\n";
        self::assertNull($this->cutter($ffprobe)->refusal('/media/Show.mkv'));

        $sideData = [ExactCutEncoder::DOLBY_VISION => ['dv_profile' => 5, 'dv_bl_signal_compatibility_id' => 0]];
        self::assertStringContainsString('Dolby Vision profile 5', (string) $this->cutter($ffprobe)->refusal('/media/Show.mkv'));
        // The split's own plan reads the side data the same way, so a profile 5 file is planned on keyframes.
        $planned = $this->cutter($ffprobe)->plan('/media/Show.mkv', [60.2]);
        self::assertTrue($planned->isSuccess());
        self::assertStringContainsString('Dolby Vision profile 5', (string) $planned->getValue()->refusal);
    }

    /** A time limit that ended the question is no FFmpeg without the filters, so the next file is asked about again and cut exactly. */
    public function testAQuestionATimeLimitEndedIsAskedAgain(): void
    {
        $ffprobe = self::createStub(FfprobeClient::class);
        $ffprobe->method('videoFacts')->willReturn(Result::successWithArray(['stream' => ['codec_name' => 'h264', 'profile' => 'High'], 'sideData' => [], 'formatStart' => 0.0, 'streamCount' => 2]));
        $cutter = $this->cutter($ffprobe);
        $this->stopped = 3;

        self::assertNull($cutter->refusal('/media/First.mkv'));
        self::assertNull($cutter->refusal('/media/Second.mkv'));
        self::assertCount(6, $this->ran, 'the second file asked again');
        self::assertNull($cutter->refusal('/media/Third.mkv'));
        self::assertCount(6, $this->ran, 'an answer is kept');
    }

    /** @return list<string> The command whose output ends in `$ending`. */
    private function command(string $ending): array
    {
        foreach ($this->ran as $argv) {
            if (str_contains((string) end($argv), $ending)) {
                return $argv;
            }
        }
        self::fail('No command wrote ' . $ending);
    }

    /**
     * What FFmpeg's showinfo prints of the first and the last frame a re-encode asked for, of 25 frames a
     * second, or of the frames `$shown` names. FFmpeg before 7 prints each time to six digits alone.
     *
     * @param list<string> $argv
     */
    private function told(array $argv): string
    {
        $frames = (int) ($argv[(int) array_search('-frames:v', $argv, true) + 1] ?? 0);
        if (preg_match('/gte\(t\\\\,(-?[\d.]+)\)/', implode(' ', $argv), $from) !== 1) {
            return '';
        }
        $first = (float) $from[1] + 0.0005;
        $lines = ['[Parsed_showinfo_3 @ 0x7f27] config in time_base: 1/90000, frame_rate: 25/1'];
        foreach ($this->shown ?? ($frames === 1 ? [$first] : [$first, $first + ($frames - 1) * 0.04]) as $index => $time) {
            $lines[] = sprintf('[Parsed_showinfo_3 @ 0x7f27] n:%4d pts:%7d pts_time:%.6G  duration:   3600 duration_time:0.04    fmt:yuv420p', $index, (int) round($time * 90000), $time);
        }

        return implode("\n", $lines) . "\nframe=   55 fps=0.0 q=-1.0 Lsize=     100KiB time=00:00:02.20";
    }

    private function cutter(?FfprobeClient $ffprobe = null): ExactCutter
    {
        $last = '';
        $told = '';
        $runner = self::createStub(CommandRunner::class);
        $runner->method('run')->willReturnCallback(function (CommandLine $command) use (&$last, &$told): Result {
            $argv = $command->argv();
            $this->ran[] = $argv;
            $told = $this->told($argv);
            if ($this->stopped > 0) {
                $this->stopped--;

                return Result::commandFailure('Not started')->withFailureReason(RunStop::TimeLimit);
            }
            $last = in_array('-show_entries', $argv, true) ? $this->firstPacket : $this->listing;
            $output = (string) end($argv);
            if (str_ends_with($output, '.tabularr-part') && !str_ends_with($output, '.txt.tabularr-part')) {
                file_put_contents($output, 'piece');
            }

            return Result::success();
        });
        $runner->method('stdout')->willReturnCallback(static function () use (&$last): string {
            return $last;
        });
        $runner->method('output')->willReturnCallback(static function () use (&$told): string {
            return $told;
        });

        return new ExactCutter($ffprobe ?? self::createStub(FfprobeClient::class), $runner, ToolPaths::offPath(), self::createStub(ResultHandler::class), FileTransferFactory::sameDevice(), $this->merge());
    }

    /**
     * An MP4 cut by a stream copy at no keyframe hides the frames from the keyframe before its first
     * picture, so the first part of an exact cut re-encodes from that picture to the next keyframe. The
     * re-encode reads the file from its first packet, because a seek to the start passes over the
     * hidden keyframe the picture is decoded from.
     */
    public function testTheFirstPartOfAFileThatHidesItsFirstFramesIsReencodedFromItsFirstPicture(): void
    {
        $planned = $this->cutter($this->hiding([[-1.28, true], [-1.24, false], [0.0, false], [0.04, false], [3.52, true]]))->plan('/media/Show.mp4', [60.2]);

        self::assertTrue($planned->isSuccess(), $planned->getMessage());
        $plan = $planned->getValue();
        self::assertNull($plan->refusal);
        self::assertNotNull($plan->opening);
        self::assertSame([0.0, 3.52, 2], [$plan->opening->frame, $plan->opening->nextKeyframe, $plan->opening->headFrames]);
        self::assertSame(3.52, $plan->openingSeconds());

        $this->firstPacket = '13.520000,';
        $dir = $this->createTemporaryDirectory('exact-cutter');
        self::assertTrue($this->cutter()->writeVideo('/media/Show.mp4', $plan, null, 0, $dir . '/part.mp4.tabularr-part', static function (): void {})->isSuccess());
        $head = $this->command('-head.ts');
        self::assertNotContains('-ss', $head);
        self::assertStringStartsWith("select='gte(t\\,-0.000500)',", $head[array_search('-vf', $head, true) + 1]);
        self::assertSame('2', $head[array_search('-frames:v', $head, true) + 1]);
        self::assertContains('setts=pts=PTS-STARTPTS+10.000000/TB:dts=DTS-STARTPTS+10.000000/TB', $head);
        // The copy starts on the first keyframe shown, so no hidden frame is in the part.
        self::assertContains("noise=drop='lt(pts*tb\\,3.519500)+gte(pts*tb\\,60.199500)',setts=pts=PTS+10/TB:dts=DTS+10/TB", $this->command('-copy.ts'));
    }

    /** A first picture that is a keyframe needs no re-encode, and one with no keyframe in reach keeps the cuts a copy makes. */
    public function testAFirstPictureOnAKeyframeIsCopiedAndOneWithNoKeyframeInReachIsNotCutExactly(): void
    {
        $onKeyframe = $this->cutter($this->hiding([[-1.28, true], [-1.24, false], [0.0, true], [0.04, false]]))->plan('/media/Show.mp4', [60.2]);
        self::assertTrue($onKeyframe->isSuccess(), $onKeyframe->getMessage());
        self::assertNull($onKeyframe->getValue()->refusal);
        self::assertNull($onKeyframe->getValue()->opening);

        $far = $this->cutter($this->hiding([[-1.28, true], [0.0, false], [0.04, false]]))->plan('/media/Show.mp4', [60.2]);
        self::assertTrue($far->isSuccess(), $far->getMessage());
        self::assertSame('because no keyframe lies within the first 15 seconds of the file', $far->getValue()->refusal);
    }

    /** The plan keeps the byte each part starts at, from the same packets the cut was worked out from. */
    public function testThePlanKeepsTheByteOfEachCut(): void
    {
        $ffprobe = $this->hiding([]);

        self::assertSame([4000], $this->cutter($ffprobe)->plan('/media/Show.mkv', [60.2])->getValue()->places);
    }

    /**
     * An H.264 file with a cut at 60.2 seconds, whose edit list hides frames when `$first` names the
     * packets read from its first one, unless `$hides` says it hides none.
     *
     * @param list<array{float, bool}> $first
     */
    private function hiding(array $first, ?bool $hides = null): FfprobeClient
    {
        $ffprobe = self::createStub(FfprobeClient::class);
        $ffprobe->method('videoFacts')->willReturn(Result::successWithArray(['stream' => ['codec_name' => 'h264', 'profile' => 'High', 'pix_fmt' => 'yuv420p'], 'sideData' => [], 'formatStart' => 0.0, 'streamCount' => 2]));
        $ffprobe->method('hidesFirstFrames')->willReturn(Result::successWithBool($hides ?? $first !== []));
        $ffprobe->method('videoPackets')->willReturnCallback(static fn(string $path, ?float $from): Result => Result::successWithArray([
            'start' => 0.0,
            'fileStart' => 0.0,
            'frame' => 0.04,
            'packets' => $from === null ? $first : [[57.6, true], [60.2, false], [62.4, true], [75.0, false]],
            'places' => $from === null ? array_fill(0, count($first), null) : [[1000, 800], [4000, 100], [5000, 900], [9000, 10]],
        ]));

        return $ffprobe;
    }

    /**
     * FFmpeg's seek lands on the keyframe after the time it is given in an MPEG transport stream, so a
     * re-encode of other frames than those between the cut and the keyframe fails, and the split cuts on
     * keyframes in its place. A re-encode of too few frames, of one that reaches past the keyframe, and
     * one whose frames FFmpeg did not name fail alike.
     */
    public function testAReencodeOfOtherFramesThanTheOnesAskedForFails(): void
    {
        $write = fn(): Result => $this->cutter()->writeVideo('/media/Show.ts', $this->plan(), 0, null, $this->createTemporaryDirectory('exact-cutter') . '/part.ts.tabularr-part', static function (): void {});
        foreach ([[60.221, 62.381], [60.2245, 62.3845]] as $shown) {
            $this->shown = $shown;
            $written = $write();
            self::assertTrue($written->isSuccess(), $written->getMessage());
        }
        foreach ([[62.421, 64.581], [60.261, 62.381], [60.221], [60.221, 62.421], []] as $shown) {
            $this->shown = $shown;
            self::assertTrue($write()->isFailure(), 'frames ' . json_encode($shown));
        }
        $this->shown = [62.421, 64.581];
        self::assertSame('Could not re-encode the video from the cut to the next keyframe: FFmpeg re-encoded frames from 62.400 to 64.560 seconds in place of the 55 frames from 60.200 to 62.400 seconds', $write()->getMessage());
    }

    /** The few frames before a cut are sought to before the keyframe they are decoded from too, and checked alike. */
    public function testTheFramesBeforeACutAreSoughtBeforeTheirKeyframeInAFileThatStartsHoursIn(): void
    {
        $plan = new ExactCutPlan(['index' => 0, 'codec_name' => 'h264', 'profile' => 'High'], [], 10801.421, 10801.4, [new ExactCutPoint(25.32, 26.0, 17, 25.28, 1, 24.0)]);
        $write = fn(): Result => $this->cutter()->writeVideo('/media/Show.ts', $plan, null, 0, $this->createTemporaryDirectory('exact-cutter') . '/part.ts.tabularr-part', static function (): void {});

        $written = $write();
        self::assertTrue($written->isSuccess(), $written->getMessage());
        $tail = $this->command('-tail.ts');
        self::assertSame(['-ss', '23.021000', '-i'], array_slice($tail, (int) array_search('-ss', $tail, true), 3));
        $this->shown = [10827.421];
        self::assertTrue($write()->isFailure());
    }

    /** A cut whose frames are decoded from the file's first keyframe is read from the file's first packet, because a seek to the start can pass over it. */
    public function testAReencodeFromTheFirstKeyframeReadsTheFileFromItsStart(): void
    {
        $this->firstPacket = '12.000000,';
        $plan = new ExactCutPlan(['index' => 0, 'codec_name' => 'h264', 'profile' => 'High'], [], 0.0, 0.0, [new ExactCutPoint(1.32, 2.0, 17, 1.32, 0, 0.0)]);
        $dir = $this->createTemporaryDirectory('exact-cutter');
        self::assertTrue($this->cutter()->writeVideo('/media/Show.ts', $plan, 0, null, $dir . '/part.ts.tabularr-part', static function (): void {})->isSuccess());

        self::assertNotContains('-ss', $this->command('-head.ts'));
    }

    /** A cut within 15 seconds of the start is planned from the file's first packet, because a seek to the start of a transport stream passes over its first keyframe. */
    public function testACutNearTheStartIsPlannedFromTheFilesFirstPacket(): void
    {
        $first = [[0.0, true], [0.04, false], [1.32, false], [1.36, false], [2.0, true], [17.0, false]];
        $plan = $this->cutter($this->hiding($first, false))->plan('/media/Show.ts', [1.3, 60.2]);

        self::assertTrue($plan->isSuccess(), $plan->getMessage());
        self::assertNull($plan->getValue()->refusal);
        self::assertSame([1.32, 60.2], array_map(static fn(ExactCutPoint $point): float => $point->frame, $plan->getValue()->points));
        self::assertSame(0.0, $plan->getValue()->points[0]->keyframeBefore);
    }
}
