<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Speech;

use App\Core\Files\PageReadEnd;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Models\WorkStops;
use App\Core\Process\WindowsLongPath;
use App\Core\Utils\MonotonicClock;
use App\Core\Utils\ResultHandler;
use Closure;

/**
 * Reads the speech profile of the video one ask names and keeps it.
 *
 * The file must be the one the last library scan recorded, by its size and modified time, before
 * the read and after it, so a profile is never kept for a file the store would not give it back
 * for, nor for a file replaced while FFmpeg read it. The audio track comes
 * from {@see SpeechTrackChooser} with the film's original language from
 * {@see SpeechOriginalLanguage}. A file it cannot read keeps its ask with the reason, and a read
 * that is stopped, by its caller or by a time limit, leaves the ask as it was, for the next run. Each read's time is kept with the
 * profile and written to the debug log.
 */
class SpeechProfileFileRead
{
    public function __construct(
        private readonly SpeechProfileReader $reader,
        private readonly SpeechOriginalLanguage $originalLanguage,
        private readonly SpeechProfileStore $store,
        private readonly SpeechProfileAsks $asks,
        private readonly MonotonicClock $clock,
        private readonly LoggerInterface $logger,
        private readonly ResultHandler $resultHandler,
    ) {}

    /**
     * Reads the profile this ask names.
     *
     * @param Closure(): bool $shouldStop Asked while FFmpeg runs; a yes ends the read and leaves the ask waiting.
     * @param (Closure(float, float|null): void)|null $onRead Hears how many seconds of the chosen track
     *        FFmpeg has read so far, and how long the track plays, or null when its container does not say.
     * @return Result<SpeechProfileRead>
     */
    public function read(SpeechProfileAsk $ask, Closure $shouldStop, ?Closure $onRead = null): Result
    {
        if ($ask->filePath === null) {
            $done = $this->asks->done($ask)->log($this->resultHandler, __METHOD__);

            return $done->isFailure() ? $done : Result::successWithObject(new SpeechProfileRead(SpeechProfileRead::GONE), '', LogLevel::Debug);
        }
        $path = $ask->filePath;
        $notAsScanned = self::notAsScanned($ask, $path);
        if ($notAsScanned !== null) {
            return $this->refuse($ask, $notAsScanned);
        }

        $tracks = $this->reader->tracks($path)->log($this->resultHandler, __METHOD__);
        if ($tracks->isFailure()) {
            if (WorkStops::in($tracks) !== null) {
                return $tracks;
            }
            return $this->refuse($ask, SpeechProfileRefusal::ReadFailed);
        }
        $original = $this->originalLanguage->of($ask->mediaFileId)->log($this->resultHandler, __METHOD__);
        $choice = SpeechTrackChooser::choose(
            $tracks->getValue(),
            $original->isSuccess() ? $original->getValue() : null,
            $ask->subtitleLanguage,
            $ask->audioStream,
        );
        if ($choice->track === null) {
            return $this->refuse($ask, SpeechProfileRefusal::ofChoice($choice));
        }

        $started = $this->clock->now();
        $track = $choice->track;
        $profile = $this->reader->read(
            $path,
            $track,
            $shouldStop,
            $onRead === null ? null : static fn(float $seconds) => $onRead($seconds, $track->durationSeconds),
        )->log($this->resultHandler, __METHOD__);
        if ($profile->isNoOp()) {
            return Result::successWithObject(new SpeechProfileRead(SpeechProfileRead::STOPPED), '', LogLevel::Debug);
        }
        if ($profile->isFailure()) {
            if (WorkStops::in($profile) !== null) {
                return $profile;
            }
            // A file that a task moved while FFmpeg read it is sound, and the next scan records where it is.
            return $this->refuse($ask, $profile->getFailureReason() === PageReadEnd::FileMoves ? SpeechProfileRefusal::FileChanged : SpeechProfileRefusal::ReadFailed);
        }
        $notAsScanned = self::notAsScanned($ask, $path);
        if ($notAsScanned !== null) {
            // The file was replaced, edited, or deleted while FFmpeg read it, so the speech read may
            // be of the old file, the new one, or both, and the next scan records the new file.
            return $this->refuse($ask, $notAsScanned);
        }
        $read = $profile->getValue();
        $readMs = (int) round(($this->clock->now() - $started) * 1000);
        $this->logger->debug(sprintf(
            'Read the speech profile of %s in %d ms: %.1f minutes of audio track %d (%s, %s, %s, %s), chosen by %s.',
            LogText::path($path),
            $readMs,
            $read->seconds() / 60,
            $choice->track->index,
            $choice->track->codec,
            $choice->track->layout === '' ? $choice->track->channels . ' channels' : $choice->track->layout,
            $choice->track->language ?? 'no language',
            $read->channel->value,
            $choice->reason->value,
        ), LogCategory::forClass(self::class));

        $saved = $this->store->save($ask->mediaFileId, $ask->fileSize, $ask->fileMtime, $read, $choice, $readMs)->log($this->resultHandler, __METHOD__);
        if ($saved->isFailure()) {
            return $saved;
        }
        $done = $this->asks->done($ask)->log($this->resultHandler, __METHOD__);
        if ($done->isFailure()) {
            return $done;
        }

        return Result::successWithObject(new SpeechProfileRead(SpeechProfileRead::READ, null, $readMs, $read->seconds()), '', LogLevel::Debug);
    }

    /**
     * Why the file is not the one the last library scan recorded, or null when it still is, by its
     * size and modified time, which it reads from the drive each time. A file that is not there is
     * told apart from a changed one, because the two send a person to different places.
     *
     * @phpstan-impure
     */
    private static function notAsScanned(SpeechProfileAsk $ask, string $path): ?SpeechProfileRefusal
    {
        clearstatcache(true, WindowsLongPath::forPhp($path));
        if (!is_file(WindowsLongPath::forPhp($path))) {
            return SpeechProfileRefusal::FileMissing;
        }

        return filesize(WindowsLongPath::forPhp($path)) === $ask->fileSize && filemtime(WindowsLongPath::forPhp($path)) === $ask->fileMtime
            ? null
            : SpeechProfileRefusal::FileChanged;
    }

    /**
     * Keeps the ask with the reason no profile was read.
     *
     * @return Result<SpeechProfileRead>
     */
    private function refuse(SpeechProfileAsk $ask, SpeechProfileRefusal $refusal): Result
    {
        $refused = $this->asks->refuse($ask, $refusal)->log($this->resultHandler, __METHOD__);

        return $refused->isFailure() ? $refused : Result::successWithObject(new SpeechProfileRead(SpeechProfileRead::REFUSED, $refusal), '', LogLevel::Debug);
    }
}
