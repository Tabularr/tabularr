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
use App\Streaming\SourceProbe;

/**
 * Reads the text of one subtitle track out of a video with ffmpeg, the track named by its place
 * among the video's subtitle tracks, counted from 0, in the format its extension names.
 *
 * It reads the whole track at once, at most {@see SettingsRegistry::EMBEDDED_SUBTITLE_STREAM_MAX_BYTES},
 * so it serves a file nothing has extracted yet, such as a copy that waits in Staged Files, whose
 * tracks the embedded text cache never holds because that cache is keyed by a library file.
 *
 * A track of an MKV is read with `-copyts`, so its times are the ones the file holds, as mkvextract
 * writes them and as mkvmerge and the ffmpeg mux of an MKV write them back, and an edit that changes
 * no time moves no cue. Without it ffmpeg takes the file's first time off every cue, which is not 0
 * when an audio track starts before the video, as an AAC track with encoder delay does. An MKV whose
 * clock starts far from 0, as {@see \App\Streaming\SourceFacts::shift()} tells, such as one cut out
 * of a longer recording, is played from that start, and its subtitles, speech profile, and waveform
 * are read from it, so its track is read from it too with `-start_at_zero`, unless the caller asks
 * for the file's own clock to write an edit back. A track of an MP4 is read as ffmpeg's own mux of
 * an MP4 writes it back.
 */
class SubtitleTrackText
{
    /** The ffmpeg muxer that writes a track as each text format, by the format's extension. */
    public const array FORMATS = ['srt' => 'srt', 'ass' => 'ass', 'ssa' => 'ass', 'vtt' => 'webvtt'];

    public function __construct(
        private readonly CommandRunner    $commands,
        private readonly ToolPathResolver $toolPaths,
        private readonly ResultHandler    $resultHandler,
        private readonly SourceProbe      $sourceProbe,
    ) {}

    /** Whether a track can be read as the format of this extension. */
    public static function reads(string $format): bool
    {
        return isset(self::FORMATS[strtolower($format)]);
    }

    /**
     * The milliseconds {@see read()} takes off every time of the video at `$path`: the start of an
     * MKV whose clock starts far from 0, and 0 for any other video.
     */
    public function shiftMs(string $path): int
    {
        return self::isMatroska($path) ? (int) round($this->sourceProbe->read($path)->shift() * 1000) : 0;
    }

    /**
     * The text of subtitle track `$ordinal` of the video at `$path`, as `$format` writes it, on the
     * clock the player shows the video on, or on the file's own clock with `$onFileClock`.
     *
     * @return Result<string>
     */
    public function read(string $path, int $ordinal, string $format, bool $onFileClock = false): Result
    {
        $muxer = self::FORMATS[strtolower($format)] ?? null;
        if ($muxer === null || $ordinal < 0) {
            return Result::invalidArgumentFailure('A subtitle track in the .' . $format . ' format cannot be read.')
                ->withCategory(LogCategory::forClass(self::class));
        }
        $matroska = self::isMatroska($path);
        $command = $this->toolPaths->commandLine(ExternalTool::Ffmpeg)
            ->with('-nostdin', '-loglevel', 'error')
            ->withWhen($matroska, '-copyts')
            ->withWhen($matroska && !$onFileClock && $this->shiftMs($path) !== 0, '-start_at_zero')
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

    private static function isMatroska(string $path): bool
    {
        return strtolower(pathinfo($path, PATHINFO_EXTENSION)) === 'mkv';
    }
}
