<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Extraction;

use App\Core\Process\CommandLine;
use App\Core\Process\ExternalTool;
use App\Core\Process\ToolPathResolver;

/** A codec option with a stream specifier, which ffmpeg reads as the codec of the first subtitle stream. */
final class ExtractorWithAStreamSpecifier
{
    public function __construct(private readonly ToolPathResolver $toolPaths) {}

    public function read(string $video, int $stream, string $file): CommandLine
    {
        return $this->toolPaths->commandLine(ExternalTool::Ffmpeg)->with('-i', $video, '-map', '0:' . $stream, '-c:s:0', 'srt', $file);
    }
}

/** A subtitle selector inside an interpolated string. */
final class ExtractorWithAnInterpolatedSelector
{
    public function __construct(private readonly ToolPathResolver $toolPaths) {}

    public function read(string $video, int $ordinal, string $file): CommandLine
    {
        return $this->toolPaths->commandLine(ExternalTool::Ffmpeg)->with('-i', $video, '-map', "0:s:{$ordinal}", $file);
    }
}

/** mkvextract's mode named by a constant of the class. */
final class ExtractorWithAConstant
{
    private const string MODE = 'tracks';

    public function __construct(private readonly ToolPathResolver $toolPaths) {}

    public function read(string $mkv, string $file): CommandLine
    {
        return $this->toolPaths->commandLine(ExternalTool::MkvExtract)->with(self::MODE, $mkv, '2:' . $file);
    }
}

/** The tool made in one method and the read added in another. */
final class ExtractorBuiltInTwoMethods
{
    public function __construct(private readonly ToolPathResolver $toolPaths) {}

    public function read(string $mkv, string $file): CommandLine
    {
        return $this->extract()->with('tracks', $mkv, '2:' . $file);
    }

    private function extract(): CommandLine
    {
        return $this->toolPaths->commandLine(ExternalTool::MkvExtract);
    }
}

/** mkvmerge's long options that leave out the video and the audio. */
final class ExtractorWithMkvmergesLongOptions
{
    public function __construct(private readonly ToolPathResolver $toolPaths) {}

    public function copy(string $video, string $into): CommandLine
    {
        return $this->toolPaths->commandLine(ExternalTool::MkvMerge)->with('-o', $into, '--no-video', '--no-audio', '--subtitle-tracks', '2', $video);
    }
}

/** A subtitle selector of a second input. */
final class ExtractorOfASecondInput
{
    public function __construct(private readonly ToolPathResolver $toolPaths) {}

    public function read(string $audio, string $video, string $file): CommandLine
    {
        return $this->toolPaths->commandLine(ExternalTool::Ffmpeg)->with('-i', $audio, '-i', $video, '-map', '1:s:0', '-f', 'srt', $file);
    }
}
