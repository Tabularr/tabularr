<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Process;

use App\Core\Process\CommandLine;
use App\Core\Process\ExternalTool;
use App\Core\Process\ToolInputFormats;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Every ffmpeg and ffprobe that is started is given the formats it may read a file as, and the ones
 * that go on to open other files are not among them.
 */
final class ToolInputFormatsTest extends TestCase
{
    private const string MEDIA = ToolInputFormats::MEDIA . ',image2';

    /** @return iterable<string, array{list<string>, list<string>}> */
    public static function commands(): iterable
    {
        yield 'one input' => [
            ['ffmpeg', '-y', '-sseof', '-1', '-i', '/media/a.mkv', '-c', 'copy', '-f', 'matroska', 'out.mkv'],
            ['ffmpeg', '-y', '-sseof', '-1', '-format_whitelist', self::MEDIA, '-i', '/media/a.mkv', '-c', 'copy', '-f', 'matroska', 'out.mkv'],
        ];
        yield 'an input whose format is stated, then one whose is not' => [
            ['ffmpeg', '-f', 'lavfi', '-i', 'anoisesrc', '-i', 'a.mka', 'o.mka'],
            ['ffmpeg', '-f', 'lavfi', '-i', 'anoisesrc', '-format_whitelist', self::MEDIA, '-i', 'a.mka', 'o.mka'],
        ];
        yield 'an input whose list is stated' => [
            ['ffmpeg', '-format_whitelist', 'hls', '-i', 'a.m3u8', 'o.mkv'],
            ['ffmpeg', '-format_whitelist', 'hls', '-i', 'a.m3u8', 'o.mkv'],
        ];
        yield 'a pipe and a URL' => [
            ['ffmpeg', '-i', 'pipe:0', '-i', '-', '-i', 'http://127.0.0.1/a', 'o.mkv'],
            ['ffmpeg', '-i', 'pipe:0', '-i', '-', '-i', 'http://127.0.0.1/a', 'o.mkv'],
        ];
        yield 'no input' => [['ffmpeg', '-hide_banner', '-h', 'long'], ['ffmpeg', '-hide_banner', '-h', 'long']];
        yield 'a trailing option with no value' => [['ffmpeg', '-i'], ['ffmpeg', '-i']];
        yield 'ffprobe' => [
            ['ffprobe', '-v', 'error', '-of', 'json', '/media/a.mkv'],
            ['ffprobe', '-format_whitelist', ToolInputFormats::MEDIA, '-v', 'error', '-of', 'json', '/media/a.mkv'],
        ];
        yield 'ffprobe whose format is stated' => [['ffprobe', '-f', 'hls', 'a.m3u8'], ['ffprobe', '-f', 'hls', 'a.m3u8']];
        yield 'another program' => [['mkvmerge', '-i', 'a.mkv'], ['mkvmerge', '-i', 'a.mkv']];
    }

    /**
     * @param non-empty-list<string> $command
     * @param list<string> $expected
     */
    #[DataProvider('commands')]
    public function testTheStartedCommandNamesTheFormats(array $command, array $expected): void
    {
        $line = CommandLine::fromPrefix($command);

        self::assertSame($expected, $line->spawnArgv(false));
        self::assertSame($expected, $line->spawnArgv(true));
        self::assertSame($command, $line->argv(), 'The log keeps the command as it was built.');
    }

    /** A command that embeds subtitles has one input for each, and Windows takes 32,767 characters. */
    public function testACommandWithAHundredSubtitlesStaysWithinWindowsOwnLimit(): void
    {
        $line = CommandLine::create('ffmpeg')->with('-i', 'a.mp4');
        for ($track = 0; $track < 100; $track++) {
            $line = $line->with('-i', $track . '.srt');
        }

        self::assertLessThan(20000, strlen(implode(' ', $line->spawnArgv(true))));
    }

    /**
     * ffmpeg reads the pictures beside a VobSub index as MPEG, and it holds that read to the same
     * list, so a list that names VobSub without MPEG refuses every index.
     */
    public function testEachListThatReadsAVobSubIndexAlsoReadsItsPictures(): void
    {
        foreach (['a.idx', 'a.sub', 'a.mkv'] as $input) {
            $list = explode(',', ToolInputFormats::limit(ExternalTool::Ffmpeg, ['ffmpeg', '-i', $input])[2]);

            self::assertContains('vobsub', $list, $input);
            self::assertContains('mpeg', $list, $input);
        }
    }

    /** @return iterable<string, array{string}> */
    public static function formatsThatOpenOthers(): iterable
    {
        foreach (['hls', 'dash', 'imf', 'concat', 'avisynth', 'vapoursynth', 'webm_dash_manifest', 'sdp', 'rtsp', 'libopenmpt', 'libgme'] as $format) {
            yield $format => [$format];
        }
    }

    #[DataProvider('formatsThatOpenOthers')]
    public function testAFormatThatOpensWhatAFileNamesIsNotAmongThem(string $format): void
    {
        foreach (['ffmpeg' => ['-i', 'a.mkv', '-i', 'a.srt'], 'ffprobe' => ['a.mkv']] as $tool => $arguments) {
            foreach (ToolInputFormats::limit(ExternalTool::from($tool), [$tool, ...$arguments]) as $argument) {
                self::assertNotContains($format, explode(',', $argument));
            }
        }
    }
}
