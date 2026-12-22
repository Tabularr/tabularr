<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Splitting;

use App\Core\Models\Result;
use App\Core\Process\CommandLine;
use App\Core\Process\CommandRunner;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Pipeline\Processors\FfprobeClient;
use App\MediaProcessing\Splitting\ExactCutPlan;
use App\MediaProcessing\Splitting\ExactCutPoint;
use App\MediaProcessing\Splitting\ExactCutter;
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

    /** The time FFprobe reads of the first packet of the copied piece, the keyframe at 62.4 seconds in the file's own times, 10 seconds later. */
    private string $firstPacket = '72.421000,';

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
            [new ExactCutPoint(60.2, 62.4, 55, 60.2, 0)],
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
        // The file starts at 0, so the seek is the frame's own time, less half a thousandth.
        self::assertSame(['-ss', '60.220500', '-i'], array_slice($head, (int) array_search('-ss', $head, true), 3));
        self::assertNotContains('-seek_timestamp', $head);
        self::assertContains("select='gte(t\\,60.220500)'", $head);
        self::assertSame('55', $head[array_search('-frames:v', $head, true) + 1]);
        // The copied keyframe is read at 72.421, its own time 10 seconds later, so the head starts 2.2 seconds before it.
        self::assertContains('setts=pts=PTS-STARTPTS+70.221000/TB:dts=DTS-STARTPTS+70.221000/TB', $head);
        self::assertContains('1/90000', $head);
        $pieces = (string) file_get_contents($dir . '/part.mp4-pieces.txt.tabularr-part');
        self::assertSame([$dir . '/part.mp4-head.ts.tabularr-part', $dir . '/part.mp4-copy.ts.tabularr-part'], array_values(array_filter(explode("\n", $pieces))));
    }

    /** A file that starts at 0.08 seconds is sought that much less far, because FFmpeg counts a seek and the frames it drops from the file's own start. */
    public function testTheReencodeOfAFileThatStartsAfterZeroIsSoughtFromItsStart(): void
    {
        $this->firstPacket = '62.880000,';
        $plan = new ExactCutPlan(['index' => 0, 'codec_name' => 'h264', 'profile' => 'High'], [], 0.08, 0.08, [new ExactCutPoint(50.72, 52.8, 52, 50.6, 3)]);
        $dir = $this->createTemporaryDirectory('exact-cutter');
        self::assertTrue($this->cutter()->writeVideo('/media/joined.mkv', $plan, 0, null, $dir . '/part.mkv.tabularr-part', static function (): void {})->isSuccess());

        $head = $this->command('-head.ts');
        self::assertSame(['-ss', '50.719500', '-i'], array_slice($head, (int) array_search('-ss', $head, true), 3));
        self::assertContains("select='gte(t\\,50.799500)'", $head);
    }

    /** A part that starts after the file's last keyframe is re-encoded to the end, and nothing of it is copied. */
    public function testAPartAfterTheLastKeyframeIsReencodedToTheEnd(): void
    {
        $plan = new ExactCutPlan(['index' => 0, 'codec_name' => 'h264', 'profile' => 'High'], [], 0.0, 0.0, [new ExactCutPoint(115.4, 120.08, 117, 115.4, 0, true)]);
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
            [new ExactCutPoint(60.24, 62.4, 54, 60.24, 0), new ExactCutPoint(120.0, 120.0, 0, 120.0, 0)],
        );
        $streams = [['index' => 0, 'codec_type' => 'audio'], ['index' => 1, 'codec_type' => 'video'], ['index' => 2, 'codec_type' => 'subtitle']];

        $argv = $this->cutter()->partCommand('/media/Show.mp4', $plan, 0, 1, $streams, '/tmp/pieces.txt', '/tmp/part.mp4')->argv();

        self::assertSame(['-seek_timestamp', '1', '-itsoffset', '-60.240000', '-ss', '60.240000', '-i', '/media/Show.mp4'], array_slice($argv, 3, 8));
        self::assertSame(['-itsoffset', '-70.240000', '-i', 'concatf:/tmp/pieces.txt'], array_slice($argv, 11, 4));
        self::assertSame(['-map', '0:0', '-map', '1:v:0', '-map', '0:2', '-map_metadata:s:v:0', '0:s:1'], array_slice($argv, 15, 8));
        // The part ends at the next cut on the output's own times, never on the input's.
        self::assertSame(['-copypriorss', '0', '-tag:v', 'hvc1', '-t', '59.760000', '-avoid_negative_ts', 'make_zero', '/tmp/part.mp4'], array_slice($argv, -9));
        self::assertSame(1, count(array_keys($argv, '-t', true)));
    }

    public function testAnFfmpegWithoutTheFiltersOrTheEncoderKeepsTheCutACopyMakes(): void
    {
        $ffprobe = self::createStub(FfprobeClient::class);
        $ffprobe->method('videoFacts')->willReturn(Result::successWithArray(['stream' => ['codec_name' => 'hevc', 'profile' => 'Main'], 'sideData' => [], 'formatStart' => 0.0]));
        $this->listing = "noise\nsetts\n concatf\n V....D libx264 H.264\n";
        self::assertSame('because the FFmpeg Tabularr runs has no H.265 encoder, libx265', $this->cutter($ffprobe)->refusal('/media/Show.mkv'));

        $this->listing = "noise\n concatf\n V....D libx264 H.264\n V....D libx265 H.265\n";
        self::assertSame('because the FFmpeg Tabularr runs cannot join re-encoded video to copied video, which FFmpeg 7.1 can', $this->cutter($ffprobe)->refusal('/media/Show.mkv'));

        $this->listing = "noise\nsetts\n concatf\n V....D libx264 H.264\n V....D libx265 H.265\n";
        self::assertNull($this->cutter($ffprobe)->refusal('/media/Show.mkv'));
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

    private function cutter(?FfprobeClient $ffprobe = null): ExactCutter
    {
        $last = '';
        $runner = self::createStub(CommandRunner::class);
        $runner->method('run')->willReturnCallback(function (CommandLine $command) use (&$last): Result {
            $argv = $command->argv();
            $this->ran[] = $argv;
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
        $runner->method('output')->willReturn('');

        return new ExactCutter($ffprobe ?? self::createStub(FfprobeClient::class), $runner, ToolPaths::offPath(), self::createStub(ResultHandler::class), FileTransferFactory::sameDevice());
    }
}
