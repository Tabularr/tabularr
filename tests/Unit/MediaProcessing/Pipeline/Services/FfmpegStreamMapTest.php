<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Pipeline\Services;

use App\Core\Process\CommandLine;
use App\MediaProcessing\Pipeline\Services\FfmpegStreamMap;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Each output stream is traced to the input stream FFmpeg would copy into it. */
final class FfmpegStreamMapTest extends TestCase
{
    private const array STREAMS = [
        ['index' => 0, 'codec_type' => 'video'],
        ['index' => 1, 'codec_type' => 'audio'],
        ['index' => 2, 'codec_type' => 'audio'],
        ['index' => 3, 'codec_type' => 'subtitle'],
        ['index' => 4, 'codec_type' => 'data'],
        ['index' => 5, 'codec_type' => 'video'],
    ];

    /** The pictures of the chapters are a track, so MediaInfo counts them. */
    public function testAStreamOrderCountsNoCoverPicture(): void
    {
        $streams = [
            ['index' => 0, 'codec_type' => 'video', 'disposition' => ['attached_pic' => 1]],
            ['index' => 1, 'codec_type' => 'video', 'disposition' => ['attached_pic' => 0]],
            ['index' => 2, 'codec_type' => 'audio'],
            ['index' => 3, 'codec_type' => 'video', 'disposition' => ['attached_pic' => 1, 'timed_thumbnails' => 0]],
            ['index' => 4, 'codec_type' => 'video', 'disposition' => ['attached_pic' => 1, 'timed_thumbnails' => 1]],
            ['index' => 5, 'codec_type' => 'data'],
            ['codec_type' => 'audio'],
        ];

        self::assertSame([1 => 0, 2 => 1, 4 => 2, 5 => 3], FfmpegStreamMap::ordersByIndex($streams));
        self::assertSame([], FfmpegStreamMap::ordersByIndex([]));
    }

    /** @return iterable<string, array{list<string>, list<?int>}> */
    public static function maps(): iterable
    {
        yield 'every stream' => [['0'], [0, 1, 2, 3, 4, 5]];
        yield 'streams dropped' => [['0', '-0:1', '-0:4?'], [0, 2, 3, 5]];
        yield 'a type dropped' => [['0', '-0:s'], [0, 1, 2, 4, 5]];
        yield 'an order' => [['0:3', '0:0', '0:2'], [3, 0, 2]];
        yield 'types' => [['0:v', '0:a:1', '0:s?', '0:d?', '0:t?'], [0, 5, 2, 3, 4]];
        yield 'another input' => [['0:v', '1:0', '0:s?'], [0, 5, null, 3]];
        yield 'a filter' => [['[aout]', '0:a:0'], [null, 1]];
        yield 'a stream that is not there' => [['0:s:7?', '0:a'], [1, 2]];
    }

    /**
     * @param list<string> $maps
     * @param list<?int> $expected
     */
    #[DataProvider('maps')]
    public function testAnOutputStreamNamesItsInputStream(array $maps, array $expected): void
    {
        $command = CommandLine::create('ffmpeg')->with('-i', '/media/a.mp4');
        foreach ($maps as $map) {
            $command = $command->with('-map', $map);
        }

        self::assertSame($expected, FfmpegStreamMap::outputs($command->with('-c', 'copy', '/tmp/out.mp4'), self::STREAMS));
    }

    /** The options of the tracks after the one left out name the numbers those tracks have now, and its own go with it. */
    public function testATrackLeftOutRenumbersTheOptionsOfTheTracksAfterIt(): void
    {
        $streams = array_map(static fn(int $index): array => ['index' => $index, 'codec_type' => 'audio'], [0, 1, 2]);
        $command = \App\Core\Process\CommandLine::create('ffmpeg')->with('-i', 'in', '-map', '0:0', '-map', '0:2', '-map', '0:1', '-metadata:s:0', 'title=-c:2', '-metadata:s:1', 'title=Two', '-disposition:2', '0', '-c:a:1', 'aac', 'out');

        self::assertSame(
            ['ffmpeg', '-i', 'in', '-map', '0:0', '-map', '0:2', '-map', '0:1', '-metadata:s:0', 'title=-c:2', '-disposition:1', '0', '-c:a:1', 'aac', '-map', '-0:2', 'out'],
            \App\MediaProcessing\Pipeline\Services\FfmpegStreamMap::without($command, $streams, 2)->argv(),
        );
    }
}
