<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Speech;

use App\Core\Files\PageReadEnd;
use App\Core\Files\PageReads;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Process\CommandRunner;
use App\Core\Process\ExternalTool;
use App\Core\Process\ProcessPriority;
use App\Core\Process\ToolPathResolver;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Pipeline\Processors\FfprobeClient;
use App\Streaming\SourceProbe;
use Closure;

/**
 * Reads a video's audio tracks and the speech profile of one of them, through FFmpeg on the
 * machine that runs the task.
 *
 * The read decodes the whole track once with {@see SpeechProfileCommand}, which means reading the
 * whole file, because a video's audio is interleaved with its picture. The values FFmpeg writes
 * arrive as it writes them, about 1.4 MB for each hour of audio, and {@see SpeechProfileEncoder}
 * turns them into the profile's bytes once FFmpeg ends.
 */
class SpeechProfileReader
{
    public function __construct(
        private readonly CommandRunner $runner,
        private readonly ToolPathResolver $toolPaths,
        private readonly FfprobeClient $ffprobe,
        private readonly LanguageUtils $languages,
        private readonly ResultHandler $resultHandler,
        private readonly SourceProbe $sourceProbe,
        private readonly PageReads $pageReads,
    ) {}

    /**
     * The file's audio tracks in the order FFmpeg counts them.
     *
     * @return Result<list<SpeechAudioTrack>>
     */
    public function tracks(string $path): Result
    {
        $streams = $this->ffprobe->audioStreams($path)->log($this->resultHandler, __METHOD__);
        if ($streams->isFailure()) {
            return Result::commandFailure('The audio tracks of ' . LogText::path($path) . ' could not be read.')->withCause($streams)->withCategory(self::category());
        }
        $tracks = [];
        foreach ($streams->getValue() as $index => $stream) {
            $tracks[] = SpeechAudioTrack::fromFfprobeStream($stream, $index, $this->languages);
        }

        return Result::successWithArray($tracks, 'Read ' . count($tracks) . ' audio tracks.', LogLevel::Debug)->withCategory(self::category());
    }

    /**
     * The speech profile of this track of the file. It answers a no-op when `$shouldStop` said
     * yes while FFmpeg ran, and a failure with {@see PageReadEnd::FileMoves} when a task moves the
     * file on Windows, and both end FFmpeg. FFmpeg runs at low priority, so the read gives way to
     * playback and to everything else on the machine.
     *
     * FFmpeg writes a value for each hundredth of a second of the track, from time 0 of the clock the
     * player shows the file on, as it reads,
     * so the values that arrived say how far the read has got, which `$onRead` hears each time
     * more arrive.
     *
     * @param Closure(): bool $shouldStop Asked while FFmpeg runs, as often as it polls.
     * @param (Closure(float): void)|null $onRead Hears how many seconds of the track are read so far.
     * @return Result<SpeechProfile>
     */
    public function read(string $path, SpeechAudioTrack $track, Closure $shouldStop, ?Closure $onRead = null): Result
    {
        $command = SpeechProfileCommand::build($this->toolPaths->commandLine(ExternalTool::Ffmpeg), $path, $track, $this->sourceProbe->read($path)->shift());
        $power = '';
        $moved = false;
        $ran = $this->pageReads->during($path, function (Closure $moves) use ($command, $shouldStop, $onRead, &$power, &$moved): Result {
            return $this->runner->runWatched(
                $command,
                null,
                static function (string $stdout) use (&$power, $onRead): void {
                    $power .= $stdout;
                    if ($onRead !== null) {
                        $onRead(intdiv(strlen($power), SpeechProfileCommand::BYTES_PER_VALUE) / SpeechProfileCommand::VALUES_PER_SECOND);
                    }
                },
                static function () use ($shouldStop, $moves, &$moved): bool {
                    return ($moved = $moves()) || $shouldStop();
                },
                priority: ProcessPriority::Low,
            );
        })->log($this->resultHandler, __METHOD__);
        $this->runner->clearOutput();
        if ($moved) {
            return Result::fileSystemFailure('A task moved ' . LogText::path($path) . ' while its speech was read.', LogLevel::Notice)->withFailureReason(PageReadEnd::FileMoves)->withCategory(self::category());
        }
        if ($ran->isNoOp()) {
            return Result::noOp('The speech profile read of ' . LogText::path($path) . ' was stopped.', LogLevel::Info)->withCategory(self::category());
        }
        if ($ran->isFailure()) {
            return Result::commandFailure('FFmpeg could not read the audio of ' . LogText::path($path) . '.')->withCause($ran)->withCategory(self::category());
        }
        $encoded = SpeechProfileEncoder::encode($power)->log($this->resultHandler, __METHOD__);
        if ($encoded->isFailure()) {
            return $encoded;
        }
        ['bytes' => $bytes, 'topDb' => $topDb] = $encoded->getValue();

        return Result::successWithObject(
            new SpeechProfile($bytes, $topDb, $track, $track->channel()),
            'Read the speech profile of ' . LogText::path($path) . '.',
            LogLevel::Debug,
        )->withCategory(self::category());
    }

    private static function category(): string
    {
        return LogCategory::forClass(self::class);
    }
}
