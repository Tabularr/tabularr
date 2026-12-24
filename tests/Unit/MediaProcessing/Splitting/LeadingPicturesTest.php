<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Splitting;

use App\Core\Models\Result;
use App\Core\Process\CommandLine;
use App\Core\Process\CommandRunner;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Pipeline\Processors\FfprobeClient;
use App\MediaProcessing\Splitting\LeadingPictures;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\ToolPaths;

/**
 * A part that starts on a keyframe of an open group held the pictures the keyframe shows before itself, which
 * are drawn from pictures that were cut away, so a player showed them broken.
 */
final class LeadingPicturesTest extends TestCase
{
    /** H.265 at 25 frames a second whose keyframe at 42 seconds shows four pictures before itself, as x265 writes it. */
    private const array PACKETS = [[40.0, true], [41.8, false], [42.0, true], [41.92, false], [41.84, false], [41.88, false], [41.96, false], [42.2, false], [42.12, false], [44.0, true], [43.92, false]];

    /** @var list<string> */
    private array $command = [];

    /** @var list<array{float|null, float}> */
    private array $reads = [];

    /** @param list<array{float, bool}> $packets */
    private function pictures(array $packets, string $codec = 'hevc', string $told = '', bool $fails = false): LeadingPictures
    {
        $ffprobe = self::createStub(FfprobeClient::class);
        $ffprobe->method('videoPackets')->willReturnCallback(function (string $path, ?float $from, float $to) use ($packets): Result {
            $this->reads[] = [$from, $to];

            return Result::successWithArray(['start' => 1.48, 'fileStart' => 1.459, 'frame' => 0.04, 'untimed' => 0, 'places' => [], 'packets' => array_values(array_filter($packets, static fn(array $packet): bool => $packet[0] >= $from - 2.0 && $packet[0] <= $to))]);
        });
        $ffprobe->method('streamData')->willReturn(Result::successWithArray([['codec_type' => 'audio', 'codec_name' => 'aac'], ['codec_type' => 'video', 'codec_name' => $codec]]));
        $runner = self::createStub(CommandRunner::class);
        $runner->method('run')->willReturnCallback(function (CommandLine $command) use ($fails): Result {
            $this->command = $command->argv();

            return $fails ? Result::commandFailure('ffmpeg exit 1') : Result::success();
        });
        $runner->method('output')->willReturn($told);

        return new LeadingPictures($ffprobe, $runner, ToolPaths::offPath(), self::createStub(ResultHandler::class));
    }

    /** @param list<int> $kinds The kind of each picture after the keyframe. */
    private static function traced(array $kinds): string
    {
        $line = static fn(string $text): string => '[trace_headers @ 0x56298ab51e00] ' . $text . "\n";
        $told = $line('Extradata') . $line('1           nal_unit_type                                          100000 = 32') . $line('Packet: 8246 bytes, key frame, pts 42000, dts 41760, duration 40.') . $line('1           nal_unit_type                                          010101 = 21');
        foreach ($kinds as $kind) {
            $told .= $line('Packet: 1725 bytes, pts 41920, dts 41800, duration 40.') . $line(sprintf('1           nal_unit_type                                          %06b = %d', $kind, $kind));
        }

        return $told;
    }

    /** H.265 marks each picture that needs those before the keyframe, and the ones drawn from the keyframe alone play as they are. */
    public function testThePicturesThatNeedWhatWasCutAwayAreFound(): void
    {
        $found = $this->pictures(self::PACKETS, told: self::traced([9, 8, 8, 9]))->atCuts('/media/a.ts', [40.1]);

        self::assertTrue($found->isSuccess(), $found->getMessage());
        self::assertSame([['keyframe' => 42.0, 'lost' => [41.92, 41.84, 41.88, 41.96]]], $found->getValue());
        self::assertContains("noise=drop='not(between(pts*tb\\,0.838000\\,1.002000))',trace_headers", $this->command);
        // The keyframe is read again from before it, because a transport stream is read from past the time that is asked for.
        self::assertSame([[38.1, 42.1], [40.0, 43.0]], $this->reads);
        self::assertSame([['keyframe' => 42.0, 'lost' => [41.84]]], $this->pictures(self::PACKETS, told: self::traced([7, 8, 6, 7]))->atCuts('/media/a.mkv', [40.1])->getValue());
    }

    /** @return iterable<string, array{string, string, list<float>}> */
    public static function codecs(): iterable
    {
        $gop = static fn(int $closed): string => '[trace_headers @ 0x1] Packet: 24326 bytes, key frame, pts 38400, dts 38400, duration 40.' . "\n[trace_headers @ 0x1] 33          closed_gop                                                  " . $closed . ' = ' . $closed . str_repeat("\n[trace_headers @ 0x1] Packet: 10101 bytes, pts 38320, dts 38320, duration 40.", 4);
        $all = [41.92, 41.84, 41.88, 41.96];
        yield 'MPEG-2 in an open group' => ['mpeg2video', $gop(0), $all];
        yield 'MPEG-2 in a closed group' => ['mpeg2video', $gop(1), []];
        yield 'H.264, which does not say it' => ['h264', '', $all];
        yield 'MPEG-4, which does not either' => ['mpeg4', '', $all];
    }

    /** @param list<float> $lost */
    #[DataProvider('codecs')]
    public function testEachCodecSaysItInItsOwnWay(string $codec, string $told, array $lost): void
    {
        self::assertSame([['keyframe' => 42.0, 'lost' => $lost]], $this->pictures(self::PACKETS, $codec, $told)->atCuts('/media/a.vob', [40.1])->getValue());
        self::assertSame($codec === 'mpeg2video', $this->command !== []);
    }

    /** Without an answer nothing is left out, so a file that cannot be asked is cut as it was before. */
    public function testAPictureIsLeftOutOnlyOnAnAnswer(): void
    {
        self::assertTrue($this->pictures(self::PACKETS, fails: true)->atCuts('/media/a.mkv', [40.1])->isFailure());
        self::assertTrue($this->pictures(self::PACKETS, told: self::traced([9]))->atCuts('/media/a.mkv', [40.1])->isFailure());
    }

    /** A keyframe far after the cut is looked for further on, and a file without one after it loses nothing. */
    public function testAKeyframeIsLookedForToTheEndOfTheFile(): void
    {
        $far = [[40.0, true], ...array_map(static fn(int $second): array => [(float) $second, false], range(41, 90)), [90.5, true], [91.0, false], [92.0, false]];

        self::assertSame([['keyframe' => 90.5, 'lost' => []]], $this->pictures($far)->atCuts('/media/a.mkv', [40.1])->getValue());
        self::assertSame([['keyframe' => null, 'lost' => []]], $this->pictures(array_slice($far, 0, 30))->atCuts('/media/a.mkv', [40.1])->getValue());
        self::assertSame([], $this->command);
    }

    /** The copy counts from the start of the file, and the pictures from that of its video. */
    public function testTheCopyLeavesThemOutByTheirTimes(): void
    {
        self::assertSame([], LeadingPictures::leaveOut([], 0.021));
        self::assertSame(['-bsf:v:0', "noise=drop='between(pts*tb\\,41.939000\\,41.943000)+between(pts*tb\\,41.859000\\,41.863000)'"], LeadingPictures::leaveOut([41.92, 41.84], 0.021));
    }
}
