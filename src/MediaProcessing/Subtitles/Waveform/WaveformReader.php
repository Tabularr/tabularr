<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Waveform;

use App\Core\Logging\LogCategory;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Process\CommandRunner;
use App\Core\Process\ExternalTool;
use App\Core\Process\ProcessPriority;
use App\Core\Process\ToolPathResolver;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Subtitles\Speech\SpeechAudioTrack;
use App\MediaProcessing\Subtitles\Speech\SpeechProfileReader;
use App\Streaming\SourceProbe;
use Closure;

/**
 * Reads the waveform of a video's main audio track through FFmpeg, at low priority, so the read
 * gives way to playback and to everything else on the machine.
 *
 * The main track is the one the container marks as default, or the first when none is, because
 * that is the track a player starts with. The read decodes the whole track once, which means
 * reading the whole file, because a video's audio is interleaved with its picture: measured on a
 * lab machine with two processors, 1 to 4 seconds for a 22-minute episode, 9 seconds for a
 * two-hour film, and up to 93 seconds for a three-hour film of 8.5 GB with DTS-HD Master Audio.
 */
class WaveformReader
{
    public function __construct(
        private readonly CommandRunner $runner,
        private readonly ToolPathResolver $toolPaths,
        private readonly SpeechProfileReader $tracks,
        private readonly SourceProbe $sourceProbe,
        private readonly ResultHandler $resultHandler,
    ) {}

    /**
     * The waveform of the file's main audio track. It answers a no-op when `$shouldStop` said yes
     * while FFmpeg ran, which ends FFmpeg.
     *
     * @param Closure(): bool $shouldStop Asked while FFmpeg runs, as often as it polls.
     * @return Result<Waveform>
     */
    public function read(string $path, Closure $shouldStop): Result
    {
        $tracks = $this->tracks->tracks($path)->log($this->resultHandler, __METHOD__);
        if ($tracks->isFailure()) {
            return Result::commandFailure('The audio tracks of ' . LogText::path($path) . ' could not be read.')->withCause($tracks)->withCategory(self::category());
        }
        $track = self::mainTrack($tracks->getValue());
        if ($track === null) {
            return Result::invalidArgumentFailure('The video has no audio track to draw.')->withCategory(self::category());
        }
        $encoder = new WaveformEncoder();
        $command = WaveformCommand::build($this->toolPaths->commandLine(ExternalTool::Ffmpeg), $path, $track, $this->sourceProbe->read($path)->shift());
        $ran = $this->runner->runWatched(
            $command,
            null,
            static function (string $stdout) use ($encoder): void {
                $encoder->add($stdout);
            },
            $shouldStop,
            priority: ProcessPriority::Low,
        )->log($this->resultHandler, __METHOD__);
        $this->runner->clearOutput();
        if ($ran->isNoOp()) {
            return Result::noOp('The waveform read of ' . LogText::path($path) . ' was stopped.', LogLevel::Info)->withCategory(self::category());
        }
        if ($ran->isFailure() || $encoder->bytes() === '') {
            return Result::commandFailure('FFmpeg could not read the audio of ' . LogText::path($path) . '.')->withCause($ran)->withCategory(self::category());
        }

        return Result::successWithObject(new Waveform($encoder->bytes(), $track->index), 'Read the waveform of ' . LogText::path($path) . '.', LogLevel::Debug)
            ->withCategory(self::category());
    }

    /**
     * The track a player starts with: the one marked default, or the first.
     *
     * @param list<SpeechAudioTrack> $tracks
     */
    public static function mainTrack(array $tracks): ?SpeechAudioTrack
    {
        foreach ($tracks as $track) {
            if ($track->isDefault) {
                return $track;
            }
        }

        return $tracks[0] ?? null;
    }

    private static function category(): string
    {
        return LogCategory::forClass(self::class);
    }
}
