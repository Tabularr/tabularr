<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Editing;

use App\Core\Files\FileTransfer;
use App\Core\Files\OutputTempPathProvider;
use App\Core\Files\TempDirectoryNames;
use App\Core\Files\TransferOptions;
use App\Core\Logging\LogChannel;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Process\WindowsLongPath;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Subtitles\Cues\EditedCue;
use App\MediaProcessing\Subtitles\Extraction\SubtitleTrackText;
use App\MediaProcessing\Subtitles\Inventory\SubtitleFormat;

/**
 * Writes the cues a person left in the Edit step into the text of a video's subtitle tracks, each in
 * a file the mux of the new video reads. Edit Embedded Subtitles writes them for a video of the
 * library and Edit Subtitle Tracks in Staged Files for a copy that waits, so a track is read, edited,
 * and written alike in both.
 *
 * A track is read as the step read it. The step shows its cues on the clock the player shows, so for
 * a video whose clock starts far from 0 they are written on the video's own clock, where the track
 * keeps them. A video that shows one cue at a time gets the cues {@see OneCueAtATime} gives it, and
 * no video gets a cue that ends before it starts, which {@see withEnds()} ends where it starts.
 */
final readonly class EditedTrackWriter
{
    public function __construct(
        private SubtitleTrackText      $trackText,
        private SubtitleCueEditor      $cueEditor,
        private OutputTempPathProvider $outputTempPaths,
        private FileTransfer           $fileTransfer,
        private LoggerInterface        $logger,
        private ResultHandler          $resultHandler,
    ) {}

    /**
     * The tracks whose text the person changed, with each track that is not written named apart, so the
     * run can say why. `$outputFor` is the video whose output folder takes
     * the files for the mux, and a dry run writes no file.
     *
     * @param list<EditedTrack> $tracks
     * @return Result<WrittenTracks>
     */
    public function write(string $video, string $outputFor, array $tracks, bool $dryRun): Result
    {
        $written = new WrittenTracks();
        $oneAtATime = OneCueAtATime::isShownBy(TempDirectoryNames::extensionOf($video));
        foreach ($tracks as $track) {
            if (!SubtitleFormat::fromExtension($track->format)->canEdit()) {
                $written = $written->withUnwritable($track);
                continue;
            }
            // A cue with no text is written in no file, so the report does not count it.
            $cues = $oneAtATime
                ? OneCueAtATime::of($track->cues)
                : count(array_filter($track->cues, static fn(EditedCue $cue): bool => $cue->hasText()));
            $text = $this->editedText($video, $track, $oneAtATime);
            if ($text->isFailure()) {
                $this->release($written);

                return $text;
            }
            if (!$text->getValue()['changed']) {
                $written = $written->withSame($track);
                continue;
            }
            if ($dryRun) {
                $written = $written->withTrack($track->rewrite, null, $cues);
                continue;
            }
            $path = $this->writeFile($outputFor, $track, $text->getValue()['bytes']);
            if ($path->isFailure()) {
                $this->release($written);

                return $path;
            }
            $written = $written->withTrack($track->rewrite->withContent($path->getValue()), $path->getValue(), $cues);
        }

        return Result::successWithObject($written, 'Edited subtitle tracks written for the mux.', LogLevel::Debug)->withCategory(LogChannel::SUBTITLE_PLAN);
    }

    /** Removes the files written for the mux, once it read them. */
    public function release(WrittenTracks $written): void
    {
        foreach ($written->paths as $path) {
            if (is_file(WindowsLongPath::forPhp($path)) && !@unlink(WindowsLongPath::forPhp($path))) {
                $this->logger->notice('Could not remove an edited subtitle track written for the mux: ' . LogText::path($path), LogChannel::SUBTITLE_PLAN);
            }
            $this->outputTempPaths->release($path);
        }
    }

    /**
     * The track's text with the person's cues, and whether it differs from the text the track holds.
     *
     * @return Result<array{bytes: string, changed: bool}>
     */
    private function editedText(string $video, EditedTrack $track, bool $oneAtATime): Result
    {
        $name = 'track.' . $track->format;
        $text = $this->trackText->read($video, $track->ordinal, $track->format)->log($this->resultHandler, __METHOD__);
        if ($text->isFailure()) {
            return Result::commandFailure("Could not read a subtitle track of the video\nsubtitle track " . ($track->ordinal + 1))->withCause($text);
        }
        $cues = $track->cues;
        $shiftMs = $this->trackText->shiftMs($video);
        if ($shiftMs !== 0) {
            $shown = $text->getValue();
            $text = $this->trackText->read($video, $track->ordinal, $track->format, onFileClock: true)->log($this->resultHandler, __METHOD__);
            if ($text->isFailure()) {
                return Result::commandFailure("Could not read a subtitle track of the video\nsubtitle track " . ($track->ordinal + 1))->withCause($text);
            }
            $onFileClock = $this->cueEditor->onFileClock($shown, $text->getValue(), $name, $cues, $shiftMs)->log($this->resultHandler, __METHOD__);
            if ($onFileClock->isFailure()) {
                return self::notWritten($track, $onFileClock);
            }
            $cues = $onFileClock->getValue();
        }
        $written = $this->cueEditor->write($text->getValue(), $name, $cues)->log($this->resultHandler, __METHOD__);
        if ($written->isFailure()) {
            return self::notWritten($track, $written);
        }
        // Cues the person left alone are compared before any is shortened or joined, so a track
        // nobody edited stays as it is.
        $stored = self::withEnds($oneAtATime ? OneCueAtATime::of($cues)->cues : $cues, $track->format);
        if ($written->getValue()['changed'] && $stored !== $cues) {
            $written = $this->cueEditor->write($text->getValue(), $name, $stored)->log($this->resultHandler, __METHOD__);
            if ($written->isFailure()) {
                return self::notWritten($track, $written);
            }
        }
        ['bytes' => $bytes, 'changed' => $changed] = $written->getValue();

        return Result::successWithArray(['bytes' => $bytes, 'changed' => $changed && $bytes !== $text->getValue()]);
    }

    /**
     * The cues with no end before its start. A track holds how long a cue shows, which is never less
     * than nothing: mkvmerge leaves such a cue out without a word, and FFmpeg shows it until the next
     * cue or refuses the whole video. mkvmerge also leaves out an SRT cue that shows for no time, and
     * FFmpeg leaves out the last one of an MP4, so an SRT cue shows for at least a thousandth of a
     * second, which keeps its text in the track.
     *
     * @param list<EditedCue> $cues
     * @return list<EditedCue>
     */
    private static function withEnds(array $cues, string $format): array
    {
        $least = SubtitleFormat::fromExtension($format) === SubtitleFormat::Srt ? 1 : 0;

        return array_map(
            static fn(EditedCue $cue): EditedCue => $cue->endMs >= $cue->startMs + $least ? $cue : new EditedCue($cue->startMs, $cue->startMs + $least, $cue->text, $cue->from),
            $cues,
        );
    }

    /**
     * @param Result<mixed> $cause
     * @return Result<never>
     */
    private static function notWritten(EditedTrack $track, Result $cause): Result
    {
        return Result::commandFailure("Could not write the edited cues of a subtitle track\nsubtitle track " . ($track->ordinal + 1))->withCause($cause);
    }

    /**
     * Writes a track's edited text to a file the mux reads, among the outputs of `$outputFor`, so it is
     * written in the folder the new video is.
     *
     * @return Result<string>
     */
    private function writeFile(string $outputFor, EditedTrack $track, string $bytes): Result
    {
        $path = $this->outputTempPaths->forSource($outputFor, $track->format, outputBytes: strlen($bytes))->log($this->resultHandler, __METHOD__);
        if ($path->isFailure()) {
            return Result::fileSystemFailure('Could not find a place for the edited subtitle track')->withCause($path);
        }
        $written = $this->fileTransfer->writeFile($path->getValue(), $bytes, TransferOptions::labeled('edit-subtitle-track'))->log($this->resultHandler, __METHOD__);
        if ($written->isFailure()) {
            $this->outputTempPaths->release($path->getValue());

            return Result::fileSystemFailure('Could not write the edited subtitle track')->withCause($written);
        }

        return $path;
    }
}
