<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Waveform;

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
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Subtitles\Speech\SpeechAudioTrack;
use App\MediaProcessing\Subtitles\Speech\SpeechProfileReader;
use App\MediaProcessing\Subtitles\Speech\SpeechProfileRefusal;
use App\Streaming\SourceProbe;
use Closure;

/**
 * Reads the waveform of one of a video's audio tracks through FFmpeg, at low priority, so the read
 * gives way to playback and to everything else on the machine.
 *
 * The track drawn is the one in the subtitle's language, because that is the speech the cues are
 * timed to, and a film whose default track is a dub in another language would otherwise draw the
 * dub. A video with no track in that language draws the one its container marks as default, which
 * is the track a player starts with, or the first when none is marked. The read decodes the whole track once, which means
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
        private readonly PageReads $pageReads,
    ) {}

    /**
     * The audio track a waveform of this file draws for a subtitle in this language, read from the
     * file's tracks.
     *
     * @param string|null $language The subtitle's language as a two-letter code, or null when it names none.
     * @return Result<SpeechAudioTrack>
     */
    public function trackOf(string $path, ?string $language): Result
    {
        $tracks = $this->tracks->tracks($path)->log($this->resultHandler, __METHOD__);
        if ($tracks->isFailure()) {
            return Result::commandFailure('The audio tracks of ' . LogText::path($path) . ' could not be read.')->withCause($tracks)->withCategory(self::category());
        }
        $track = self::trackFor($tracks->getValue(), $language);
        if ($track === null) {
            // A page says this in its own words, which the reason tells it to.
            return Result::invalidArgumentFailure('The video has no audio track to draw.')->withFailureReason(SpeechProfileRefusal::NoAudio)->withCategory(self::category());
        }

        return Result::successWithObject($track, 'Chose audio track ' . $track->index . ' of ' . LogText::path($path) . '.', LogLevel::Debug)->withCategory(self::category());
    }

    /**
     * The audio track at this place among the file's audio tracks, which a page chose before the
     * read began, read from the file's tracks again.
     *
     * @return Result<SpeechAudioTrack>
     */
    public function trackAt(string $path, int $index): Result
    {
        $tracks = $this->tracks->tracks($path)->log($this->resultHandler, __METHOD__);
        if ($tracks->isFailure()) {
            return Result::commandFailure('The audio tracks of ' . LogText::path($path) . ' could not be read.')->withCause($tracks)->withCategory(self::category());
        }
        foreach ($tracks->getValue() as $track) {
            if ($track->index === $index) {
                return Result::successWithObject($track, 'Found audio track ' . $index . ' of ' . LogText::path($path) . '.', LogLevel::Debug)->withCategory(self::category());
            }
        }

        return Result::fileNotFoundFailure('The video ' . LogText::path($path) . ' has no audio track ' . $index . ' any longer.', LogLevel::Notice)->withCategory(self::category());
    }

    /**
     * The waveform of this audio track of the file. It answers a no-op when `$shouldStop` said yes
     * while FFmpeg ran, and a failure when a task moves the file on Windows, and both end FFmpeg. FFmpeg writes a value for each hundredth of a second
     * from time 0 as it reads, so the values that arrived say how far the read has got, which
     * `$onRead` hears each time more arrive.
     *
     * @param Closure(): bool $shouldStop Asked while FFmpeg runs, as often as it polls.
     * @param (Closure(float): void)|null $onRead Hears how many seconds of the track are read so far.
     * @return Result<Waveform>
     */
    public function read(string $path, SpeechAudioTrack $track, Closure $shouldStop, ?Closure $onRead = null): Result
    {
        $encoder = new WaveformEncoder();
        $command = WaveformCommand::build($this->toolPaths->commandLine(ExternalTool::Ffmpeg), $path, $track, $this->sourceProbe->read($path)->shift());
        $moved = false;
        $ran = $this->pageReads->during($path, function (Closure $moves) use ($command, $encoder, $shouldStop, $onRead, &$moved): Result {
            return $this->runner->runWatched(
                $command,
                null,
                static function (string $stdout) use ($encoder, $onRead): void {
                    $encoder->add($stdout);
                    if ($onRead !== null) {
                        $onRead(strlen($encoder->bytes()) / WaveformCommand::VALUES_PER_SECOND);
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
            return Result::fileSystemFailure('A task moved ' . LogText::path($path) . ' while its sound was read.', LogLevel::Notice)->withFailureReason(PageReadEnd::FileMoves)->withCategory(self::category());
        }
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
     * The track to draw for a subtitle in this language: a track in the language that is not a
     * commentary or a description, the one of them marked default first, else the track marked
     * default, else the first.
     *
     * @param list<SpeechAudioTrack> $tracks
     * @param string|null $language The subtitle's language as a two-letter code, or null when it names none.
     */
    public static function trackFor(array $tracks, ?string $language): ?SpeechAudioTrack
    {
        $code = strtoupper(trim((string) $language));
        $inLanguage = $code === '' ? [] : array_values(array_filter(
            $tracks,
            static fn(SpeechAudioTrack $track): bool => $track->language === $code && !$track->isNarration(),
        ));

        return self::defaultOrFirst($inLanguage) ?? self::defaultOrFirst($tracks);
    }

    /** @param list<SpeechAudioTrack> $tracks */
    private static function defaultOrFirst(array $tracks): ?SpeechAudioTrack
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
