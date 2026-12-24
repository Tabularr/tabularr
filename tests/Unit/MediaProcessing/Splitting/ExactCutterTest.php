<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Splitting;

use App\Core\Models\Result;
use App\Core\Models\RunStop;
use App\Core\Process\CommandLine;
use App\Core\Process\CommandRunner;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Pipeline\Processors\FfprobeClient;
use App\MediaProcessing\Splitting\ExactCutEncoder;
use App\MediaProcessing\Splitting\ExactCutFiles;
use App\MediaProcessing\Splitting\ExactCutPlan;
use App\MediaProcessing\Splitting\ExactCutPoint;
use App\MediaProcessing\Splitting\ExactCutter;
use App\MediaProcessing\Splitting\MatroskaVideoMerge;
use App\MediaProcessing\Splitting\SubtitleLinesAtCuts;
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

    /** @var list<array{time: int, bytes: string}> The clusters the last merge was given besides. */
    private array $besides = [];

    /** @var list<array{time: int, bytes: string}> The clusters of the lines at a part's cuts. */
    private array $clusters = [['time' => 0, 'bytes' => 'the line']];

    /** @var list<array{list<array{number: int, codec: string, from: float|null}>, float, float|null}> What the lines at the cuts were read for. */
    private array $linesRead = [];

    /** @var array<int, array{was: string, becomes: string}> The VobSub pictures shown at the cut an MP4 part starts at. */
    private array $pictures = [];

    /** @var list<array{int, string, string}> Where a picture was changed in a part. */
    private array $replaced = [];

    /**
     * What FFprobe reads at the start of the part that was written, or null for the frames the cut
     * re-encoded and the keyframe after them.
     *
     * @var list<array{float, bool}>|null
     */
    private ?array $partStarts = null;

    /**
     * What is read at the end of the part that was written, in its own times: the pictures, the packets of each
     * sound track, and the subtitle lines, or null for a part that is not asked about.
     *
     * @var array{video: list<float>, audio: list<list<float>>, lines: list<array{float, float|null}>}|null
     */
    private ?array $partEnds = null;

    /** @var list<array{int, float, bool}> What FFprobe reads of the source near the end of a part: the track, the time, and whether it is a keyframe. */
    private array $sourceEnds = [];

    /** @var list<array{string, float, float|null}> Where FFprobe was asked for the end of a part or of the source. */
    private array $endsAsked = [];

    /** Whether the last merge left the settings of the video to its frames. */
    private ?bool $fromTheFrames = null;

    /** What FFprobe prints of the place of a part's first subtitle picture. */
    private string $placeOfThePicture = 'N/A,';

    /** How many packets near a cut name no time to show their frame at. */
    private int $untimed = 0;

    /** How many commands a time limit ends before they start. */
    private int $stopped = 0;

    /** The time FFprobe reads of the first packet of the copied piece, the keyframe at 62.4 seconds from the start of the video, 10 seconds later. */
    private string $firstPacket = '72.400000,';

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
        // Packets shown before the keyframe at 62.4 are left out, in the file's own times, 0.021 later, and
        // the piece counts from ten seconds before the start of the video.
        self::assertContains("noise=drop='lt(pts*tb\\,62.419000)',setts=pts=PTS+9.979000/TB:dts=DTS+9.979000/TB", $copy);
        $head = $this->command('-head.ts');
        // The keyframe before the cut is shown at 57.621, and the seek goes a second before it.
        self::assertSame(['-ss', '56.621000', '-i'], array_slice($head, (int) array_search('-ss', $head, true), 3));
        self::assertNotContains('-seek_timestamp', $head);
        self::assertContains("select='gte(t\\,60.219000)',split[kept][told];[told]select='eq(n\\,0)+eq(n\\,54)',showinfo,nullsink;[kept]null", $head);
        self::assertSame('55', $head[array_search('-frames:v', $head, true) + 1]);
        // The copied keyframe is read at 72.4, its own time in the video 10 seconds later, so the head starts 2.2 seconds before it.
        self::assertContains('setts=pts=PTS-STARTPTS+70.200000/TB:dts=DTS-STARTPTS+70.200000/TB', $head);
        self::assertContains('1/90000', $head);
        $pieces = (string) file_get_contents($dir . '/part.mp4-pieces.txt.tabularr-part');
        self::assertSame(["'" . $dir . "/part.mp4-head.ts.tabularr-part'", "'" . $dir . "/part.mp4-copy.ts.tabularr-part'"], array_values(array_filter(explode("\n", $pieces))));
    }

    /** A file that starts at 0.08 seconds is sought that much less far, because FFmpeg counts a seek and the frames it drops from the file's own start. */
    public function testTheReencodeOfAFileThatStartsAfterZeroIsSoughtFromItsStart(): void
    {
        $this->firstPacket = '62.800000,';
        $plan = new ExactCutPlan(['index' => 0, 'codec_name' => 'h264', 'profile' => 'High'], [], 0.08, 0.08, [new ExactCutPoint(50.72, 52.8, 52, 50.6, 3, 48.0)]);
        $dir = $this->createTemporaryDirectory('exact-cutter');
        self::assertTrue($this->cutter()->writeVideo('/media/joined.mkv', $plan, 0, null, $dir . '/part.mkv.tabularr-part', static function (): void {})->isSuccess());

        $head = $this->command('-head.ts');
        self::assertSame(['-ss', '47.000000', '-i'], array_slice($head, (int) array_search('-ss', $head, true), 3));
        self::assertStringStartsWith("select='gte(t\\,50.798000)',", $head[array_search('-vf', $head, true) + 1]);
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
        $this->firstPacket = '72.379000,';
        $dir = $this->createTemporaryDirectory('exact-cutter');
        self::assertTrue($this->cutter()->writeVideo('/media/Show.mp4', $this->plan(), 0, null, $dir . '/part.mp4.tabularr-part', static function (): void {})->isSuccess());

        self::assertContains('setts=pts=PTS-STARTPTS+70.179000/TB:dts=DTS-STARTPTS+70.179000/TB', $this->command('-head.ts'));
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
        self::assertSame(['-copypriorss', '0', '-copypriorss:v:0', '1', '-tag:v', 'hev1', '-copypriorss:s', '1', '-bsf:s', "noise=drop='lt(pts\\,0)*lte(pts+duration\\,0)',setts=pts='max(0\\,PTS)':dts='max(0\\,PTS)':duration='max(0\\,min(PTS+DURATION\\,59.760000/TB)-max(0\\,PTS))'", '-t', '59.760000', '-avoid_negative_ts', 'make_zero', '/tmp/part.mp4'], array_slice($argv, -15));
        self::assertSame(1, count(array_keys($argv, '-t', true)));
    }

    public function testAnFfmpegWithoutTheFiltersOrTheEncoderKeepsTheCutACopyMakes(): void
    {
        $ffprobe = self::createStub(FfprobeClient::class);
        $ffprobe->method('videoFacts')->willReturn(Result::successWithArray(['stream' => ['codec_name' => 'hevc', 'profile' => 'Main'], 'sideData' => [], 'formatStart' => 0.0, 'formatEnd' => null, 'streamCount' => 2, 'format' => 'matroska,webm']));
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
            // A later part of an MP4 starts a line shown at its cut there too.
            $atTheCut = "noise=drop='lt(pts\\,0)*lte(pts+duration\\,0)',setts=pts='max(0\\,PTS)':dts='max(0\\,PTS)':duration='max(0\\,%s-max(0\\,PTS))'";
            self::assertSame($extension === 'mkv' ? "setts=duration='min(DURATION\\,max(0\\,59.800000/TB-PTS))'" : sprintf($atTheCut, 'min(PTS+DURATION\\,59.800000/TB)'), $ended(0, 1, $extension));
            self::assertSame($extension === 'mkv' ? null : sprintf($atTheCut, 'PTS+DURATION'), $ended(1, null, $extension));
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

    /**
     * FFmpeg compares a frame's own time, which a rate such as 23.976 puts between two thousandths, with a
     * time worked out from the thousandth nearest it. Whichever frame is cut at, the copy keeps the
     * keyframe it starts on and nothing before it, ends before the frame it ends at, and the re-encode
     * starts on the frame at the cut.
     */
    public function testEveryFrameOfEveryRateIsToldFromTheOneBeforeIt(): void
    {
        $dir = $this->createTemporaryDirectory('exact-cutter');
        foreach ([[1001, 24000, 0.0], [1001, 30000, 1.466667], [1001, 60000, 1.466667], [3753.75, 90000, 1.466667], [1, 240, 0.0]] as [$length, $ticks, $starts]) {
            $first = (int) round($starts * $ticks);
            $start = (float) sprintf('%.6F', $first * (1 / $ticks));
            // The frame's time as FFmpeg works it out, and as FfprobeClient::videoPackets() gives it.
            $own = static fn(int $frame): float => ($first + (int) round($frame * $length)) * (1 / $ticks);
            $read = static fn(int $frame): float => round((float) sprintf('%.6F', $own($frame)) - $start, 3);
            // Only a frame about half a thousandth from the time read of it can be mistaken.
            $between = array_filter(range(1500, 1560), static fn(int $frame): bool => abs($read($frame) + $start - $own($frame)) > 0.00048);
            $frame = array_first($between) ?? 1500;
            $this->ran = [];
            $this->shown = [$own($frame - 2), $own($frame - 1)];
            $end = $frame + 700;
            $plan = new ExactCutPlan(['index' => 0, 'codec_name' => 'h264', 'profile' => 'High'], [], $start, $start, [
                new ExactCutPoint($read($frame - 2), $read($frame), 2, $read($frame - 2), 0, 0.0),
                new ExactCutPoint($read($end), $read($end), 0, $read($end), 0, $read($frame)),
            ]);
            @unlink($dir . '/part.mp4-pieces.txt.tabularr-part');
            self::assertTrue($this->cutter()->writeVideo('/media/Show.mp4', $plan, 0, 1, $dir . '/part.mp4.tabularr-part', static function (): void {})->isSuccess());
            preg_match('/lt\(pts\*tb\\\\,([\d.]+)\)\+gte\(pts\*tb\\\\,([\d.]+)\)/', implode(' ', $this->command('-copy.ts')), $drops);
            preg_match('/gte\(t\\\\,([\d.]+)\)/', implode(' ', $this->command('-head.ts')), $selected);
            [$startsAt, $endsAt, $encodesFrom] = [(float) ($drops[1] ?? INF), (float) ($drops[2] ?? INF), (float) ($selected[1] ?? INF)];
            $at = sprintf('frame %d of %s/%s from %s', $frame, $length, $ticks, $starts);
            self::assertGreaterThanOrEqual($startsAt, $own($frame), $at . ' starts the copy');
            self::assertLessThan($startsAt, $own($frame - 1), $at . ': the one before it is left out');
            self::assertGreaterThanOrEqual($endsAt, $own($end), $at . ': the frame at the end is left out');
            self::assertLessThan($endsAt, $own($end - 1), $at . ': the one before the end is kept');
            self::assertGreaterThanOrEqual($encodesFrom, $own($frame - 2), $at . ': the re-encode starts at the cut');
            self::assertLessThan($encodesFrom, $own($frame - 3), $at . ': and not before it');
        }
    }

    /**
     * The clock of a transport stream has no time below zero and starts again after 26.5 hours, and a
     * recording can start anywhere on it, so the pieces count from the start of the video whatever times
     * the file has, and the first part of a file that starts below zero is moved to start at zero.
     */
    public function testThePiecesCountFromTheStartOfTheVideoWhateverTimesTheFileHas(): void
    {
        $streams = [['index' => 0, 'codec_type' => 'video'], ['index' => 1, 'codec_type' => 'audio']];
        foreach ([[95363.421, 95363.4, 95363.421], [-42.29, -42.31, 0.02], [0.521, 0.0, 0.521]] as [$start, $fileStart, $videoInPart]) {
            $plan = new ExactCutPlan(['index' => 0, 'codec_name' => 'h264', 'profile' => 'High'], [], $start, $fileStart, [new ExactCutPoint(60.2, 62.4, 55, 60.2, 0, 57.6)]);
            $this->ran = [];
            $dir = $this->createTemporaryDirectory('exact-cutter');
            self::assertTrue($this->cutter()->writePart('/media/Show.ts', $plan, 0, null, $streams, $dir . '/part.ts.tabularr-part', $this->files())->isSuccess());
            self::assertStringContainsString(sprintf('setts=pts=PTS%1$+.6F/TB:dts=DTS%1$+.6F/TB', 10 - $start), implode(' ', $this->command('-copy.ts')));
            self::assertContains('setts=pts=PTS-STARTPTS+70.200000/TB:dts=DTS-STARTPTS+70.200000/TB', $this->command('-head.ts'));
            // The frame at the cut stands at 70.2 seconds in the pieces and at zero in the part, and so do the tracks from there on.
            self::assertSame('-70.200000', $this->offsetOf($this->command('-video.mkv')));
            self::assertSame(sprintf('%.6F', -(60.2 + $start)), $this->offsetOf($this->command('-tracks.mkv')));

            $this->ran = [];
            self::assertTrue($this->cutter()->writePart('/media/Show.ts', $plan, null, 0, $streams, $dir . '/part.ts.tabularr-part', $this->files())->isSuccess());
            $tracks = $this->command('-tracks.mkv');
            self::assertSame($fileStart < 0.0 ? '42.310000' : null, $this->offsetOf($tracks), 'only a file that starts below zero is moved');
            self::assertSame(sprintf('%.6F', $videoInPart - 10), $this->offsetOf($this->command('-video.mkv')));
            self::assertSame(sprintf('%.6F', 60.2 + $videoInPart), $tracks[array_search('-t', $tracks, true) + 1]);
        }
    }

    /**
     * No frame of a part between two keyframes, or between two cuts after the last one, can be copied, so it is
     * re-encoded whole, from its first frame to the one before the next cut, and nothing of it is copied.
     * The file was cut on keyframes for one such part before.
     */
    public function testAPartThatHoldsNoKeyframeIsReencodedWhole(): void
    {
        $between = [new ExactCutPoint(60.2, 62.4, 55, 60.2, 0, 57.6), new ExactCutPoint(61.2, 62.4, 30, 61.16, 1, 57.6)];
        $afterTheLast = [new ExactCutPoint(112.0, 120.04, 201, 112.0, 0, 110.0, true), new ExactCutPoint(113.0, 120.04, 176, 112.96, 1, 110.0, true)];
        foreach ([[$between, '60.198000', '59.200000'], [$afterTheLast, '111.998000', '109.000000']] as [$points, $from, $sought]) {
            $this->ran = [];
            $plan = new ExactCutPlan(['index' => 0, 'codec_name' => 'h264', 'profile' => 'High'], [], 0.0, 0.0, $points);
            $result = $this->cutter()->writeVideo('/media/Show.mkv', $plan, 0, 1, $this->createTemporaryDirectory('exact-cutter') . '/part.mkv.tabularr-part', static function (): void {});

            self::assertTrue($result->isSuccess(), $result->getMessage());
            self::assertCount(1, $this->ran, 'nothing is copied, and the frames before the cut are not encoded twice');
            $head = $this->command('-head.ts');
            self::assertSame('25', $head[array_search('-frames:v', $head, true) + 1]);
            self::assertStringContainsString("gte(t\\," . $from . ')', implode(' ', $head));
            self::assertSame($from === '60.198000' ? '56.600000' : $sought, $head[array_search('-ss', $head, true) + 1]);
            // The 25 frames, with no keyframe after them, are the whole part.
            $this->partStarts = array_map(static fn(int $frame): array => [round($frame * 0.04, 3), $frame === 0], range(0, 24));
            $part = $this->createTemporaryDirectory('exact-cutter') . '/part.mkv.tabularr-part';
            self::assertTrue($this->cutter()->writePart('/media/Show.mkv', $plan, 0, 1, [['index' => 0, 'codec_type' => 'video']], $part, $this->files())->isSuccess());
            array_pop($this->partStarts);
            self::assertFalse($this->cutter()->writePart('/media/Show.mkv', $plan, 0, 1, [['index' => 0, 'codec_type' => 'video']], $part, $this->files())->isSuccess(), 'a frame short');
        }
    }

    /** FFprobe gives a video of a frame or two the start of the file, which is that of its sound, so the start of a part is told from its first picture. */
    public function testAPartOfThreeFramesStartsOnItsFirstPicture(): void
    {
        $plan = new ExactCutPlan(['index' => 0, 'codec_name' => 'h264', 'profile' => 'High'], [], 0.0, 0.0, [new ExactCutPoint(129.88, 130.0, 3, 129.88, 0, 128.0, true)]);
        $this->partStarts = [[-0.019, true], [0.021, false], [0.061, false]];

        $result = $this->cutter()->writePart('/media/Show.mkv', $plan, 0, null, [['index' => 0, 'codec_type' => 'video']], $this->createTemporaryDirectory('exact-cutter') . '/part.mkv.tabularr-part', $this->files());

        self::assertTrue($result->isSuccess(), $result->getMessage());
    }

    /**
     * FFmpeg ends with no error when it leaves a packet out, so the end of a part is read before it is kept: the
     * frames of the last second before its cut, the re-encoded one among them, and the last packet of each sound
     * track. The part starts at 60.2 seconds of the video, whose file starts 0.5 seconds earlier.
     */
    public function testAPartThatLacksItsLastFramesOrItsLastSoundFails(): void
    {
        $lastFrames = array_map(static fn(int $frame): float => round(119.0 + $frame * 0.04, 3), range(0, 24));
        $plan = new ExactCutPlan(['index' => 0, 'codec_name' => 'h264', 'profile' => 'High'], [], 0.5, 0.0, [
            new ExactCutPoint(60.2, 60.2, 0, 60.2, 0, 57.6),
            new ExactCutPoint(120.0, 120.0, 0, 119.96, 1, 115.2, frameBefore: 119.96, lastFrames: $lastFrames),
        ]);
        $this->partStarts = [[0.0, true], [0.04, false]];
        $this->firstPacket = '70.200000,';
        $pictures = array_map(static fn(float $time): float => round($time - 60.2, 3), $lastFrames);
        // The source's sound goes on past the cut at 120.5 in the file, and one packet starts a thousandth before it.
        $this->sourceEnds = [[0, 120.46, false], [1, 120.436, true], [1, 120.468, true], [1, 120.499, true], [0, 120.5, true], [1, 120.532, true]];
        $sound = [[59.736, 59.768]];
        $cases = [
            'whole' => [['video' => $pictures, 'audio' => $sound, 'lines' => []], null],
            'with frames of the second before too' => [['video' => [58.76, ...$pictures], 'audio' => [[59.736, 59.768, 59.799]], 'lines' => []], null],
            'without its last frame' => [['video' => array_slice($pictures, 0, -1), 'audio' => $sound, 'lines' => []], 'holds 24 frames in place of the 25 of its last second'],
            'without a frame in between' => [['video' => [...array_slice($pictures, 0, 5), ...array_slice($pictures, 6)], 'audio' => $sound, 'lines' => []], 'holds 24 frames in place of the 25'],
            'with a frame past the cut' => [['video' => [...$pictures, 59.8], 'audio' => $sound, 'lines' => []], 'holds 26 frames in place of the 25'],
            'without its last frames at all' => [['video' => [50.0], 'audio' => $sound, 'lines' => []], 'holds 0 frames in place of the 25'],
            'with a frame at another time' => [['video' => [...array_slice($pictures, 0, -1), 59.77], 'audio' => $sound, 'lines' => []], 'holds 25 frames in place of the 25'],
            'without its last sound' => [['video' => $pictures, 'audio' => [[59.736]], 'lines' => []], 'The sound of audio track 1 in the part that starts at 60.200 seconds ends at 119.936 seconds, in place of 119.968 seconds'],
            'without sound' => [['video' => $pictures, 'audio' => [[]], 'lines' => []], 'ends before its last seconds, in place of 119.968'],
            'with the sound of the next part' => [['video' => $pictures, 'audio' => [[59.768, 59.832]], 'lines' => []], 'ends at 120.032 seconds'],
        ];
        $streams = [['index' => 0, 'codec_type' => 'video'], ['index' => 1, 'codec_type' => 'audio']];
        foreach (['mkv', 'mp4'] as $extension) {
            foreach ($cases as $case => [$ends, $expected]) {
                $this->partEnds = $ends;
                $this->endsAsked = [];
                $part = $this->createTemporaryDirectory('exact-cutter') . '/part.' . $extension . '.tabularr-part';
                $result = $this->cutter()->writePart('/media/Show.' . $extension, $plan, 0, 1, $streams, $part, $this->files());

                self::assertSame($expected === null, $result->isSuccess(), $extension . ' ' . $case . ': ' . $result->getMessage());
                self::assertStringContainsString($expected ?? '', $result->getMessage());
                self::assertSame($extension === 'mkv' ? null : [basename($part), 55.8, null], $extension === 'mkv' ? null : $this->firstEndAsked(), 'an MP4 is read by its index, from four seconds before its end');
                if ($expected === null) {
                    self::assertSame(['Show.' . $extension, 118.5, 123.5], array_last($this->endsAsked), 'the source is read near the cut alone');
                }
            }
        }
    }

    /** @return array{string, float, float|null}|null */
    private function firstEndAsked(): ?array
    {
        return $this->endsAsked[0] ?? null;
    }

    /** The last part shows as late a picture as the file does, and its sound reaches as far. */
    public function testTheLastPartReachesTheEndOfTheFile(): void
    {
        $plan = new ExactCutPlan(['index' => 0, 'codec_name' => 'h264', 'profile' => 'High'], [], 0.0, 0.0, [new ExactCutPoint(60.0, 60.0, 0, 60.0, 0, 57.6)], formatEnd: 130.0);
        $this->partStarts = [[0.0, true], [0.04, false]];
        $this->firstPacket = '70.000000,';
        $this->sourceEnds = [[0, 129.92, false], [1, 129.95, true], [0, 129.96, false], [1, 129.98, true]];
        $streams = [['index' => 0, 'codec_type' => 'video'], ['index' => 1, 'codec_type' => 'audio']];
        $tried = [];
        foreach ([[[69.96, 69.92], [69.98]], [[69.92], [69.98]], [[69.96], [69.9]]] as [$pictures, $sound]) {
            $this->partEnds = ['video' => $pictures, 'audio' => [$sound], 'lines' => []];
            $result = $this->cutter()->writePart('/media/Show.ts', $plan, 0, null, $streams, $this->createTemporaryDirectory('exact-cutter') . '/part.ts.tabularr-part', $this->files());
            $tried[] = $result->isSuccess() ? 'kept' : $result->getMessage();
        }

        self::assertSame(['kept', 'The part that starts at 60.000 seconds ends before the last picture of the file, at 129.960 seconds', 'The sound of audio track 1 in the part that starts at 60.000 seconds ends at 129.900 seconds, in place of 129.980 seconds'], $tried);
        self::assertSame(['Show.ts', 128.0, null], array_last($this->endsAsked));
    }

    /** What is written at the end of a part for its subtitles is read with it: no line runs past the cut, and the packet that clears a picture is there. */
    public function testTheSubtitlesAtTheEndOfAPartAreReadToo(): void
    {
        $plan = new ExactCutPlan(['index' => 0, 'codec_name' => 'h264', 'profile' => 'High'], [], 0.0, 0.0, [new ExactCutPoint(60.0, 60.0, 0, 60.0, 0, 57.6), new ExactCutPoint(120.0, 120.0, 0, 120.0, 0, 115.2)]);
        $this->partStarts = [[0.0, true], [0.04, false]];
        $this->clusters = [['time' => 60000, 'bytes' => 'the empty picture']];
        $streams = [['index' => 0, 'codec_type' => 'video'], ['index' => 1, 'codec_type' => 'subtitle', 'codec_name' => 'hdmv_pgs_subtitle']];
        $tried = [];
        foreach ([[[58.0, 2.0], [60.0, null]], [[58.0, 2.5], [60.0, null]], [[58.0, 2.0]]] as $lines) {
            $this->partEnds = ['video' => [], 'audio' => [], 'lines' => $lines];
            $tried[] = $this->cutter()->writePart('/media/Show.mkv', $plan, 0, 1, $streams, $this->createTemporaryDirectory('exact-cutter') . '/part.mkv.tabularr-part', $this->files())->getMessage();
        }

        self::assertSame(['', 'A subtitle line of the part that starts at 60.000 seconds runs past its end', 'The part that starts at 60.000 seconds lacks the packet that clears a subtitle picture at its end'], $tried);
    }

    /**
     * FFmpeg can leave the first frame of a part out, and every frame up to the next keyframe with it,
     * and end with no error, so a part that does not start with the frames the cut re-encoded and the
     * keyframe after them fails, and the caller cuts the file on keyframes.
     */
    public function testAPartThatLacksTheFramesAfterItsCutFails(): void
    {
        $streams = [['index' => 0, 'codec_type' => 'video'], ['index' => 1, 'codec_type' => 'audio']];
        $whole = [[0.0, true], ...array_map(static fn(int $frame): array => [round($frame * 0.04, 3), false], range(1, 54)), [2.2, true], [2.24, false]];
        $cases = [
            'whole' => [$whole, null],
            'without the frames to the next keyframe' => [[[0.0, true], [0.04, false], [0.08, false]], 'holds no such keyframe and 3 frames before its next keyframe in place of 55'],
            'without that keyframe' => [[...array_slice($whole, 0, 55), [2.24, false]], 'holds no such keyframe and 55 frames'],
            'without one of the frames' => [[$whole[0], ...array_slice($whole, 2)], 'holds 54 frames before its next keyframe in place of 55'],
            'without a keyframe at its start' => [[[0.0, false], ...array_slice($whole, 1)], 'holds 55 frames'],
        ];
        foreach (['mkv' => $cases, 'mp4' => array_slice($cases, 0, 2)] as $extension => $tried) {
            foreach ($tried as $case => [$packets, $expected]) {
                $this->partStarts = $packets;
                $part = $this->createTemporaryDirectory('exact-cutter') . '/part.' . $extension . '.tabularr-part';
                $result = $this->cutter()->writePart('/media/Show.' . $extension, $this->plan(), 0, null, $streams, $part, $this->files());

                self::assertSame($expected === null, $result->isSuccess(), $extension . ' ' . $case);
                self::assertStringContainsString($expected ?? '', $result->getMessage());
            }
        }
    }

    /**
     * A frame of 23.976 a second stands between two thousandths, so a part can start a little before
     * the time of its cut, and all its tracks are then moved back by that little less, because a file
     * gives a frame below zero no time.
     */
    public function testAPartStartsOnItsFirstFrameWhereThatStandsBeforeTheTimeOfItsCut(): void
    {
        $streams = [['index' => 0, 'codec_type' => 'video'], ['index' => 1, 'codec_type' => 'audio']];
        $plan = new ExactCutPlan(['index' => 0, 'codec_name' => 'h264', 'profile' => 'High'], [], 1.0, 1.0, [new ExactCutPoint(60.2, 62.4, 55, 60.2, 0, 57.6), new ExactCutPoint(120.0, 120.0, 0, 120.0, 0, 115.2)]);
        foreach (['72.399600,' => '0.000400', '72.400300,' => null] as $shown => $early) {
            $this->firstPacket = $shown;
            $this->ran = [];
            $dir = $this->createTemporaryDirectory('exact-cutter');
            self::assertTrue($this->cutter()->writePart('/media/Show.ts', $plan, 0, 1, $streams, $dir . '/part.ts.tabularr-part', $this->files())->isSuccess());
            $tracks = $this->command('-tracks.mkv');

            self::assertSame($early === null ? '-61.200000' : '-61.199600', $this->offsetOf($tracks));
            self::assertSame($early === null ? '61.200000' : '61.199600', $tracks[array_search('-ss', $tracks, true) + 1]);
            self::assertSame($early === null ? '59.800000' : '59.800400', $tracks[array_search('-t', $tracks, true) + 1]);
            self::assertSame($early === null ? '-70.200000' : '-70.199600', $this->offsetOf($this->command('-video.mkv')));
        }
    }

    /** FFprobe as it reads the start of a part that was written, from the last re-encode and how far it is asked to read. */
    private function readsTheStartOfAPart(): FfprobeClient
    {
        $ffprobe = self::createStub(FfprobeClient::class);
        $ffprobe->method('videoPackets')->willReturnCallback(function (string $path, ?float $from, float $to): Result {
            $head = $to - 1.0;
            $encoded = array_find($this->ran, static fn(array $argv): bool => str_contains((string) end($argv), '-head.ts'));
            $frames = $encoded === null ? 0 : (int) $encoded[array_search('-frames:v', $encoded, true) + 1];
            $packets = array_map(static fn(int $frame): array => [round($frame * $head / max(1, $frames), 3), $frame === 0], $frames === 0 ? [] : range(0, $frames - 1));

            return Result::successWithArray(['start' => 0.0, 'fileStart' => 0.0, 'frame' => 0.04, 'packets' => $this->partStarts ?? [...$packets, [round($head, 3), true]], 'places' => [], 'untimed' => 0]);
        });

        // An MP4 part's video starts where its first picture stands.
        $ffprobe->method('videoTiming')->willReturn(Result::successWithArray(['start' => 0.0, 'fileStart' => 0.0, 'frame' => 0.04]));
        $ffprobe->method('pictureAndSoundPackets')->willReturnCallback(function (string $path, float $from, ?float $to = null): Result {
            $this->endsAsked[] = [basename($path), round($from, 3), $to === null ? null : round($to, 3)];
            $packets = $this->sourceEnds;
            if (str_ends_with($path, '.tabularr-part')) {
                $packets = array_map(static fn(float $time): array => [0, $time, false], $this->partEnds['video'] ?? []);
                foreach ($this->partEnds['audio'] ?? [] as $track => $times) {
                    $packets = [...$packets, ...array_map(static fn(float $time): array => [$track + 1, $time, true], $times)];
                }
            }

            return Result::successWithArray(['video' => 0, 'audio' => [1], 'packets' => $packets]);
        });

        return $ffprobe;
    }

    /** @param list<string> $argv */
    private function offsetOf(array $argv): ?string
    {
        $at = array_search('-itsoffset', $argv, true);

        return $at === false ? null : $argv[$at + 1];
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
        $merge->method('subtitleTrackNumbers')->willReturn(Result::successWithArray([3, 4]));
        $merge->method('merge')->willReturnCallback(function (string $tracks, string $video, int $number, string $output, bool $setsFromTheFrames, array $besides = []): Result {
            /** @var list<array{time: int, bytes: string}> $besides */
            $this->besides = $besides;
            $this->fromTheFrames = $setsFromTheFrames;
            $this->merged[] = [$tracks, $video, $number, $output];
            file_put_contents($output, 'merged');

            return Result::successWithInt(4711);
        });
        $merge->method('packetsFrom')->willReturnCallback(function (string $path, int $at): Result {
            self::assertSame(4711, $at, 'the place the merge gave');

            return Result::successWithArray($this->partEnds ?? ['video' => [], 'audio' => [], 'lines' => []]);
        });

        return $merge;
    }

    private function lines(): SubtitleLinesAtCuts
    {
        $lines = self::createStub(SubtitleLinesAtCuts::class);
        $lines->method('clusters')->willReturnCallback(function (string $path, array $tracks, float $start, ?float $end): Result {
            /** @var list<array{number: int, codec: string, from: float|null}> $tracks */
            $read = [];
            foreach ($tracks as $track) {
                $read[] = ['number' => $track['number'], 'codec' => $track['codec'], 'from' => $track['from'] === null ? null : round($track['from'], 6)];
            }
            $this->linesRead[] = [$read, round($start, 6), $end === null ? null : round($end, 6)];

            return is_file($path) ? Result::successWithArray($this->clusters) : Result::parsingFailure('no file of the lines');
        });
        $lines->method('vobSubPictures')->willReturnCallback(fn(): Result => Result::successWithArray($this->pictures));
        $lines->method('replace')->willReturnCallback(function (string $path, int $at, string $was, string $becomes): Result {
            $this->replaced[] = [$at, $was, $becomes];

            return Result::success();
        });

        return $lines;
    }

    /**
     * FFmpeg leaves out a line that starts before the cut, so the copy of the video, which reads the whole
     * file, writes the lines to a file of their own too, and those at the cuts go into the part. A track of
     * text is read up to the cut that starts the part, and a PGS track up to the one that ends it.
     */
    public function testTheLinesAtTheCutsAreReadWithTheVideoAndPutIntoThePart(): void
    {
        $plan = new ExactCutPlan(['index' => 0, 'codec_name' => 'h264', 'profile' => 'High'], [], 1.5, 1.4, [new ExactCutPoint(60.2, 62.4, 55, 60.2, 0, 57.6), new ExactCutPoint(120.0, 120.0, 0, 120.0, 0, 115.2)]);
        $streams = [
            ['index' => 0, 'codec_type' => 'video'],
            ['index' => 1, 'codec_type' => 'subtitle', 'codec_name' => 'subrip', 'time_base' => '1/1000'],
            ['index' => 2, 'codec_type' => 'subtitle', 'codec_name' => 'hdmv_pgs_subtitle', 'time_base' => '1/1000'],
        ];
        $this->firstPacket = '72.400000,';
        $written = function (?int $from, ?int $to) use ($plan, $streams): array {
            [$this->ran, $this->linesRead, $this->besides] = [[], [], []];
            $dir = $this->createTemporaryDirectory('exact-cutter');
            self::assertTrue($this->cutter()->writePart('/media/Show.mkv', $plan, $from, $to, $streams, $dir . '/part.mkv.tabularr-part', $this->files())->isSuccess());
            self::assertSame(['part.mkv.tabularr-part'], array_values(array_diff(scandir($dir) ?: [], ['.', '..'])), 'the file of the lines is gone');

            return $this->ran;
        };
        $ran = $written(0, 1);
        $copy = $this->command('-lines.mkv');
        self::assertCount(1, array_filter($ran, static fn(array $argv): bool => str_contains(implode(' ', $argv), '-lines.mkv')));
        self::assertSame(['-copyts', '-i', '/media/Show.mkv'], array_slice($copy, 2, 3));
        self::assertStringContainsString('-copy.ts', implode(' ', $copy), 'one read of the file writes both');
        $finer = "setts=pts='max(0\,PTS-1.400000/TB)*100':dts='max(0\,PTS-1.400000/TB)*100':duration=DURATION*100";
        self::assertSame(
            ['-map', '0:1', '-map', '0:2', '-c', 'copy', '-bsf:s:0', "noise=drop='gt(pts*tb\,61.704000)'," . $finer, '-bsf:s:1', "noise=drop='gt(pts*tb\,121.504000)'," . $finer],
            array_slice($copy, -15, 10),
        );
        self::assertSame([[[['number' => 3, 'codec' => 'subrip', 'from' => 60.3], ['number' => 4, 'codec' => 'hdmv_pgs_subtitle', 'from' => 60.3]], 60.3, 120.1]], $this->linesRead);
        self::assertSame([['time' => 0, 'bytes' => 'the line']], $this->besides);

        $written(null, 0);
        self::assertSame([[[['number' => 4, 'codec' => 'hdmv_pgs_subtitle', 'from' => null]], -1.4, 60.3]], $this->linesRead, 'no line of text runs into the first part');
        $written(1, null);
        self::assertStringEndsWith('-bsf:s:1 ' . $finer . ' -map_chapters -1 -avoid_negative_ts disabled ' . (string) array_last($this->command('-lines.mkv')), implode(' ', $this->command('-lines.mkv')), 'a PGS track is read to the end of the last part');
    }

    /** A part after the last keyframe copies nothing of the video, so its lines are read by a command of their own. */
    public function testTheLinesOfAPartThatIsReencodedToTheEndAreReadAlone(): void
    {
        $plan = new ExactCutPlan(['index' => 0, 'codec_name' => 'h264', 'profile' => 'High'], [], 0.0, 0.0, [new ExactCutPoint(115.4, 120.08, 117, 115.4, 0, 115.2, true)]);
        $this->partStarts = array_map(static fn(int $frame): array => [round($frame * 0.04, 3), $frame === 0], range(0, 116));
        $part = $this->createTemporaryDirectory('exact-cutter') . '/part.mkv.tabularr-part';

        $result = $this->cutter()->writePart('/media/Show.mkv', $plan, 0, null, [['index' => 0, 'codec_type' => 'video'], ['index' => 1, 'codec_type' => 'subtitle', 'codec_name' => 'ass']], $part, $this->files());

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(['-i', '/media/Show.mkv', '-map', '0:1'], array_slice($this->command('-lines.mkv'), 3, 4));
        self::assertSame([['time' => 0, 'bytes' => 'the line']], $this->besides);
    }

    /** The page of a DVB track can stand across the cut that starts a part and the one that ends it, as a PGS picture can, so the track is read up to the end of the part. */
    public function testADvbTrackIsReadForBothCutsOfAPart(): void
    {
        $plan = new ExactCutPlan(['index' => 0, 'codec_name' => 'h264', 'profile' => 'High'], [], 0.0, 0.0, [new ExactCutPoint(60.2, 62.4, 55, 60.2, 0, 57.6), new ExactCutPoint(120.0, 120.0, 0, 120.0, 0, 115.2)]);
        $streams = [['index' => 0, 'codec_type' => 'video'], ['index' => 1, 'codec_type' => 'subtitle', 'codec_name' => 'dvb_subtitle', 'time_base' => '1/90000']];
        foreach ([[null, 0, '60.204000'], [0, 1, '120.004000']] as [$from, $to, $until]) {
            $this->ran = [];
            $result = $this->cutter()->writePart('/media/Show.ts', $plan, $from, $to, $streams, $this->createTemporaryDirectory('exact-cutter') . '/part.ts.tabularr-part', $this->files());
            self::assertTrue($result->isSuccess(), $result->getMessage());
            self::assertStringContainsString("noise=drop='gt(pts*tb\\," . $until . ")'", implode(' ', $this->command('-lines.mkv')));
        }
        self::assertSame([null, 60.2], array_map(static fn(array $read): ?float => $read[0][0]['from'], $this->linesRead));
    }

    /** An ARIB caption is drawn from the packets before it in a way of its own, and a file without a subtitle has no line. */
    public function testATrackWithoutLinesOfItsOwnIsCopiedAsItIs(): void
    {
        foreach ([[], [['index' => 1, 'codec_type' => 'subtitle', 'codec_name' => 'arib_caption']]] as $subtitles) {
            $this->ran = [];
            $part = $this->createTemporaryDirectory('exact-cutter') . '/part.ts.tabularr-part';
            self::assertTrue($this->cutter()->writePart('/media/Show.ts', $this->plan(), 0, null, [['index' => 0, 'codec_type' => 'video'], ...$subtitles], $part, $this->files())->isSuccess());
            self::assertStringNotContainsString('-lines.mkv', implode(' ', array_merge(...$this->ran)));
            self::assertSame([], $this->linesRead);
            self::assertSame([], $this->besides);
        }
    }

    /**
     * An encoder writes the first sound packet of a file a little before zero, which an MP4's edit list hides
     * only in part. FFmpeg left the whole packet out of the first part, 27 thousandths of AC-3 sound on a
     * lab guest. The part keeps it at its own time, and leaves out as before what is hidden whole.
     */
    public function testTheFirstPartOfAnMp4KeepsTheSoundThatStartsBeforeZero(): void
    {
        $plan = new ExactCutPlan(['index' => 0, 'codec_name' => 'h264', 'profile' => 'High'], [], 0.0, 0.0, [new ExactCutPoint(60.2, 62.4, 55, 60.2, 0, 57.6)]);
        $streams = [['index' => 0, 'codec_type' => 'video'], ['index' => 1, 'codec_type' => 'audio']];
        $first = $this->cutter()->partCommand('/media/Show.mp4', $plan, null, 0, $streams, '/tmp/pieces.txt', '/tmp/part.mp4')->argv();
        $second = $this->cutter()->partCommand('/media/Show.mp4', $plan, 0, null, $streams, '/tmp/pieces.txt', '/tmp/part.mp4')->argv();

        self::assertSame(['-copypriorss', '0', '-copypriorss:v:0', '1', '-copypriorss:a', '1', '-bsf:a', "noise=drop='lt(pts\,0)*lte(pts+duration\,0)'", '-t', '60.200000', '-avoid_negative_ts', 'disabled', '/tmp/part.mp4'], array_slice($first, -13));
        self::assertSame(['-copypriorss', '0', '-copypriorss:v:0', '1', '-avoid_negative_ts', 'make_zero', '/tmp/part.mp4'], array_slice($second, -7));
    }

    /**
     * FFmpeg starts a line of an MP4 at the cut itself. A VobSub picture's sample lasts until the next
     * picture, so only one that is shown at the cut is taken, and the part's own copy of it is cleared as
     * long after the cut as it had left.
     */
    public function testALineOfAnMp4StartsAtTheCutAndAVobSubPictureOnlyWhileItIsShown(): void
    {
        $streams = [
            ['index' => 0, 'codec_type' => 'video'], ['index' => 1, 'codec_type' => 'subtitle', 'codec_name' => 'mov_text'],
            ['index' => 2, 'codec_type' => 'subtitle', 'codec_name' => 'dvd_subtitle'], ['index' => 3, 'codec_type' => 'subtitle', 'codec_name' => 'dvd_subtitle'],
        ];
        $this->pictures = [1 => ['was' => 'as it was', 'becomes' => 'from cut ']];
        $this->firstPacket = "72.400000,
";
        $part = $this->createTemporaryDirectory('exact-cutter') . '/part.mp4.tabularr-part';

        $result = $this->cutter()->writePart('/media/Show.mp4', $this->plan(), 0, null, $streams, $part, $this->files());

        self::assertTrue($result->isFailure(), 'the stub names a time where the place of the picture is asked for');
        self::assertStringContainsString('no place of the subtitle picture', $result->getMessage());
        $command = array_values(array_filter($this->ran, static fn(array $argv): bool => end($argv) === $part))[0];
        self::assertSame(['-copypriorss:s', '1', '-copypriorss:s:1', '0', '-bsf:s', "noise=drop='lt(pts\,0)*lte(pts+duration\,0)',setts=pts='max(0\,PTS)':dts='max(0\,PTS)':duration='max(0\,PTS+DURATION-max(0\,PTS))'"], array_slice($command, (int) array_search('-copypriorss:s', $command, true), 6));
        self::assertSame(['-map', '0:2', '-map', '0:3'], array_slice($this->command('-lines.mkv'), (int) array_search('0:2', $this->command('-lines.mkv'), true) - 1, 4));

        $this->placeOfThePicture = '4711,';
        self::assertTrue($this->cutter()->writePart('/media/Show.mp4', $this->plan(), 0, null, $streams, $part, $this->files())->isSuccess());
        self::assertSame([[4711, 'as it was', 'from cut ']], $this->replaced);
        self::assertContains('s:2', array_merge(...$this->ran), 'the picture of the second VobSub track');
    }

    /** A file with a track FFmpeg writes into no Matroska file is refused before anything is encoded, and an MP4 and an MKV are not asked. */
    public function testATrackMatroskaCannotHoldIsNamedBeforeAnythingIsEncoded(): void
    {
        $why = 'because subtitle track 1 of this file is teletext, which ' . NameMark::of('Exact Cuts') . ' cannot cut';
        foreach ([['/media/Show.ts', 'mpegts', $why], ['/media/Show.mp4', 'mov,mp4,m4a,3gp,3g2,mj2', null], ['/media/Show.mkv', 'matroska,webm', null]] as [$path, $format, $expected]) {
            $ffprobe = self::createStub(FfprobeClient::class);
            $ffprobe->method('videoFacts')->willReturn(Result::successWithArray(['stream' => ['codec_name' => 'h264', 'profile' => 'High'], 'sideData' => [], 'formatStart' => 0.0, 'formatEnd' => null, 'streamCount' => 2, 'format' => $format]));
            $ffprobe->method('streamData')->willReturn(Result::successWithArray([['index' => 0, 'codec_type' => 'video', 'codec_name' => 'h264'], ['index' => 1, 'codec_type' => 'subtitle', 'codec_name' => 'dvb_teletext']]));
            $ffprobe->method('hidesFirstFrames')->willReturn(Result::successWithBool(false));
            $this->ran = [];

            self::assertSame($expected, $this->cutter($ffprobe)->refusal($path), $path);
            self::assertSame($expected, $this->cutter($ffprobe)->plan($path, [])->getValue()->refusal, $path);
            self::assertStringNotContainsString($path, implode(' ', array_merge(...$this->ran)), 'FFmpeg read nothing of the file');
        }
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
            return Result::successWithArray(['stream' => ['codec_name' => 'hevc', 'profile' => 'Main 10'], 'sideData' => $sideData, 'formatStart' => 0.0, 'formatEnd' => null, 'streamCount' => 2, 'format' => 'matroska,webm']);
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
        $ffprobe->method('videoFacts')->willReturn(Result::successWithArray(['stream' => ['codec_name' => 'h264', 'profile' => 'High'], 'sideData' => [], 'formatStart' => 0.0, 'formatEnd' => null, 'streamCount' => 2, 'format' => 'matroska,webm']));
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

    private function cutter(?FfprobeClient $ffprobe = null, ?\App\MediaProcessing\Splitting\Hdr10PlusFrames $hdr10Plus = null): ExactCutter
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
            $last = match (true) {
                in_array('packet=pos', $argv, true) => $this->placeOfThePicture,
                in_array('-show_entries', $argv, true) => $this->firstPacket,
                default => $this->listing,
            };
            foreach (in_array('-show_entries', $argv, true) ? [] : $argv as $output) {
                if (str_ends_with($output, '.tabularr-part') && !str_ends_with($output, '.txt.tabularr-part') && !str_starts_with($output, 'concatf:')) {
                    file_put_contents($output, 'piece');
                }
            }

            return Result::success();
        });
        $runner->method('stdout')->willReturnCallback(static function () use (&$last): string {
            return $last;
        });
        $runner->method('output')->willReturnCallback(static function () use (&$told): string {
            return $told;
        });

        return new ExactCutter($ffprobe ?? $this->readsTheStartOfAPart(), $runner, ToolPaths::offPath(), self::createStub(ResultHandler::class), FileTransferFactory::sameDevice(), $this->merge(), $this->lines(), $hdr10Plus ?? self::createStub(\App\MediaProcessing\Splitting\Hdr10PlusFrames::class));
    }

    /**
     * The dialog asks before a run whether the start of an MP4 keeps the file on keyframes. It gives up on a read that
     * takes long or fails, and asks nothing of another container.
     */
    public function testTheDialogIsToldThatNoKeyframeIsInReachOfTheFirstPicture(): void
    {
        $seconds = [];
        $ffprobe = self::createStub(FfprobeClient::class);
        $ffprobe->method('hidesFirstFrames')->willReturnCallback(static function (string $path, ?int $within) use (&$seconds): Result {
            $seconds[] = $within;

            return str_contains($path, 'slow') ? Result::commandFailure('Command timed out after 3s') : Result::successWithBool(!str_contains($path, 'plain'));
        });
        $ffprobe->method('videoPackets')->willReturnCallback(static fn(string $path, ?float $from, float $to, ?int $within): Result => Result::successWithArray(['start' => 0.0, 'fileStart' => 0.0, 'frame' => 0.04, 'untimed' => 0, 'places' => [],
            'packets' => [[-1.28, true], [0.0, false], [0.04, false], ...str_contains($path, 'near') ? [[3.52, true]] : []]]));
        $cutter = $this->cutter($ffprobe);

        self::assertSame('because no keyframe lies within the first 15 seconds of the file', $cutter->openingRefusal('/media/far.mp4'));
        self::assertNull($cutter->openingRefusal('/media/near.MOV'));
        self::assertNull($cutter->openingRefusal('/media/plain.m4v'));
        self::assertNull($cutter->openingRefusal('/media/slow.mp4'));
        self::assertSame([3, 3, 3, 3], $seconds);
        self::assertNull($cutter->openingRefusal('/media/far.mkv'));
        self::assertCount(4, $seconds);
    }

    /** An HDR10+ file is cut exactly only where the x265 of the FFmpeg that runs writes the metadata, and each re-encoded frame is compared with its original. */
    public function testAnHdr10PlusFileIsCutExactlyWhereTheMetadataOfEachFrameIsKept(): void
    {
        $facts = static fn(int $frame): array => ['average_maxrgb' => [$frame . '/100000']];
        $originals = array_map($facts, range(1, 87));
        $carrier = function (?bool $writes, array $written) use ($originals): \App\MediaProcessing\Splitting\Hdr10PlusFrames {
            $hdr = $this->createMock(\App\MediaProcessing\Splitting\Hdr10PlusFrames::class);
            $hdr->method('isWritten')->willReturn($writes);
            $hdr->method('read')->willReturnCallback(static fn(string $path, ?float $seek, float $from, float $to): Result => Result::successWithArray(array_slice($originals, 0, (int) round(($to - $from) / 0.04))));
            $hdr->method('write')->willReturn(Result::successWithString('/tmp/frames.json'));
            $hdr->method('readAll')->willReturn(Result::successWithArray($written));
            $hdr->expects(self::exactly($written === [] ? 0 : 1))->method('delete')->with('/tmp/frames.json');

            return $hdr;
        };
        $plan = new ExactCutPlan(
            ['index' => 0, 'codec_name' => 'hevc', 'profile' => 'Main 10'],
            [\App\MediaProcessing\Splitting\ExactCutEncoder::HDR10_PLUS => ['num_windows' => 1]],
            0.0,
            0.0,
            [new ExactCutPoint(25.32, 28.8, 87, 25.32, 0, 24.0)],
        );
        $dir = $this->createTemporaryDirectory('exact-hdr10plus');
        $write = fn(array $written): Result => $this->cutter(null, $carrier(true, $written))->writeVideo('/media/a.mkv', $plan, 0, null, $dir . '/part.mkv.tabularr-part', static function (): void {});

        $kept = $write($originals);
        self::assertTrue($kept->isSuccess(), $kept->getMessage());
        self::assertStringContainsString("dhdr10-info='/tmp/frames.json'", implode(' ', array_merge(...$this->ran)));
        $lost = $write([[], ...array_slice($originals, 1)]);
        self::assertTrue($lost->isFailure());
        self::assertStringContainsString('1 of 87 frames carry other HDR10+ metadata than the original', $lost->getMessage());

        $refusal = fn(?bool $writes): ?string => $this->cutter($this->hdr10PlusFile(), $carrier($writes, []))->refusal('/media/a.mkv');
        self::assertSame('because the FFmpeg Tabularr runs cannot keep the HDR10+ metadata of this file in the seconds it re-encodes', $refusal(false));
        self::assertNull($refusal(true));
        self::assertNull($refusal(null), 'A question a Stop ended says nothing of the FFmpeg.');
    }

    private function hdr10PlusFile(): FfprobeClient
    {
        $ffprobe = self::createStub(FfprobeClient::class);
        $ffprobe->method('videoFacts')->willReturn(Result::successWithArray([
            'stream' => ['index' => 0, 'codec_name' => 'hevc', 'profile' => 'Main 10'], 'format' => 'matroska,webm', 'formatStart' => 0.0, 'formatEnd' => 60.0, 'streamCount' => 1,
            'sideData' => [\App\MediaProcessing\Splitting\ExactCutEncoder::HDR10_PLUS => ['num_windows' => 1, 'fraction_bright_pixels' => '0/1000']],
        ]));

        return $ffprobe;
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
        self::assertStringStartsWith("select='gte(t\\,-0.002000)',", $head[array_search('-vf', $head, true) + 1]);
        self::assertSame('2', $head[array_search('-frames:v', $head, true) + 1]);
        self::assertContains('setts=pts=PTS-STARTPTS+10.000000/TB:dts=DTS-STARTPTS+10.000000/TB', $head);
        // The copy starts on the first keyframe shown, so no hidden frame is in the part.
        self::assertContains("noise=drop='lt(pts*tb\\,3.518000)+gte(pts*tb\\,60.198000)',setts=pts=PTS+10.000000/TB:dts=DTS+10.000000/TB", $this->command('-copy.ts'));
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

    /**
     * A copy chooses the frames of a part by their times, so a file whose frames near a cut have none,
     * as an AVI's and a WMV's have not, keeps the cut a stream copy makes, and its row says why.
     */
    public function testAFileWhoseFramesNearACutHaveNoTimeIsCutOnKeyframes(): void
    {
        self::assertNull($this->cutter($this->hiding([]))->plan('/media/Show.avi', [60.2])->getValue()->refusal);

        $this->untimed = 1;
        self::assertSame(
            'because some frames of this file have no time of their own, and Exact Cuts finds a frame by its time',
            NameMark::plain((string) $this->cutter($this->hiding([]))->plan('/media/Show.avi', [60.2])->getValue()->refusal),
        );
    }

    /** Only a part that goes into a transport stream takes its video's settings from the frames alone. */
    public function testAPartOfATransportStreamTakesItsSettingsFromItsFrames(): void
    {
        foreach (['ts' => true, 'm2ts' => true, 'mkv' => false, 'flv' => false] as $extension => $expected) {
            $this->fromTheFrames = null;
            $part = $this->createTemporaryDirectory('exact-cutter') . '/part.' . $extension . '.tabularr-part';
            self::assertTrue($this->cutter()->writePart('/media/Show.' . $extension, $this->plan(), 0, null, [['index' => 0]], $part, $this->files())->isSuccess());
            self::assertSame($expected, $this->fromTheFrames, $extension);
        }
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
        $ffprobe->method('videoFacts')->willReturn(Result::successWithArray(['stream' => ['codec_name' => 'h264', 'profile' => 'High', 'pix_fmt' => 'yuv420p'], 'sideData' => [], 'formatStart' => 0.0, 'formatEnd' => null, 'streamCount' => 2, 'format' => 'matroska,webm']));
        $ffprobe->method('hidesFirstFrames')->willReturn(Result::successWithBool($hides ?? $first !== []));
        $ffprobe->method('videoPackets')->willReturnCallback(fn(string $path, ?float $from): Result => Result::successWithArray([
            'start' => 0.0,
            'fileStart' => 0.0,
            'untimed' => $this->untimed,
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
