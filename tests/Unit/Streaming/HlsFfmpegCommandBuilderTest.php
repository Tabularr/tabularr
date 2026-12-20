<?php

declare(strict_types=1);

namespace Tests\Unit\Streaming;

use App\Core\Process\WindowsLongPath;
use App\Streaming\FfmpegCapabilities;
use App\Streaming\HlsFfmpegCommandBuilder;
use App\Streaming\HlsInput;
use App\Streaming\HlsMp4Run;
use App\Streaming\HlsVideoMode;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\ToolPaths;

final class HlsFfmpegCommandBuilderTest extends TestCase
{
    private HlsFfmpegCommandBuilder $builder;

    protected function setUp(): void
    {
        // Default to an ffmpeg without -readrate_initial_burst. The capability
        // is stubbed rather than probed so these assertions describe the code
        // under test and not the ffmpeg that happens to be installed here.
        $this->builder = $this->builderWithCapabilities(false);
    }

    private function builderWithCapabilities(bool $supportsReadrateBurst): HlsFfmpegCommandBuilder
    {
        $capabilities = self::createStub(FfmpegCapabilities::class);
        $capabilities->method('supportsReadrateInitialBurst')->willReturn($supportsReadrateBurst);
        $capabilities->method('supportsFpsMode')->willReturn(true);

        return new HlsFfmpegCommandBuilder($capabilities, ToolPaths::offPath());
    }

    // build() as an exact argv

    /**
     * Pins the full argument vector for a fixed input set.
     *
     * Substring assertions cannot see an argument that is dropped, reordered, or
     * duplicated, and ffmpeg cares about all three. Option order decides whether -ss
     * seeks the input or the output. The vector is frozen as argv, not as a rendered
     * string. A rendered string bakes in per-platform quoting: `[vsub]` needs quotes
     * under `sh` and none under CreateProcess. The argv is the same everywhere, and it
     * is what ffmpeg receives.
     *
     * Both capability answers are pinned because only one is reachable on a given box.
     * -readrate_initial_burst needs ffmpeg >= 6.1. Capturing current output locally
     * would freeze whichever half that machine produces.
     *
     * @param array{0: string, 1: int, 2: string, 3: string, 4: ?int, 5: string, 6?: int, 7?: ?float, 8?: HlsVideoMode, 9?: bool, 10?: ?HlsMp4Run, 11?: HlsInput} $args
     * @param list<string> $expected
     */
    #[DataProvider('ffmpegCommandCases')]
    public function testBuildExactly(bool $burstSupported, array $args, array $expected): void
    {
        $cmd = $this->builderWithCapabilities($burstSupported)->build(...$args);

        self::assertSame($expected, $cmd->argv());
    }

    /**
     * An ffmpeg older than 5.1 knows -fps_mode as -vsync, which an encode from the start uses to
     * keep each frame at its own time.
     */
    public function testAnOlderFfmpegKeepsEachEncodedFrameWithVsync(): void
    {
        $capabilities = self::createStub(FfmpegCapabilities::class);
        $capabilities->method('supportsFpsMode')->willReturn(false);
        $argv = (new HlsFfmpegCommandBuilder($capabilities, ToolPaths::offPath()))->build('/media/file.mkv', 0, '/hls/dir', '/hls/dir/playlist.m3u8', null, 'full', 0, null, HlsVideoMode::H264)->argv();

        self::assertSame('passthrough', $argv[array_search('-vsync', $argv, true) + 1]);
        self::assertNotContains('-fps_mode:v', $argv);
    }

    /**
     * A source past MAX_PATH reaches ffmpeg in the extended form {@see WindowsLongPath}
     * gives a tool on Windows, and as given elsewhere.
     */
    public function testALongSourcePathReachesFfmpegInTheToolSpelling(): void
    {
        $source = '\\\\nas\\media\\' . str_repeat('a', 130) . '\\' . str_repeat('b', 130) . '\\Movie.mkv';

        $argv = $this->builder->build($source, 0, '/hls/dir', '/hls/dir/playlist.m3u8', null, 'full')->argv();

        $input = $argv[array_search('-i', $argv, true) + 1];
        self::assertSame(WindowsLongPath::forToolArgument($source), $input);
        self::assertSame(DIRECTORY_SEPARATOR === '\\' ? '\\\\?\\UNC\\nas\\media\\' . str_repeat('a', 130) . '\\' . str_repeat('b', 130) . '\\Movie.mkv' : $source, $input);
    }

    /** @return iterable<string, array{bool, array{0: string, 1: int, 2: string, 3: string, 4: ?int, 5: string, 6?: int, 7?: ?float, 8?: HlsVideoMode, 9?: bool, 10?: ?HlsMp4Run, 11?: HlsInput}, list<string>}> */
    public static function ffmpegCommandCases(): iterable
    {
        // The segment template joins with DIRECTORY_SEPARATOR, so it is built the same
        // way here rather than hardcoding a backslash that only holds on Windows.
        $segTemplate = [
            '-hls_segment_filename', '/hls/dir' . DIRECTORY_SEPARATOR . 'seg_%05d.ts',
            '/hls/dir/playlist.m3u8',
        ];
        $burst = ['-readrate_initial_burst', '40'];

        $copyTail = [
            '-map', '0:v:0?', '-map', '0:a:0?', '-c:v', 'copy', '-c:a', 'aac', '-b:a', '192k', '-ac', '2', '-sn',
            '-copyts', '-muxdelay', '0', '-muxpreload', '0', '-af', 'aresample=async=1',
            '-f', 'hls', '-hls_time', '4', '-hls_list_size', '0',
            '-hls_flags', 'independent_segments', '-hls_playlist_type', 'event',
        ];
        $burnTail = [
            '-map', '[vsub]', '-map', '0:a:0?', '-c:v', 'libx264', '-preset', 'veryfast',
            '-crf', '23', '-pix_fmt', 'yuv420p', '-c:a', 'aac', '-b:a', '192k', '-ac', '2',
            '-copyts', '-muxdelay', '0', '-muxpreload', '0', '-af', 'aresample=async=1',
            '-f', 'hls', '-hls_time', '4', '-hls_list_size', '0',
            '-hls_flags', 'independent_segments', '-hls_playlist_type', 'event',
        ];

        // A session with a segment layout cuts at every keyframe, and a re-encode puts
        // its keyframes on the layout's 4 s grid.
        $gridKeyframes = [
            '-force_key_frames', 'expr:if(isnan(prev_forced_t),1,gte(t,4*floor(prev_forced_t/4)+4))',
            '-sc_threshold', '0', '-g', '100000',
        ];
        $burnLayoutTail = self::everyKeyframe([
            '-map', '[vsub]', '-map', '0:a:0?', '-c:v', 'libx264', '-preset', 'veryfast',
            '-crf', '23', '-pix_fmt', 'yuv420p', ...$gridKeyframes, '-c:a', 'aac', '-b:a', '192k', '-ac', '2',
            '-copyts', '-muxdelay', '0', '-muxpreload', '0', '-af', 'aresample=async=1',
            '-f', 'hls', '-hls_time', '4', '-hls_list_size', '0',
            '-hls_flags', 'independent_segments', '-hls_playlist_type', 'event',
        ]);

        $setts = 'setts=pts=max(PTS\,N*ceil(1/(90000*TB))):dts=max(DTS\,N*ceil(1/(90000*TB)))';
        $leadIn = static fn(string $moment, string $share): string => 'setts=pts=max(if(lt(PTS\,0)\,(0.1*' . $moment . '+(PTS-STARTPTS)*TB*' . $share . ')/TB'
            . '\,max(PTS\,' . $moment . '/TB))\,N*ceil(1/(90000*TB))):dts=max(DTS\,N*ceil(1/(90000*TB)))';

        foreach ([false => [], true => $burst] as $supported => $b) {
            $supported = (bool) $supported;
            $label = $supported ? 'burst' : 'noburst';
            $head = ['ffmpeg', '-nostdin', '-readrate', '8.0', ...$b];

            yield $label . ': stream-copy, no subtitle' => [$supported,
                ['/media/file.mkv', 0, '/hls/dir', '/hls/dir/playlist.m3u8', null, 'full'],
                [...$head, '-i', '/media/file.mkv', ...$copyTail, ...$segTemplate],
            ];

            // An encode from the start keeps the times of its source, as a copied MKV does.
            yield $label . ': burn-in, full profile' => [$supported,
                ['/media/file.mkv', 0, '/hls/dir', '/hls/dir/playlist.m3u8', 2, 'full'],
                [...$head, '-i', '/media/file.mkv',
                    '-filter_complex', '[0:v:0][0:s:2]overlay[vsub]', ...self::encodedTrueTimes($burnTail, $setts), ...$segTemplate],
            ];

            yield $label . ': burn-in, preview profile downscales and cheapens the encode' => [$supported,
                ['/media/file.mkv', 1, '/hls/dir', '/hls/dir/playlist.m3u8', 3, 'preview'],
                [...$head, '-i', '/media/file.mkv',
                    '-filter_complex', '[0:v:0][0:s:3]overlay,scale=-2:min(ih\,480)[vsub]',
                    '-map', '[vsub]', '-map', '0:a:1', '-c:v', 'libx264', '-preset', 'superfast',
                    '-crf', '29', '-pix_fmt', 'yuv420p', '-enc_time_base:v', '1:90000', '-fps_mode:v', 'passthrough', '-bsf:v', $setts,
                    '-bsf:a', 'noise=drop=lt(pts*tb\\,0.000000)', '-c:a', 'aac', '-b:a', '192k', '-ac', '2',
                    '-copyts', '-muxdelay', '0', '-muxpreload', '0', '-af', 'aresample=async=1',
                    '-f', 'hls', '-hls_time', '4', '-hls_list_size', '0',
                    '-hls_flags', 'independent_segments', '-hls_playlist_type', 'event',
                    ...$segTemplate],
            ];

            // -ss must precede -i (input seeking) and -noaccurate_seek must
            // precede -ss. Both are position-sensitive to ffmpeg.
            yield $label . ': seek-restart on the copy path' => [$supported,
                ['/media/file.mkv', 0, '/hls/dir', '/hls/dir/playlist.m3u8', null, 'full', 12, 10.5],
                [...$head, '-noaccurate_seek', '-seek_timestamp', '1', '-ss', '10.500', '-i', '/media/file.mkv',
                    ...$copyTail, '-start_number', '12', ...$segTemplate],
            ];

            // The first run of an MKV or a WebM gives its pictures and its sound the times in the
            // file, with a layout and without one.
            yield $label . ': Matroska from the start, without a layout' => [$supported,
                ['/media/file.mkv', 0, '/hls/dir', '/hls/dir/playlist.m3u8', null, 'full', 0, null, HlsVideoMode::Copy, false, null, new HlsInput(true)],
                [...$head, '-i', '/media/file.mkv', ...self::trueTimes($copyTail, $setts, '0.000000'), ...$segTemplate],
            ];

            yield $label . ': Matroska layout from the start' => [$supported,
                ['/media/file.mkv', 0, '/hls/dir', '/hls/dir/playlist.m3u8', null, 'full', 0, null, HlsVideoMode::Copy, true, null, new HlsInput(true)],
                [...$head, '-i', '/media/file.mkv', ...self::trueTimes(self::everyKeyframe($copyTail), $setts, '0.000000'), ...$segTemplate],
            ];

            // A picture shown at a fifth of a second can be decoded before 0 as well.
            yield $label . ': Matroska layout seek-restart close to the start' => [$supported,
                ['/media/file.mkv', 0, '/hls/dir', '/hls/dir/playlist.m3u8', null, 'full', 1, 0.2, HlsVideoMode::Copy, true, null, new HlsInput(true)],
                [...$head, '-noaccurate_seek', '-seek_timestamp', '1', '-ss', '0.331', '-i', '/media/file.mkv',
                    ...self::trueTimes(self::everyKeyframe($copyTail), $setts, '0.000000'), '-start_number', '1', ...$segTemplate],
            ];

            // A picture shown at half a second is decoded after 0, and ffmpeg 5.1 would give it a
            // wrong time with the filter, so it gets none.
            yield $label . ': Matroska layout seek-restart at half a second' => [$supported,
                ['/media/file.mkv', 0, '/hls/dir', '/hls/dir/playlist.m3u8', null, 'full', 1, 0.5, HlsVideoMode::Copy, true, null, new HlsInput(true)],
                [...$head, '-noaccurate_seek', '-seek_timestamp', '1', '-ss', '0.631', '-i', '/media/file.mkv',
                    ...self::everyKeyframe($copyTail), '-start_number', '1', ...$segTemplate],
            ];

            yield $label . ': Matroska from the start, whose video begins at a second' => [$supported,
                ['/media/file.mkv', 0, '/hls/dir', '/hls/dir/playlist.m3u8', null, 'full', 0, null, HlsVideoMode::Copy, true, null, new HlsInput(true, 1.005)],
                [...$head, '-i', '/media/file.mkv', ...self::everyKeyframe($copyTail), ...$segTemplate],
            ];

            yield $label . ': Matroska seek-restart without a layout' => [$supported,
                ['/media/file.mkv', 0, '/hls/dir', '/hls/dir/playlist.m3u8', null, 'full', 12, 10.5, HlsVideoMode::Copy, false, null, new HlsInput(true)],
                [...$head, '-noaccurate_seek', '-seek_timestamp', '1', '-ss', '10.631', '-i', '/media/file.mkv',
                    ...$copyTail, '-start_number', '12', ...$segTemplate],
            ];

            yield $label . ': a converted Matroska file takes neither filter nor step' => [$supported,
                ['/media/file.mkv', 0, '/hls/dir', '/hls/dir/playlist.m3u8', 2, 'full', 3, 12.0, HlsVideoMode::Copy, true, null, new HlsInput(true)],
                [...$head, '-ss', '12.000', '-i', '/media/file.mkv',
                    '-filter_complex', '[0:v:0][0:s:2]overlay[vsub]', ...$burnLayoutTail,
                    '-start_number', '3', ...$segTemplate],
            ];

            yield $label . ': seek-restart while burning subtitles keeps accurate seek' => [$supported,
                ['/media/file.mkv', 0, '/hls/dir', '/hls/dir/playlist.m3u8', 2, 'full', 12, 10.5],
                [...$head, '-ss', '10.500', '-i', '/media/file.mkv',
                    '-filter_complex', '[0:v:0][0:s:2]overlay[vsub]', ...$burnTail,
                    '-start_number', '12', ...$segTemplate],
            ];

            // ffmpeg seeks 3/23 s before -ss for video with B-frames, so a stream-copy
            // restart names a point just past the layout keyframe it starts at, counted from 0
            // rather than from the first time in the file, which a step this small cannot miss by.
            yield $label . ': layout seek-restart on the copy path' => [$supported,
                ['/media/file.mkv', 0, '/hls/dir', '/hls/dir/playlist.m3u8', null, 'full', 12, 10.5, HlsVideoMode::Copy, true, null, new HlsInput(true)],
                [...$head, '-noaccurate_seek', '-seek_timestamp', '1', '-ss', '10.631', '-i', '/media/file.mkv',
                    ...self::everyKeyframe($copyTail), '-start_number', '12', ...$segTemplate],
            ];

            // An MP4 keeps its true times and is opened at the position its reader finds the
            // keyframe by, counted from 0 rather than from the first time in the file.
            yield $label . ': MP4 layout from the start' => [$supported,
                ['/media/file.mp4', 0, '/hls/dir', '/hls/dir/playlist.m3u8', null, 'full', 0, null, HlsVideoMode::Copy, true, new HlsMp4Run(null, 0.0, '0.01', true, 0.0)],
                [...$head, '-i', '/media/file.mp4', ...self::trueTimes(self::everyKeyframe($copyTail), $setts, '0.000000'), ...$segTemplate],
            ];

            yield $label . ': MP4 layout from the start of an edit inside a group of pictures' => [$supported,
                ['/media/file.mp4', 0, '/hls/dir', '/hls/dir/playlist.m3u8', null, 'full', 0, null, HlsVideoMode::Copy, true, new HlsMp4Run(null, 0.0, '0.01', true, 3.6)],
                [...$head, '-i', '/media/file.mp4', ...self::trueTimes(self::everyKeyframe($copyTail), $leadIn('0.020000', '0.005000'), '0.000000'), ...$segTemplate],
            ];

            yield $label . ': MP4 layout from the start of an edit long after its keyframe' => [$supported,
                ['/media/file.mp4', 0, '/hls/dir', '/hls/dir/playlist.m3u8', null, 'full', 0, null, HlsVideoMode::Copy, true, new HlsMp4Run(null, 0.0, '0.01', true, 20.0)],
                [...$head, '-i', '/media/file.mp4', ...self::trueTimes(self::everyKeyframe($copyTail), $leadIn('0.100000', '0.004500'), '0.000000'), ...$segTemplate],
            ];

            yield $label . ': MP4 layout seek-restart with grouped keyframes' => [$supported,
                ['/media/file.mp4', 0, '/hls/dir', '/hls/dir/playlist.m3u8', null, 'full', 12, 48.048, HlsVideoMode::Copy, true, new HlsMp4Run(48.1523, 48.048, '4.004000', false, 0.0)],
                [...$head, '-noaccurate_seek', '-seek_timestamp', '1', '-ss', '48.152300', '-i', '/media/file.mp4',
                    ...self::trueTimes(self::everyKeyframe($copyTail, '4.004000'), null, '48.048000'), '-start_number', '12', ...$segTemplate],
            ];

            yield $label . ': layout seek-restart while burning subtitles seeks the grid exactly' => [$supported,
                ['/media/file.mkv', 0, '/hls/dir', '/hls/dir/playlist.m3u8', 2, 'full', 3, 12.0, HlsVideoMode::Copy, true],
                [...$head, '-ss', '12.000', '-i', '/media/file.mkv',
                    '-filter_complex', '[0:v:0][0:s:2]overlay[vsub]', ...$burnLayoutTail,
                    '-start_number', '3', ...$segTemplate],
            ];

            yield $label . ': layout conversion to H.264 forces grid keyframes' => [$supported,
                ['/media/file.mkv', 0, '/hls/dir', '/hls/dir/playlist.m3u8', null, 'full', 0, null, HlsVideoMode::H264, true],
                [...$head, '-i', '/media/file.mkv',
                    '-map', '0:v:0?', '-map', '0:a:0?', '-c:v', 'libx264', '-preset', 'veryfast', '-crf', '23',
                    '-pix_fmt', 'yuv420p', ...$gridKeyframes, '-enc_time_base:v', '1:90000', '-fps_mode:v', 'passthrough', '-bsf:v', $setts,
                    '-bsf:a', 'noise=drop=lt(pts*tb\\,0.000000)', '-c:a', 'aac', '-b:a', '192k', '-ac', '2', '-sn',
                    '-copyts', '-muxdelay', '0', '-muxpreload', '0', '-af', 'aresample=async=1',
                    '-f', 'hls', '-hls_time', '0.01', '-hls_list_size', '0',
                    '-hls_flags', 'independent_segments', '-hls_playlist_type', 'event', ...$segTemplate],
            ];


            // A recording whose clock starts far from 0 plays from 0, and its first run keeps the
            // times of its pictures there as an MKV's does.
            yield $label . ': a transport stream whose clock starts far from 0, from the start' => [$supported,
                ['/media/rec.ts', 0, '/hls/dir', '/hls/dir/playlist.m3u8', null, 'full', 0, null, HlsVideoMode::Copy, false, null, new HlsInput(false, 0.0, 40000.0)],
                [...$head, '-i', '/media/rec.ts', ...self::shifted(self::trueTimes($copyTail, $setts, '0.000000')), ...$segTemplate],
            ];

            // A restart seeks the file at its own time, which is the asked time plus the shift.
            yield $label . ': a seek-restart of a file whose clock starts far from 0' => [$supported,
                ['/media/rec.ts', 0, '/hls/dir', '/hls/dir/playlist.m3u8', null, 'full', 12, 10.5, HlsVideoMode::Copy, false, null, new HlsInput(false, 0.0, 40000.0)],
                [...$head, '-noaccurate_seek', '-seek_timestamp', '1', '-ss', '40010.500', '-i', '/media/rec.ts',
                    ...self::shifted($copyTail), '-start_number', '12', ...$segTemplate],
            ];

            yield $label . ': a layout seek-restart of an MKV cut from a longer recording' => [$supported,
                ['/media/cut.mkv', 0, '/hls/dir', '/hls/dir/playlist.m3u8', null, 'full', 12, 10.5, HlsVideoMode::Copy, true, null, new HlsInput(true, 0.0, 600.0)],
                [...$head, '-noaccurate_seek', '-seek_timestamp', '1', '-ss', '610.631', '-i', '/media/cut.mkv',
                    ...self::shifted(self::everyKeyframe($copyTail)), '-start_number', '12', ...$segTemplate],
            ];

            // A re-encode's -ss counts from the file's first time already.
            yield $label . ': a converted seek-restart of a file whose clock starts far from 0' => [$supported,
                ['/media/rec.ts', 0, '/hls/dir', '/hls/dir/playlist.m3u8', 2, 'full', 3, 12.0, HlsVideoMode::Copy, true, null, new HlsInput(false, 0.0, 40000.0)],
                [...$head, '-ss', '12.000', '-i', '/media/rec.ts',
                    '-filter_complex', '[0:v:0][0:s:2]overlay[vsub]', ...self::shifted($burnLayoutTail),
                    '-start_number', '3', ...$segTemplate],
            ];

            // A clock that starts a few frames from 0 is the file's own, as before.
            yield $label . ': a clock near 0 is not shifted' => [$supported,
                ['/media/file.ts', 0, '/hls/dir', '/hls/dir/playlist.m3u8', null, 'full', 12, 10.5, HlsVideoMode::Copy, false, null, new HlsInput(false, 0.0, 0.0)],
                [...$head, '-noaccurate_seek', '-seek_timestamp', '1', '-ss', '10.500', '-i', '/media/file.ts',
                    ...$copyTail, '-start_number', '12', ...$segTemplate],
            ];

            // The film's own track is played when a still picture comes before it.
            yield $label . ': the second video track when the first is a picture' => [$supported,
                ['/media/film.mp4', 0, '/hls/dir', '/hls/dir/playlist.m3u8', null, 'full', 0, null, HlsVideoMode::Copy, false, null, new HlsInput(false, 0.0, 0.0, 1)],
                [...$head, '-discard:v:0', 'all', '-i', '/media/film.mp4', '-map', '0:v:1?', ...array_slice($copyTail, 2), ...$segTemplate],
            ];

            // A restart after a still picture reads the start at full speed and seeks the output: a
            // copy at the decode time of its keyframe, and an encode at its time.
            $fast = static fn(string $until): array => $supported ? ['ffmpeg', '-nostdin', '-readrate', '8.0', '-readrate_initial_burst', $until] : ['ffmpeg', '-nostdin'];
            yield $label . ': a subtitle burned into the second video track' => [$supported,
                ['/media/film.mp4', 0, '/hls/dir', '/hls/dir/playlist.m3u8', 2, 'full', 3, 12.0, HlsVideoMode::Copy, true, null, new HlsInput(false, 0.0, 0.0, 1)],
                [...$fast('52.000'), '-discard:v:0', 'all', '-i', '/media/film.mp4', '-ss', '12.000000', '-output_ts_offset', '12.000000',
                    '-filter_complex', '[0:v:1][0:s:2]overlay[vsub]', ...$burnLayoutTail,
                    '-start_number', '3', ...$segTemplate],
            ];

            yield $label . ': a copied MP4 restart after a still picture' => [$supported,
                ['/media/film.mp4', 0, '/hls/dir', '/hls/dir/playlist.m3u8', null, 'full', 147, 590.595, HlsVideoMode::Copy, true, new HlsMp4Run(590.6, 590.595, '0.01', false, 0.0, 585.59), new HlsInput(false, 0.0, 0.0, 1)],
                [...$fast('625.590'), '-discard:v:0', 'all', '-i', '/media/film.mp4', '-ss', '585.590000', '-output_ts_offset', '585.590000',
                    '-map', '0:v:1?', ...self::trueTimes(array_slice(self::everyKeyframe($copyTail), 2), null, '590.595000'), '-start_number', '147', ...$segTemplate],
            ];

            yield $label . ': a copied restart after a still picture without a layout' => [$supported,
                ['/media/film.mov', 0, '/hls/dir', '/hls/dir/playlist.m3u8', null, 'full', 150, 590.595, HlsVideoMode::Copy, false, null, new HlsInput(false, 0.0, 0.0, 1)],
                [...$fast('630.345'), '-discard:v:0', 'all', '-i', '/media/film.mov', '-ss', '590.345000', '-output_ts_offset', '590.345000',
                    '-map', '0:v:1?', ...array_slice($copyTail, 2), '-start_number', '150', ...$segTemplate],
            ];

            // A file whose video tracks are all pictures plays its sound, with no picture filter.
            yield $label . ': only pictures, from the start of a shifted file' => [$supported,
                ['/media/book.mp4', 0, '/hls/dir', '/hls/dir/playlist.m3u8', null, 'full', 0, null, HlsVideoMode::Copy, false, null, new HlsInput(false, 0.0, 10.0, null)],
                [...$head, '-i', '/media/book.mp4', ...self::shifted(self::trueTimes(array_slice($copyTail, 2), null, '0.000000')), ...$segTemplate],
            ];

            yield $label . ': only pictures, converted' => [$supported,
                ['/media/book.mp4', 0, '/hls/dir', '/hls/dir/playlist.m3u8', null, 'full', 0, null, HlsVideoMode::H264, true, null, new HlsInput(false, 0.0, 0.0, null)],
                [...$head, '-i', '/media/book.mp4',
                    '-map', '0:a:0?', '-c:v', 'libx264', '-preset', 'veryfast', '-crf', '23',
                    '-pix_fmt', 'yuv420p', ...$gridKeyframes, '-c:a', 'aac', '-b:a', '192k', '-ac', '2', '-sn',
                    '-copyts', '-muxdelay', '0', '-muxpreload', '0', '-af', 'aresample=async=1',
                    '-f', 'hls', '-hls_time', '0.01', '-hls_list_size', '0',
                    '-hls_flags', 'independent_segments', '-hls_playlist_type', 'event', ...$segTemplate],
            ];
        }
    }

    /**
     * The same tail with `-start_at_zero` after `-copyts`, which a file whose clock starts far from
     * 0 plays with.
     *
     * @param list<string> $tail
     * @return list<string>
     */
    private static function shifted(array $tail): array
    {
        $at = (int) array_search('-copyts', $tail, true) + 1;

        return [...array_slice($tail, 0, $at), '-start_at_zero', ...array_slice($tail, $at)];
    }

    /**
     * The same tail with the true-time filters of an encode after its pixel format.
     *
     * @param list<string> $tail
     * @return list<string>
     */
    private static function encodedTrueTimes(array $tail, string $video): array
    {
        $at = (int) array_search('yuv420p', $tail, true) + 1;

        return [...array_slice($tail, 0, $at), '-enc_time_base:v', '1:90000', '-fps_mode:v', 'passthrough', '-bsf:v', $video, '-bsf:a', 'noise=drop=lt(pts*tb\\,0.000000)', ...array_slice($tail, $at)];
    }

    /**
     * The same tail with `-hls_time` set to cut at every keyframe.
     *
     * @param list<string> $tail
     * @return list<string>
     */
    private static function everyKeyframe(array $tail, string $cut = '0.01'): array
    {
        $at = (int) array_search('-hls_time', $tail, true) + 1;

        return [...array_slice($tail, 0, $at), $cut, ...array_slice($tail, $at + 1)];
    }

    /**
     * The same tail with the filters that keep the file's own times, right after the copied video.
     *
     * @param list<string> $tail
     * @return list<string>
     */
    private static function trueTimes(array $tail, ?string $video, string $soundFrom): array
    {
        $at = (int) array_search('copy', $tail, true) + 1;

        return [...array_slice($tail, 0, $at), ...($video === null ? [] : ['-bsf:v', $video]), '-bsf:a', 'noise=drop=lt(pts*tb\,' . $soundFrom . ')', ...array_slice($tail, $at)];
    }

    /**
     * A copied H.264 video whose decoding parameters the file holds apart gets them before every
     * keyframe, ahead of the filter that keeps its times, because the player packages each segment
     * on its own and ffmpeg puts them before an IDR picture alone. A converted one needs none, and
     * neither does a file that holds them among its pictures.
     */
    public function testACopiedH264VideoCarriesItsParametersAtEveryKeyframe(): void
    {
        $parameters = 'h264_mp4toannexb,dump_extra=freq=keyframe';
        $filterOf = function (HlsInput $input, HlsVideoMode $mode = HlsVideoMode::Copy, ?float $seek = null, ?HlsMp4Run $mp4Run = null): ?string {
            $argv = $this->builderWithCapabilities(true)->build('/media/file.mkv', 0, '/hls/dir', '/hls/dir/playlist.m3u8', null, 'full', $seek === null ? 0 : 12, $seek, $mode, true, $mp4Run, $input)->argv();
            $at = array_search('-bsf:v', $argv, true);

            return $at === false ? null : $argv[$at + 1];
        };

        self::assertSame($parameters, $filterOf(new HlsInput(true, parametersApart: true), seek: 10.5));
        self::assertStringStartsWith($parameters . ',setts=pts=', (string) $filterOf(new HlsInput(true, parametersApart: true)));
        self::assertStringStartsWith($parameters . ',setts=pts=', (string) $filterOf(new HlsInput(parametersApart: true), mp4Run: new HlsMp4Run(null, 0.0, '0.01', true, 0.0)));
        self::assertNull($filterOf(new HlsInput(true), seek: 10.5));
        self::assertNull($filterOf(new HlsInput(true, parametersApart: true), HlsVideoMode::H264, 10.5));
    }

    public function testBuildAddsInitialBurstOnlyWhenFfmpegSupportsIt(): void
    {
        // ffmpeg exits immediately on an unknown option, so this one is
        // version-gated (>= 6.1) rather than always emitted.
        $args = ['/media/file.mkv', 0, '/hls/dir', '/hls/dir/playlist.m3u8', null, 'full'];

        self::assertStringContainsString(
            '-readrate 8.0 -readrate_initial_burst 40',
            $this->builderWithCapabilities(true)->build(...$args)->render(),
        );
        self::assertStringNotContainsString(
            '-readrate_initial_burst',
            $this->builderWithCapabilities(false)->build(...$args)->render(),
        );
    }

    // build()

    public function testBuildCopiesVideoWithoutSubtitleTrack(): void
    {
        $cmd = $this->builder->build('/media/file.mkv', 0, '/hls/dir', '/hls/dir/playlist.m3u8', null, 'full')->render();

        self::assertStringContainsString('-c:v copy', $cmd);
        // Output segments must carry the source's absolute timestamps and no
        // mpegts mux delay. Subtitle cues live on that timeline and the player
        // places content by segment PTS (hls.sequenceMode=false).
        self::assertStringContainsString('-copyts', $cmd);
        self::assertStringContainsString('-muxdelay 0', $cmd);
        self::assertStringNotContainsString('-avoid_negative_ts', $cmd);
        self::assertStringNotContainsString('-ss', $cmd);
        self::assertStringNotContainsString('-start_number', $cmd);
        // event, not vod: ffmpeg writes a vod playlist only when the encode
        // finishes, which starved the per-request sidecar merge of input.
        self::assertStringContainsString('-hls_playlist_type event', $cmd);
        // Bounded encode speed. Unthrottled -c:v copy saturates the media array
        // and blocks segment serving for the whole encode.
        self::assertStringContainsString('-readrate', $cmd);
    }

    public function testBuildBurnsInSubtitleTrack(): void
    {
        $cmd = $this->builder->build('/media/file.mkv', 0, '/hls/dir', '/hls/dir/playlist.m3u8', 2, 'full')->render();

        self::assertStringContainsString('-c:v libx264', $cmd);
        self::assertStringContainsString('overlay', $cmd);
    }

    public function testBuildUsesSegmentFilenameTemplateWithLiteralPercent(): void
    {
        // escapeshellarg() on Windows replaces '%' with a space, which corrupts
        // ffmpeg's 'seg_%05d.ts' template and makes it reject the whole command
        // ("Invalid segment filename template"). As an argv element the template
        // is itself.
        $cmd = $this->builder->build('/media/file.mkv', 0, '/hls/dir', '/hls/dir/playlist.m3u8', null, 'full');

        self::assertContains(
            '/hls/dir' . DIRECTORY_SEPARATOR . 'seg_%05d.ts',
            $cmd->argv(),
            'The literal %05d must reach ffmpeg unquoted and unmangled.',
        );
    }

    public function testBuildOmitsNoAccurateSeekWithoutSeekTime(): void
    {
        $cmd = $this->builder->build('/media/file.mkv', 0, '/hls/dir', '/hls/dir/playlist.m3u8', null, 'full')->render();

        self::assertStringNotContainsString('-noaccurate_seek', $cmd);
    }

    public function testBuildAddsNoAccurateSeekWithSeekTimeAndCopiedVideo(): void
    {
        // -noaccurate_seek is only needed on the -c:v copy path. Video can
        // only start at the preceding keyframe there, so audio must not be
        // trimmed forward to the requested timestamp or it drifts ahead of
        // video after every seek-restart.
        $cmd = $this->builder->build('/media/file.mkv', 0, '/hls/dir', '/hls/dir/playlist.m3u8', null, 'full', 0, 10.5)->render();

        self::assertStringContainsString('-noaccurate_seek', $cmd);
        self::assertStringContainsString('-ss', $cmd);
        self::assertStringContainsString('10.500', $cmd);
        // A seek-restart preserves the source's real timestamps so Shaka's
        // currentTime maps correctly onto absolute subtitle-cue times.
        // -ss before -i rebases output to ~0 unless -copyts is present.
        self::assertStringContainsString('-copyts', $cmd);
        self::assertStringNotContainsString('-avoid_negative_ts', $cmd);
    }

    public function testBuildOmitsNoAccurateSeekWhenBurningSubtitles(): void
    {
        // Burn-in mode fully re-encodes video, so accurate seek already
        // trims both streams to the same timestamp.
        $cmd = $this->builder->build('/media/file.mkv', 0, '/hls/dir', '/hls/dir/playlist.m3u8', 2, 'full', 0, 10.5)->render();

        self::assertStringNotContainsString('-noaccurate_seek', $cmd);
        self::assertStringContainsString('-ss', $cmd);
    }

    public function testBuildAddsStartNumberWhenPositive(): void
    {
        $cmd = $this->builder->build('/media/file.mkv', 0, '/hls/dir', '/hls/dir/playlist.m3u8', null, 'full', 12)->render();

        self::assertStringContainsString('-start_number 12', $cmd);
    }

    // build() with HlsVideoMode::H264

    /**
     * Proves the H.264 mode re-encodes video instead of passing it through.
     *
     * A browser with no HEVC decoder rejected every variant of an all-x265 library and
     * reported CONTENT_UNSUPPORTED_BY_BROWSER on every title. -c:v copy is free and is
     * still the default. This is what makes the file playable when copy is not an option.
     */
    public function testTheH264ModeReencodesVideoInsteadOfCopyingIt(): void
    {
        $cmd = $this->builder->build('/media/file.mkv', 0, '/hls/dir', '/hls/dir/playlist.m3u8', null, 'full', 0, null, HlsVideoMode::H264)->render();

        self::assertStringContainsString('-c:v libx264', $cmd);
        self::assertStringNotContainsString('-c:v copy', $cmd);
        // yuv420p is required: this path exists mostly for 10-bit sources, and
        // H.264 High 10 is no more playable than the HEVC was.
        self::assertStringContainsString('-pix_fmt yuv420p', $cmd);
        // No overlay filter. This is the plain re-encode, not the burn-in path.
        self::assertStringNotContainsString('overlay', $cmd);
        self::assertStringContainsString('-c:a aac', $cmd);
    }

    /**
     * -noaccurate_seek belongs to -c:v copy alone.
     *
     * A copied video stream can only start at the preceding keyframe, so trimming
     * audio to the requested timestamp drifts the two apart. A re-encode trims both
     * streams to the same point, like the burn-in path, which is why that path is
     * exempt.
     */
    public function testTheH264ModeSeeksAccuratelyLikeTheBurnInPath(): void
    {
        $cmd = $this->builder->build('/media/file.mkv', 0, '/hls/dir', '/hls/dir/playlist.m3u8', null, 'full', 0, 10.5, HlsVideoMode::H264)->render();

        self::assertStringNotContainsString('-noaccurate_seek', $cmd);
        self::assertStringContainsString('-ss 10.500', $cmd);
    }

    /**
     * Burning in subtitles already re-encodes, so asking for uncapped H.264 changes
     * nothing there.
     *
     * Only the uncapped mode. A capped one does change it. See
     * {@see self::testTheCapAppliesWhileBurningSubtitlesIn()}.
     */
    public function testAskingForH264WhileBurningSubtitlesChangesNothing(): void
    {
        $burnOnly = $this->builder->build('/media/file.mkv', 0, '/hls/dir', '/hls/dir/playlist.m3u8', 2, 'full')->argv();
        $burnPlusH264 = $this->builder->build('/media/file.mkv', 0, '/hls/dir', '/hls/dir/playlist.m3u8', 2, 'full', 0, null, HlsVideoMode::H264)->argv();

        self::assertSame($burnOnly, $burnPlusH264);
    }

    /**
     * The viewer's resolution cap has to survive turning a bitmap subtitle track on.
     *
     * The burn-in takes its own branch of build(). If that branch read the subtitle
     * profile and nothing else, consenting to convert at most 720p and then selecting
     * a PGS track would start a full-size encode on the files most likely to need
     * burning (HEVC carrying PGS). The session directory is keyed on the mode, so its
     * name would still promise 720p.
     */
    public function testTheCapAppliesWhileBurningSubtitlesIn(): void
    {
        $argv = $this->builder->build(
            '/media/file.mkv',
            0,
            '/hls/dir',
            '/hls/dir/playlist.m3u8',
            2,
            'full',
            0,
            null,
            HlsVideoMode::H264At720,
        )->argv();

        $filterIndex = array_search('-filter_complex', $argv, true);
        self::assertIsInt($filterIndex);
        self::assertSame('[0:v:0][0:s:2]overlay,scale=-2:min(ih\,720)[vsub]', $argv[$filterIndex + 1]);
    }

    /**
     * Two caps at once: the burn-in preview profile's 480 and whatever the viewer chose.
     * The tighter wins, in both directions. Both settings exist to spend less, so the
     * smaller of them is the only answer that agrees with both.
     *
     * @return iterable<string, array{HlsVideoMode, int}>
     */
    public static function burnPreviewCapCases(): iterable
    {
        yield 'viewer asked for more than the preview profile allows' => [HlsVideoMode::H264At1080, 480];
        yield 'viewer asked for exactly the preview profile' => [HlsVideoMode::H264At480, 480];
        yield 'viewer asked for less than the preview profile' => [HlsVideoMode::H264At720, 480];
        yield 'viewer set no cap at all' => [HlsVideoMode::H264, 480];
        yield 'no conversion asked for, profile still caps' => [HlsVideoMode::Copy, 480];
    }

    #[DataProvider('burnPreviewCapCases')]
    public function testTheBurnPreviewProfileAndTheViewersCapTakeTheTighter(
        HlsVideoMode $mode,
        int $expectedHeight,
    ): void {
        $argv = $this->builder->build(
            '/media/file.mkv',
            0,
            '/hls/dir',
            '/hls/dir/playlist.m3u8',
            2,
            'preview',
            0,
            null,
            $mode,
        )->argv();

        $filterIndex = array_search('-filter_complex', $argv, true);
        self::assertIsInt($filterIndex);
        self::assertSame(
            '[0:v:0][0:s:2]overlay,scale=-2:min(ih\,' . $expectedHeight . ')[vsub]',
            $argv[$filterIndex + 1],
        );
    }

    /**
     * The burn-in preview profile caps rather than resizes.
     *
     * A flat `scale=-2:480` would upscale anything smaller. A 360p source would leave
     * the cheap preview path with more pixels than it went in with. The expression
     * form is the same one the pass-through branch uses.
     */
    public function testTheBurnPreviewProfileDoesNotUpscale(): void
    {
        $argv = $this->builder->build('/media/file.mkv', 0, '/hls/dir', '/hls/dir/playlist.m3u8', 2, 'preview')->argv();

        $filterIndex = array_search('-filter_complex', $argv, true);
        self::assertIsInt($filterIndex);
        self::assertStringContainsString('min(ih\,480)', $argv[$filterIndex + 1]);
    }

    /** A full-profile burn with no conversion cap asked for is left at source size. */
    public function testAFullProfileBurnWithNoCapIsNotScaled(): void
    {
        $argv = $this->builder->build('/media/file.mkv', 0, '/hls/dir', '/hls/dir/playlist.m3u8', 2, 'full')->argv();

        $filterIndex = array_search('-filter_complex', $argv, true);
        self::assertIsInt($filterIndex);
        self::assertSame('[0:v:0][0:s:2]overlay[vsub]', $argv[$filterIndex + 1]);
    }

    /** Omitting the mode is stream copy, argument for argument. */
    public function testTheDefaultModeIsStreamCopyAndTheCommandIsUnchanged(): void
    {
        self::assertSame(
            $this->builder->build('/media/file.mkv', 0, '/hls/dir', '/hls/dir/playlist.m3u8', null, 'full')->argv(),
            $this->builder->build('/media/file.mkv', 0, '/hls/dir', '/hls/dir/playlist.m3u8', null, 'full', 0, null, HlsVideoMode::Copy)->argv(),
        );
    }

    // build() with a capped H.264 mode

    /**
     * The cap is expressed as `min(ih,N)`, not as a flat height.
     *
     * A flat `scale=-2:720` would upscale a 480p source: more pixels to encode, a
     * softer picture than the file already had, and a bigger bill for the machine the
     * cap was chosen to protect. The expression form leaves anything already smaller
     * as it is. The escaped comma is required because the filtergraph parser splits on
     * commas before it looks inside a function call.
     *
     * @return iterable<string, array{HlsVideoMode, int}>
     */
    public static function cappedModes(): iterable
    {
        yield '1080p' => [HlsVideoMode::H264At1080, 1080];
        yield '720p' => [HlsVideoMode::H264At720, 720];
        yield '480p' => [HlsVideoMode::H264At480, 480];
    }

    #[DataProvider('cappedModes')]
    public function testACappedModeScalesToAtMostItsHeight(HlsVideoMode $mode, int $height): void
    {
        $argv = $this->builder->build('/media/file.mkv', 0, '/hls/dir', '/hls/dir/playlist.m3u8', null, 'full', 0, null, $mode)->argv();

        $filterIndex = array_search('-vf', $argv, true);
        self::assertIsInt($filterIndex, 'A capped mode has to carry a scale filter.');
        self::assertSame('scale=-2:min(ih\,' . $height . ')', $argv[$filterIndex + 1]);
        self::assertContains('libx264', $argv);
    }

    /** The uncapped mode leaves the resolution alone. No filter at all. */
    public function testTheUncappedH264ModeAddsNoScaleFilter(): void
    {
        $cmd = $this->builder->build('/media/file.mkv', 0, '/hls/dir', '/hls/dir/playlist.m3u8', null, 'full', 0, null, HlsVideoMode::H264)->render();

        self::assertStringNotContainsString('-vf', $cmd);
        self::assertStringNotContainsString('scale=', $cmd);
    }

    /** A stream copy is never scaled. There is no encoder in that path to scale with. */
    public function testStreamCopyIsNeverScaled(): void
    {
        $cmd = $this->builder->build('/media/file.mkv', 0, '/hls/dir', '/hls/dir/playlist.m3u8', null, 'full', 0, null, HlsVideoMode::Copy)->render();

        self::assertStringNotContainsString('scale=', $cmd);
        self::assertStringContainsString('-c:v copy', $cmd);
    }

    public function testDefaultStartNumberIsZero(): void
    {
        $argv = $this->builder->build('/media/file.mkv', 0, '/hls/dir', '/hls/dir/list.m3u8', null, 'full')->argv();
        self::assertNotContains('-start_number', $argv);
    }

    public function testZeroAndNegativeSeekDoNotEnableInputSeeking(): void
    {
        foreach ([0.0, -1.0] as $seek) {
            $argv = $this->builder->build('/media/file.mkv', 0, '/hls/dir', '/hls/dir/list.m3u8', null, 'full', 0, $seek)->argv();
            self::assertNotContains('-ss', $argv);
            self::assertNotContains('-noaccurate_seek', $argv);
        }
    }
}
