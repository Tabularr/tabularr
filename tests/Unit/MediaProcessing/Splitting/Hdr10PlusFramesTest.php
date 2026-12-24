<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Splitting;

use App\Core\Models\Result;
use App\Core\Models\WorkStops;
use App\Core\Process\CommandLine;
use App\Core\Process\CommandRunner;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Splitting\Hdr10PlusFrames;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Support\TempPathProviderFactory;
use Tests\Support\ToolPaths;

/** FFmpeg passes no HDR10+ metadata to libx265, so the frames an exact cut re-encoded lost it. */
final class Hdr10PlusFramesTest extends TestCase
{
    use CreatesTemporaryDirectories;

    /** @var list<list<string>> */
    private array $ran = [];

    /** @param \Closure(list<string>): Result<mixed> $runs */
    private function frames(\Closure $runs, string $printed = ''): Hdr10PlusFrames
    {
        $runner = self::createStub(CommandRunner::class);
        $runner->method('run')->willReturnCallback(function (CommandLine $command) use ($runs): Result {
            $this->ran[] = $command->argv();

            return $runs($command->argv());
        });
        $runner->method('stdout')->willReturn($printed);

        return new Hdr10PlusFrames($runner, ToolPaths::offPath(), TempPathProviderFactory::under($this->createTemporaryDirectory('hdr10plus')), \Tests\Support\FileTransferFactory::sameDevice(), self::createStub(ResultHandler::class));
    }

    /** What FFprobe prints of a frame, whose repeated names a JSON list would lose. */
    private static function printed(float $time, int $average, string $curve = ''): string
    {
        $name = 'side_datum/hdr_dynamic_metadata_smpte2094_40__hdr10__:';
        $fields = ['side_data_type=HDR Dynamic Metadata SMPTE2094-40 (HDR10+)', 'application version=1', 'num_windows=1', 'targeted_system_display_maximum_luminance=400/1', 'maxscl=17830/100000', 'maxscl=16895/100000', 'maxscl=14668/100000',
            'average_maxrgb=' . $average . '/100000', 'distribution_maxrgb_percentage=1', 'distribution_maxrgb_percentile=0/100000', 'distribution_maxrgb_percentage=99', 'distribution_maxrgb_percentile=34203/100000', 'fraction_bright_pixels=0/1000'];

        return sprintf('pts_time=%.6F|side_datum/content_light_level_metadata:max_content=1000|', $time) . implode('|', array_map(static fn(string $field): string => $name . $field, [...$fields, ...$curve === '' ? [] : explode('|', $curve)])) . "\r\n";
    }

    /** The file x265 reads holds the frames that are re-encoded, in the order they are shown, with every value of each. */
    public function testTheMetadataOfTheFramesIsWrittenForX265(): void
    {
        $curve = 'knee_point_x=10/4095|knee_point_y=20/4095|bezier_curve_anchors=256/1023|bezier_curve_anchors=1010/1023';
        $frames = $this->frames(static fn(): Result => Result::success(), self::printed(25.28, 1632) . self::printed(25.32, 1633, $curve) . self::printed(25.36, 1634, $curve) . self::printed(25.4, 1635));

        $read = $frames->read('/media/a.mkv', 23.0, 25.32, 25.4);
        self::assertTrue($read->isSuccess(), $read->getMessage());
        self::assertCount(2, $read->getValue());
        self::assertContains('23.000%26.400', $this->ran[0]);
        $written = $frames->write($read->getValue());
        self::assertTrue($written->isSuccess(), $written->getMessage());
        $json = \App\Core\Utils\Json::decodeStoredArrayOrEmpty((string) file_get_contents($written->getValue()));

        self::assertSame(['HDR10plusProfile' => 'B', 'Version' => '1.0'], $json['JSONInfo']);
        self::assertSame([
            'LuminanceParameters' => ['AverageRGB' => 1634, 'LuminanceDistributions' => ['DistributionIndex' => [1, 99], 'DistributionValues' => [0, 34203]], 'MaxScl' => [17830, 16895, 14668]],
            'NumberOfWindows' => 1, 'TargetedSystemDisplayMaximumLuminance' => 400, 'SceneFrameIndex' => 1, 'SceneId' => 0, 'SequenceFrameIndex' => 1,
            'BezierCurveData' => ['Anchors' => [256, 1010], 'KneePointX' => 10, 'KneePointY' => 20],
        ], is_array($json['SceneInfo']) ? $json['SceneInfo'][1] ?? null : null);
        self::assertSame(['SceneFirstFrameIndex' => [0], 'SceneFrameNumbers' => [2]], $json['SceneInfoSummary']);
        $frames->delete($written->getValue());
        self::assertFileDoesNotExist($written->getValue());
        // A read from the first packet of the file names no start.
        self::assertTrue($frames->read('/media/a.mkv', null, 25.32, 25.4)->isSuccess());
        self::assertContains('%26.400', $this->ran[1]);
    }

    /** FFmpeg reads a parameter's own colons and backslashes in quotes, and a path of Windows has both. */
    public function testThePathOfTheFileIsQuotedForFfmpeg(): void
    {
        self::assertSame("dhdr10-info='C:/Users/It'\\''s me/a.json'", Hdr10PlusFrames::option("C:\\Users\\It's me\\a.json"));
    }

    public function testAFrameThatLostItsMetadataIsCounted(): void
    {
        $one = ['average_maxrgb' => ['1/100000']];
        $two = ['average_maxrgb' => ['2/100000']];

        self::assertNull(Hdr10PlusFrames::difference([$one, $two], [$one, $two]));
        self::assertSame('1 of 2 frames carry other HDR10+ metadata than the original', Hdr10PlusFrames::difference([$one, $two], [$one, []]));
        self::assertSame('1 frames were re-encoded in place of 2', Hdr10PlusFrames::difference([$one, $two], [$one]));
    }

    /** An x265 without HDR10+ says so in its log alone and encodes on, so one frame is encoded and looked into, once for each FFmpeg. */
    public function testAnFfmpegWritesHdr10PlusOnlyWhereAFrameItEncodedHoldsIt(): void
    {
        $encodes = static fn(string $holds): \Closure => static function (array $argv) use ($holds): Result {
            file_put_contents(implode('', array_filter(array_slice($argv, -1), is_string(...))), "\0\0\1\x4E" . $holds);

            return Result::success();
        };

        $writes = $this->frames($encodes("\x04\x40\xB5\x00\x3C\x00\x01\x04\x01"));
        self::assertTrue($writes->isWritten());
        self::assertTrue($writes->isWritten());
        self::assertCount(1, $this->ran);
        self::assertFalse($this->frames($encodes(''))->isWritten());
        self::assertFalse($this->frames(static fn(): Result => Result::commandFailure('Unknown encoder'))->isWritten());
        self::assertNull($this->frames(static fn(): Result => WorkStops::mark(Result::commandFailure('Not started'), \App\Core\Models\RunStop::TimeLimit))->isWritten());
    }
}
