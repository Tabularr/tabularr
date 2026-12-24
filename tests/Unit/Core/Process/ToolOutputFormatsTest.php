<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Process;

use App\Core\Process\CommandLine;
use App\Core\Process\ToolInputFormats;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Every FFmpeg and mkvmerge that writes a file under a waiting name, which ends in `.tabularr-part`, is
 * told the format the file's own extension names, as each would have chosen it from that extension,
 * so an output is the same file under a waiting name as under its own name. An M4V is told the MP4
 * muxer, which holds what FFmpeg's own choice for the name refuses. A file named as the value
 * of another option, and every output whose format the command states, are left as they are.
 */
final class ToolOutputFormatsTest extends TestCase
{
    private const string MEDIA = ToolInputFormats::MEDIA . ',image2';

    private const string DIR = '/media/Movies/Movie (2020)/.tmp/';

    /** @return iterable<string, array{list<string>, list<string>}> */
    public static function commands(): iterable
    {
        $in = ['-format_whitelist', self::MEDIA, '-i', '/media/a.mkv'];
        yield 'a remux to Matroska' => [
            ['ffmpeg', '-y', '-i', '/media/a.mkv', '-map', '0', '-c', 'copy', self::DIR . '.a.a1b2c3d4.mkv.tabularr-part'],
            ['ffmpeg', '-y', ...$in, '-map', '0', '-c', 'copy', '-f', 'matroska', self::DIR . '.a.a1b2c3d4.mkv.tabularr-part'],
        ];
        yield 'a subtitle file' => [
            ['ffmpeg', '-i', '/media/a.mkv', '-map', '0:s:0', self::DIR . '.a.a1b2c3d4.srt.tabularr-part'],
            ['ffmpeg', ...$in, '-map', '0:s:0', '-f', 'srt', self::DIR . '.a.a1b2c3d4.srt.tabularr-part'],
        ];
        // FFmpeg would choose its iPod muxer for the name, which refuses H.265.
        yield 'an M4V, with its extension in capitals' => [
            ['ffmpeg', '-i', '/media/a.mkv', self::DIR . '.a.a1b2c3d4.M4V.tabularr-part'],
            ['ffmpeg', ...$in, '-f', 'mp4', self::DIR . '.a.a1b2c3d4.M4V.tabularr-part'],
        ];
        yield 'an output after a flag' => [
            ['ffmpeg', '-i', '/media/a.mkv', '-shortest', self::DIR . '.a.a1b2c3d4.mp4.tabularr-part'],
            ['ffmpeg', ...$in, '-shortest', '-f', 'mp4', self::DIR . '.a.a1b2c3d4.mp4.tabularr-part'],
        ];
        yield 'an output after a map that leaves a track out' => [
            ['ffmpeg', '-i', '/media/a.mkv', '-map', '0', '-map', '-0:2', self::DIR . '.a.a1b2c3d4.mp4.tabularr-part'],
            ['ffmpeg', ...$in, '-map', '0', '-map', '-0:2', '-f', 'mp4', self::DIR . '.a.a1b2c3d4.mp4.tabularr-part'],
        ];
        yield 'an output whose format is stated' => [
            ['ffmpeg', '-i', '/media/a.mkv', '-f', 'mp4', self::DIR . '.a.a1b2c3d4.m4v.tabularr-part'],
            ['ffmpeg', ...$in, '-f', 'mp4', self::DIR . '.a.a1b2c3d4.m4v.tabularr-part'],
        ];
        yield 'Blu-ray\'s transport stream' => [
            ['ffmpeg', '-i', '/media/a.mkv', '-c', 'copy', self::DIR . '.a.a1b2c3d4.m2ts.tabularr-part'],
            ['ffmpeg', ...$in, '-c', 'copy', '-f', 'mpegts', '-mpegts_m2ts_mode', '1', self::DIR . '.a.a1b2c3d4.m2ts.tabularr-part'],
        ];
        yield 'the splitter\'s segments and their list' => [
            ['ffmpeg', '-i', '/media/a.mkv', '-f', 'segment', '-segment_list', self::DIR . '.a.a1b2c3d4_segments.csv.tabularr-part',
                '-segment_list_type', 'csv', '-c', 'copy', self::DIR . '.a.a1b2c3d4_%03d.mkv.tabularr-part'],
            ['ffmpeg', ...$in, '-f', 'segment', '-segment_list', self::DIR . '.a.a1b2c3d4_segments.csv.tabularr-part',
                '-segment_list_type', 'csv', '-c', 'copy', '-segment_format', 'matroska', self::DIR . '.a.a1b2c3d4_%03d.mkv.tabularr-part'],
        ];
        yield 'segments of an M4V' => [
            ['ffmpeg', '-i', '/media/a.m4v', '-f', 'segment', '-c', 'copy', self::DIR . '.a.a1b2c3d4_%03d.m4v.tabularr-part'],
            ['ffmpeg', '-format_whitelist', self::MEDIA, '-i', '/media/a.m4v', '-f', 'segment', '-c', 'copy', '-segment_format', 'mp4', self::DIR . '.a.a1b2c3d4_%03d.m4v.tabularr-part'],
        ];
        yield 'segments of a Blu-ray transport stream' => [
            ['ffmpeg', '-i', '/media/a.mkv', '-f', 'segment', '-c', 'copy', self::DIR . '.a.a1b2c3d4_%03d.m2ts.tabularr-part'],
            ['ffmpeg', ...$in, '-f', 'segment', '-c', 'copy', '-segment_format', 'mpegts', '-segment_format_options', 'mpegts_m2ts_mode=1',
                self::DIR . '.a.a1b2c3d4_%03d.m2ts.tabularr-part'],
        ];
        yield 'a picture copied out' => [
            ['ffmpeg', '-y', '-i', '/media/a.mkv', '-map', '0:3', '-c', 'copy', '-frames:v', '1', '-f', 'image2', self::DIR . '.a.a1b2c3d4.mkv.cover0.jpg.tabularr-part'],
            ['ffmpeg', '-y', ...$in, '-map', '0:3', '-c', 'copy', '-frames:v', '1', '-f', 'image2', self::DIR . '.a.a1b2c3d4.mkv.cover0.jpg.tabularr-part'],
        ];
        yield 'a picture encoded' => [
            ['ffmpeg', '-i', '/media/a.mkv', '-frames:v', '1', self::DIR . '.a.a1b2c3d4.png.tabularr-part'],
            ['ffmpeg', ...$in, '-frames:v', '1', '-f', 'image2', '-c:v', 'png', self::DIR . '.a.a1b2c3d4.png.tabularr-part'],
        ];
        yield 'a waiting file attached, which is no output' => [
            ['ffmpeg', '-i', '/media/a.mkv', '-attach', self::DIR . '.a.cover0.jpg.tabularr-part', '-c', 'copy', '-f', 'matroska', self::DIR . '.a.a1b2c3d4.mkv.tabularr-part'],
            ['ffmpeg', ...$in, '-attach', self::DIR . '.a.cover0.jpg.tabularr-part', '-c', 'copy', '-f', 'matroska', self::DIR . '.a.a1b2c3d4.mkv.tabularr-part'],
        ];
        yield 'two outputs' => [
            ['ffmpeg', '-i', '/media/a.mkv', '-map', '0:v', self::DIR . '.a.a1b2c3d4.mkv.tabularr-part', '-map', '0:a', self::DIR . '.a.b1b2c3d4.flac.tabularr-part'],
            ['ffmpeg', ...$in, '-map', '0:v', '-f', 'matroska', self::DIR . '.a.a1b2c3d4.mkv.tabularr-part', '-map', '0:a', '-f', 'flac', self::DIR . '.a.b1b2c3d4.flac.tabularr-part'],
        ];
        yield 'a waiting file read' => [
            ['ffmpeg', '-i', self::DIR . '.a.a1b2c3d4.srt.tabularr-part', '-f', 'webvtt', 'pipe:1'],
            ['ffmpeg', '-format_whitelist', 'ass,srt,webvtt,microdvd,sami,sup,subviewer,subviewer1,mpl2,mpsub,jacosub,pjs,realtext,stl,aqtitle,vplayer,lrc,vobsub,mpeg',
                '-i', self::DIR . '.a.a1b2c3d4.srt.tabularr-part', '-f', 'webvtt', 'pipe:1'],
        ];
        yield 'an output under its own name' => [
            ['ffmpeg', '-i', '/media/a.mkv', '/media/b.mkv'],
            ['ffmpeg', ...$in, '/media/b.mkv'],
        ];
        yield 'an M4V under its own name' => [
            ['ffmpeg', '-i', '/media/a.m4v', '-metadata', 'title=a.m4v', '-map', '0', '/media/b.m4v'],
            ['ffmpeg', '-format_whitelist', self::MEDIA, '-i', '/media/a.m4v', '-metadata', 'title=a.m4v', '-map', '0', '-f', 'mp4', '/media/b.m4v'],
        ];
        yield 'an extension FFmpeg writes no file of' => [
            ['ffmpeg', '-i', '/media/a.mkv', self::DIR . '.a.a1b2c3d4.divx.tabularr-part'],
            ['ffmpeg', ...$in, self::DIR . '.a.a1b2c3d4.divx.tabularr-part'],
        ];
        yield 'mkvmerge writing Matroska' => [
            ['mkvmerge', '-o', self::DIR . '.a.a1b2c3d4.mkv.tabularr-part', '/media/a.mkv'],
            ['mkvmerge', '-o', self::DIR . '.a.a1b2c3d4.mkv.tabularr-part', '/media/a.mkv'],
        ];
        yield 'mkvmerge writing WebM' => [
            ['mkvmerge', '-q', '-o', self::DIR . '.a.a1b2c3d4.webm.tabularr-part', '/media/a.webm'],
            ['mkvmerge', '-q', '--webm', '-o', self::DIR . '.a.a1b2c3d4.webm.tabularr-part', '/media/a.webm'],
        ];
        yield 'mkvmerge told WebM already' => [
            ['mkvmerge', '--webm', '-o', self::DIR . '.a.a1b2c3d4.webm.tabularr-part', '/media/a.webm'],
            ['mkvmerge', '--webm', '-o', self::DIR . '.a.a1b2c3d4.webm.tabularr-part', '/media/a.webm'],
        ];
    }

    /**
     * @param non-empty-list<string> $command
     * @param list<string> $expected
     */
    #[DataProvider('commands')]
    public function testTheStartedCommandStatesTheFormatOfEachWaitingOutput(array $command, array $expected): void
    {
        $line = CommandLine::fromPrefix($command);

        self::assertSame($expected, $line->spawnArgv(false));
        self::assertSame($command, $line->argv(), 'The log keeps the command as it was built.');
    }
}
