<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Extraction
{
    use App\Core\Process\CommandLine;
    use App\Core\Process\ExternalTool;
    use App\Core\Process\ToolPathResolver;

    /** The reader, allowlisted by name. */
    final class FakeEmbeddedSubtitleReader
    {
        public function __construct(private readonly ToolPathResolver $toolPaths) {}

        public function read(string $mkv, string $file): CommandLine
        {
            return $this->toolPaths->commandLine(ExternalTool::MkvExtract)->with('tracks', $mkv, '2:' . $file);
        }
    }

    /** A remux that drops every subtitle track, which reads none. */
    final class DropsSubtitles
    {
        public function __construct(private readonly ToolPathResolver $toolPaths) {}

        public function remux(string $video, string $into): CommandLine
        {
            return $this->toolPaths->commandLine(ExternalTool::Ffmpeg)->with('-i', $video, '-map', '0', '-map', '-0:s', '-c', 'copy', $into);
        }
    }

    /** A task that lists mkvextract among its tools and names "tracks" in another method, which builds no command. */
    final class ListsTools
    {
        public const array TOOLS = [ExternalTool::MkvExtract, ExternalTool::Ffmpeg];

        /** @param array<string, mixed> $row */
        public function tracks(array $row): mixed
        {
            return $row['tracks'] ?? '-c:s';
        }
    }

    /** An audio read with ffmpeg, which names no subtitle stream. */
    final class ReadsAudio
    {
        public function __construct(private readonly ToolPathResolver $toolPaths) {}

        public function audio(string $video, string $file): CommandLine
        {
            return $this->toolPaths->commandLine(ExternalTool::Ffmpeg)->with('-i', $video, '-map', '0:a:0', '-c:a', 'copy', $file);
        }
    }
}

namespace Tools
{
    use App\Core\Process\CommandLine;
    use App\Core\Process\ExternalTool;
    use App\Core\Process\ToolPathResolver;

    /** Code outside the app. */
    final class OutsideTheApp
    {
        public function __construct(private readonly ToolPathResolver $toolPaths) {}

        public function read(string $mkv): CommandLine
        {
            return $this->toolPaths->commandLine(ExternalTool::MkvExtract)->with('tracks', $mkv, '2:out.sup');
        }
    }
}
