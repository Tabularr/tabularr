<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Process;

use App\Core\Process\CommandLine;
use App\Core\Process\ExternalTool;
use App\Core\Process\ToolDataOutput;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Which commands write data to stdout, read from the command and from the bytes. */
final class ToolDataOutputTest extends TestCase
{
    /** @return iterable<string, array{ExternalTool, list<string>, bool}> */
    public static function mediaCommands(): iterable
    {
        yield 'raw sound' => [ExternalTool::Ffmpeg, ['-i', 'a.mkv', '-f', 'f32le', 'pipe:1'], true];
        yield 'a picture' => [ExternalTool::Ffmpeg, ['-i', 'a.flac', '-f', 'image2pipe', '-'], true];
        yield 'a subtitle track' => [ExternalTool::Ffmpeg, ['-i', 'a.mkv', '-f', 'srt', 'pipe:'], true];
        yield 'no named format' => [ExternalTool::Ffmpeg, ['-i', 'a.mkv', '/dev/stdout'], true];
        yield 'a measurement that writes nothing' => [ExternalTool::Ffmpeg, ['-i', 'a.mkv', '-af', 'ebur128', '-f', 'null', '-'], false];
        yield 'sound beside a measurement' => [ExternalTool::Ffmpeg, ['-i', 'a.mkv', '-f', 'null', '-', '-f', 's16le', 'pipe:1'], true];
        yield 'stdin as the input' => [ExternalTool::Ffmpeg, ['-f', 'f32le', '-i', '-', 'out.flac'], false];
        yield 'progress lines' => [ExternalTool::Ffmpeg, ['-i', 'a.mkv', '-progress', 'pipe:1', 'out.mkv'], false];
        yield 'a file' => [ExternalTool::Ffmpeg, ['-i', 'a.mkv', '-f', 'mp4', 'out.mp4'], false];
        yield 'another tool' => [ExternalTool::MkvMerge, ['-o', 'out.mkv', '-'], false];
    }

    /** @param list<string> $arguments */
    #[DataProvider('mediaCommands')]
    public function testAnFfmpegOutputToStdoutIsContent(ExternalTool $tool, array $arguments, bool $expected): void
    {
        $command = CommandLine::forTool($tool, $tool->value)->withAll($arguments);

        self::assertSame($expected, ToolDataOutput::writesMedia($command));
        self::assertSame($expected, ToolDataOutput::isContent($command, 'plain text'));
    }

    /** @return iterable<string, array{string, bool}> */
    public static function bytes(): iterable
    {
        yield 'nothing' => ['', false];
        yield 'text with tabs, line ends, and a color' => ["\tone\r\n\x1B[31mtwo\x1B[0m\f\v\x08", false];
        yield 'a file name that is not UTF-8' => ["Caf\xE9.mkv", false];
        yield 'a zero byte' => ["RIFF\x00", true];
        yield 'the start of a PNG' => ["\x89PNG\r\n\x1A\n", true];
    }

    #[DataProvider('bytes')]
    public function testTheBytesOfAnUnknownProgramSayWhetherTheyAreContent(string $stdout, bool $expected): void
    {
        self::assertSame($expected, ToolDataOutput::isContent(CommandLine::create('my-tool'), $stdout));
    }

    /** @return iterable<string, array{ExternalTool, list<string>, bool}> */
    public static function descriptions(): iterable
    {
        yield 'MediaInfo' => [ExternalTool::MediaInfo, ['--Output=JSON', 'a.mkv'], true];
        yield 'ffprobe' => [ExternalTool::Ffprobe, ['-of', 'json', 'a.mkv'], true];
        yield 'mkvmerge -J' => [ExternalTool::MkvMerge, ['-J', 'a.mkv'], true];
        yield 'mkvmerge with its JSON format' => [ExternalTool::MkvMerge, ['-i', '-F', 'json', 'a.mkv'], true];
        yield 'mkvmerge in words' => [ExternalTool::MkvMerge, ['-i', 'a.mkv'], false];
        yield 'mkvmerge writing a file' => [ExternalTool::MkvMerge, ['-o', 'b.mkv', 'a.mkv'], false];
        yield 'ffmpeg' => [ExternalTool::Ffmpeg, ['-i', 'a.mkv', 'b.mkv'], false];
    }

    /** @param list<string> $arguments */
    #[DataProvider('descriptions')]
    public function testADescriptionOfAFileIsNamedByItsCommand(ExternalTool $tool, array $arguments, bool $expected): void
    {
        self::assertSame($expected, ToolDataOutput::isDescription(CommandLine::forTool($tool, $tool->value)->withAll($arguments)));
    }
}
