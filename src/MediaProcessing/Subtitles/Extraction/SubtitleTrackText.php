<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Extraction;

use App\Config\SettingsRegistry;
use App\Core\Files\FolderListing;
use App\Core\Files\TempDirectoryNames;
use App\Core\Logging\LogCategory;
use App\Core\Models\Result;
use App\Core\Process\CommandRunner;
use App\Core\Process\ExternalTool;
use App\Core\Process\ToolPathResolver;
use App\Core\Process\WindowsLongPath;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\TempPathProvider;
use App\MediaProcessing\Subtitles\Extraction\EmbeddedText\EmbeddedTextExtractor;
use App\Streaming\SourceProbe;

/**
 * Reads the text of one subtitle track out of a video, the track named by its place among the
 * video's subtitle tracks, counted from 0, in the format its extension names.
 *
 * It reads the whole track at once, at most {@see SettingsRegistry::EMBEDDED_SUBTITLE_STREAM_MAX_BYTES},
 * so it serves a file nothing has extracted yet, such as a copy that waits in Staged Files, whose
 * tracks the embedded text cache never holds because that cache is keyed by a library file.
 *
 * {@see EmbeddedTextExtractor} reads a track of an MKV as it reads one for that cache, so a cue has the
 * same key in both, and mkvextract gives the header, the styles, and the notes of a WebVTT track,
 * which ffmpeg leaves out. An MKV whose clock starts far from 0, as
 * {@see \App\Streaming\SourceFacts::shift()} tells, such as one cut out of a longer recording, is played
 * from that start, and its subtitles, speech profile, and waveform are read from it, so its track is
 * read from it too, unless the caller asks for the file's own clock to write an edit back. ffmpeg reads
 * a track of any other container, and its own mux of an MP4 writes the times back as it read them.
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
        private readonly EmbeddedTextExtractor $extractor,
        private readonly TempPathProvider $tempPaths,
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
        if (self::isMatroska($path)) {
            return $this->readMatroska($path, $ordinal, $onFileClock);
        }
        $command = $this->toolPaths->commandLine(ExternalTool::Ffmpeg)
            ->with('-nostdin', '-loglevel', 'error')
            ->with('-i', WindowsLongPath::forToolArgument($path))
            ->with('-map', '0:s:' . $ordinal)
            ->with('-f', $muxer, 'pipe:1');
        $ran = $this->commands->run($command, logDebug: false, maxOutputBytes: SettingsRegistry::EMBEDDED_SUBTITLE_STREAM_MAX_BYTES)->log($this->resultHandler, __METHOD__);
        if ($ran->isFailure()) {
            return self::unreadable($ordinal, $ran);
        }

        return Result::successWithString($this->commands->stdout());
    }

    /**
     * Each read has a folder of its own, because the web server answers several requests in one
     * process, and the extractor names its file by the track alone.
     *
     * @return Result<string>
     */
    private function readMatroska(string $path, int $ordinal, bool $onFileClock): Result
    {
        $folder = $this->tempPaths->newWorkDirectory('track-text');
        try {
            $extracted = $this->extractor->extractTrack($path, $ordinal, $folder, $onFileClock)->log($this->resultHandler, __METHOD__);
            if ($extracted->isFailure()) {
                return self::unreadable($ordinal, $extracted);
            }
            $file = $extracted->getValue();
            $bytes = is_file(WindowsLongPath::forPhp($file)) ? (int) @filesize(WindowsLongPath::forPhp($file)) : 0;
            $text = $bytes > SettingsRegistry::EMBEDDED_SUBTITLE_STREAM_MAX_BYTES ? false : @file_get_contents(WindowsLongPath::forPhp($file));

            return $text === false ? self::unreadable($ordinal) : Result::successWithString($text);
        } finally {
            foreach (array_diff(@FolderListing::scan($folder) ?: [], ['.', '..']) as $name) {
                @unlink(WindowsLongPath::forPhp($folder . '/' . $name));
            }
            @rmdir(WindowsLongPath::forPhp($folder));
        }
    }

    /**
     * @param Result<mixed>|null $cause
     * @return Result<never>
     */
    private static function unreadable(int $ordinal, ?Result $cause = null): Result
    {
        return Result::commandFailure('Subtitle ' . ($ordinal + 1) . ' of the video could not be read.')
            ->withCause($cause ?? Result::fileSystemFailure('The extracted track could not be read back.'))
            ->withCategory(LogCategory::forClass(self::class));
    }

    private static function isMatroska(string $path): bool
    {
        return strtolower(TempDirectoryNames::extensionOf($path)) === 'mkv';
    }
}
