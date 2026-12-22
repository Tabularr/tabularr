<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Extraction;

use App\Core\Process\CommandLine;
use App\Core\Process\ExternalTool;
use App\Core\Process\ToolPathResolver;

/** A new extractor beside the reader, which every way of building a subtitle read fails. */
final class NewSubtitleExtractor
{
    public function __construct(private readonly ToolPathResolver $toolPaths) {}

    public function withMkvextract(string $mkv, string $file): CommandLine
    {
        return $this->toolPaths->commandLine(ExternalTool::MkvExtract)->with('tracks', $mkv, '2:' . $file);
    }
}

final class NewSubtitlePipe
{
    public function __construct(private readonly ToolPathResolver $toolPaths) {}

    public function withFfmpeg(string $video, int $ordinal): CommandLine
    {
        return $this->toolPaths->commandLine(ExternalTool::Ffmpeg)->with('-i', $video, '-map', '0:s:' . $ordinal, '-f', 'webvtt', 'pipe:1');
    }
}

final class NewSubtitleCopy
{
    public function __construct(private readonly ToolPathResolver $toolPaths) {}

    public function withACodecOption(string $video, int $stream, string $file): CommandLine
    {
        return $this->toolPaths->commandLine(ExternalTool::Ffmpeg)->with('-i', $video, '-map', '0:' . $stream, '-c:s', 'copy', $file);
    }
}

final class NewSubtitleMuxer
{
    public function __construct(private readonly ToolPathResolver $toolPaths) {}

    public function withAMuxer(string $video, string $file): CommandLine
    {
        return $this->toolPaths->commandLine(ExternalTool::Ffmpeg)->with('-i', $video, '-f', 'srt', $file);
    }
}

final class NewSubtitleMkvmergeCopy
{
    public function __construct(private readonly ToolPathResolver $toolPaths) {}

    public function withMkvmerge(string $video, string $into): CommandLine
    {
        return $this->toolPaths->commandLine(ExternalTool::MkvMerge)->with('-o', $into, '-D', '-A', '--subtitle-tracks', '2', $video);
    }
}

final class NewSubtitleOverlay
{
    public function __construct(private readonly ToolPathResolver $toolPaths) {}

    public function withAFilter(string $video, int $ordinal): CommandLine
    {
        return $this->toolPaths->commandLine(ExternalTool::Ffmpeg)->with('-i', $video, '-filter_complex', '[0:v:0][0:s:' . $ordinal . ']overlay', 'out.mkv');
    }
}
