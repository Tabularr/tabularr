<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Pipeline\Services;

use App\Core\Process\CommandLine;
use App\MediaProcessing\Pipeline\Services\Mp4Timecode;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** A copy of an MP4 with a timecode track failed, because FFmpeg writes such a track into an MP4 only from a tag of the video. */
final class Mp4TimecodeTest extends TestCase
{
    private const array GIVEN = ['-metadata:s:v:0', 'timecode=01:09:40;10', '-metadata:s:v:0', 'reel_name=A001', '-r:v:0', '30000/1001'];

    /** @return iterable<string, array{list<string>, bool, bool, list<string>}> The copy's options, whether FFmpeg's MOV writer writes it, whether it is a part, and the options then. */
    public static function copies(): iterable
    {
        $all = ['-map', '0', '-c', 'copy'];
        $kinds = ['-map', '0:v?', '-map', '0:a?', '-c', 'copy'];
        yield 'every track into an MP4' => [$all, false, false, [...self::GIVEN, ...$all, '-map', '-0:1']];
        yield 'the picture and the sound into an MP4' => [$kinds, false, false, [...self::GIVEN, ...$kinds]];
        yield 'every track into a MOV, whose writer copies it' => [$all, true, false, $all];
        yield 'the picture and the sound into a MOV' => [$kinds, true, false, [...self::GIVEN, ...$kinds]];
        yield 'the parts of an MP4, which start at other numbers' => [$all, false, true, ['-metadata', 'timecode=', '-metadata:s:v:0', 'timecode=', ...$all, '-map', '-0:1']];
        yield 'the parts of a MOV' => [$all, true, true, $all];
        yield 'a part that names its own' => [[...$all, '-metadata:s:v:0', 'timecode=02:00:00;00'], false, true, [...$all, '-metadata:s:v:0', 'timecode=02:00:00;00', '-map', '-0:1']];
        yield 'the sound alone' => [['-map', '0:a'], false, false, ['-map', '0:a']];
        yield 'a video of another file' => [['-map', '1:v', '-map', '0:a', '-map', '0:d'], false, false, [...self::GIVEN, '-map', '1:v', '-map', '0:a', '-map', '0:d', '-map', '-0:1']];
    }

    /**
     * @param list<string> $options
     * @param list<string> $expected
     */
    #[DataProvider('copies')]
    public function testACopyGetsTheTimecodeOfItsFile(array $options, bool $intoMov, bool $part, array $expected): void
    {
        $command = CommandLine::create('ffmpeg')->with('-i', '/media/a.mp4')->withAll($options)->with('/tmp/b.mp4');

        self::assertSame(['ffmpeg', '-i', '/media/a.mp4', ...$expected, '/tmp/b.mp4'], Mp4Timecode::prepare($command, self::streams(), $intoMov, $part)->argv());
    }

    public function testACopyOfAFileWithoutOneIsLeftAlone(): void
    {
        $command = CommandLine::create('ffmpeg')->with('-i', '/media/a.mp4', '-map', '0', '/tmp/b.mp4');

        self::assertSame($command->argv(), Mp4Timecode::prepare($command, array_values(array_diff_key(self::streams(), [1 => true])), false, false)->argv());
    }

    /** @return list<array<string, mixed>> */
    private static function streams(): array
    {
        return [
            ['index' => 0, 'codec_type' => 'video', 'codec_tag_string' => 'avc1', 'avg_frame_rate' => '30000/1001', 'start_time' => '0.000000', 'tags' => ['timecode' => '01:09:40;10']],
            ['index' => 1, 'codec_type' => 'data', 'codec_tag_string' => 'tmcd', 'avg_frame_rate' => '30000/1001', 'start_time' => '0.000000', 'tags' => ['timecode' => '01:09:40;10', 'reel_name' => 'A001']],
            ['index' => 2, 'codec_type' => 'audio', 'codec_tag_string' => 'mp4a', 'tags' => []],
        ];
    }
}
