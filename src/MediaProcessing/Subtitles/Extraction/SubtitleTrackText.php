<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Extraction;

use App\Config\SettingsRegistry;
use App\Core\Logging\LogCategory;
use App\Core\Models\Result;
use App\Core\Process\CommandRunner;
use App\Core\Process\ExternalTool;
use App\Core\Process\ToolPathResolver;
use App\Core\Process\WindowsLongPath;
use App\Core\Utils\ResultHandler;

/**
 * Reads the text of one subtitle track out of a video with ffmpeg, the track named by its place
 * among the video's subtitle tracks, counted from 0, in the format its extension names.
 *
 * It reads the whole track at once, at most {@see SettingsRegistry::EMBEDDED_SUBTITLE_STREAM_MAX_BYTES},
 * so it serves a file nothing has extracted yet, such as a copy that waits in Staged Files, whose
 * tracks the embedded text cache never holds because that cache is keyed by a library file.
 */
class SubtitleTrackText
{
    /** The ffmpeg muxer that writes a track as each text format, by the format's extension. */
    public const array FORMATS = ['srt' => 'srt', 'ass' => 'ass', 'ssa' => 'ass', 'vtt' => 'webvtt'];

    public function __construct(
        private readonly CommandRunner    $commands,
        private readonly ToolPathResolver $toolPaths,
        private readonly ResultHandler    $resultHandler,
    ) {}

    /** Whether a track can be read as the format of this extension. */
    public static function reads(string $format): bool
    {
        return isset(self::FORMATS[strtolower($format)]);
    }

    /**
     * The text of subtitle track `$ordinal` of the video at `$path`, as `$format` writes it.
     *
     * @return Result<string>
     */
    public function read(string $path, int $ordinal, string $format): Result
    {
        $muxer = self::FORMATS[strtolower($format)] ?? null;
        if ($muxer === null || $ordinal < 0) {
            return Result::invalidArgumentFailure('A subtitle track in the .' . $format . ' format cannot be read.')
                ->withCategory(LogCategory::forClass(self::class));
        }
        $command = $this->toolPaths->commandLine(ExternalTool::Ffmpeg)
            ->with('-nostdin', '-loglevel', 'error')
            ->with('-i', WindowsLongPath::forToolArgument($path))
            ->with('-map', '0:s:' . $ordinal)
            ->with('-f', $muxer, 'pipe:1');
        $ran = $this->commands->run($command, logDebug: false, maxOutputBytes: SettingsRegistry::EMBEDDED_SUBTITLE_STREAM_MAX_BYTES)->log($this->resultHandler, __METHOD__);
        if ($ran->isFailure()) {
            return Result::commandFailure('Subtitle ' . ($ordinal + 1) . ' of the video could not be read.')
                ->withCause($ran)
                ->withCategory(LogCategory::forClass(self::class));
        }

        return Result::successWithString($this->commands->stdout());
    }
}
