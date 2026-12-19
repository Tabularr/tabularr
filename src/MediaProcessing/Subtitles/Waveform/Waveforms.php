<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Waveform;

use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Process\WindowsLongPath;
use App\Core\Utils\MonotonicClock;
use App\Core\Utils\ResultHandler;
use Closure;

/**
 * The waveform the Edit step of Edit Subtitles draws for a video: the one kept for the file as it
 * is now and the audio track the subtitle's language chooses, or one read from it and kept. The
 * track is read from the file each time, which asks ffprobe for the file's tracks, so the choice
 * follows the file and the subtitle.
 *
 * One read serves every page that waits for the same track of the same video. A page that asks
 * for a waveform not kept waits for it, which {@see WaveformReadRequests} records, and the read
 * runs in a process of its own, {@see WaveformReadLauncher}, so the web server answers every
 * other request while FFmpeg reads a long film. The read goes on while any page still waits for
 * it, and stops, with FFmpeg, as soon as none does, so nothing half read is kept. A file that
 * changed while FFmpeg read it is not kept either, because the read may be of the old file, the
 * new one, or both.
 */
class Waveforms
{
    /** The fewest seconds between two progress updates of a read, after the first, which goes at once. */
    public const int PROGRESS_SECONDS = 5;

    /** The fewest seconds between two questions whether a page still waits, while FFmpeg reads. */
    private const float WANTED_SECONDS = 0.25;

    public function __construct(
        private readonly WaveformStore $store,
        private readonly WaveformReader $reader,
        private readonly MonotonicClock $clock,
        private readonly LoggerInterface $logger,
        private readonly ResultHandler $resultHandler,
        private readonly WaveformReadLock $lock,
        private readonly WaveformReadRequests $requests,
    ) {}

    /**
     * The audio track a subtitle in this language draws from the file at this path, with its kept
     * waveform when one is kept for the file as it is now.
     *
     * @param string|null $language The subtitle's language as a two-letter code, or null when it names none.
     * @return Result<WaveformLookup>
     */
    public function lookup(int $mediaFileId, string $path, ?string $language): Result
    {
        $stamp = self::stamp($path);
        if ($stamp === null) {
            return Result::fileNotFoundFailure('The video ' . LogText::path($path) . ' is not there.', LogLevel::Notice)->withCategory(self::category());
        }
        $chosen = $this->reader->trackOf($path, $language)->log($this->resultHandler, __METHOD__);
        if (!$chosen->isSuccess()) {
            $reason = $chosen->getFailureReason();

            return $reason === null
                ? Result::invalidArgumentFailure(ReaderMessage::of($chosen))->withCause($chosen)->withCategory(self::category())
                : Result::invalidArgumentFailure(ReaderMessage::of($chosen))->withFailureReason($reason)->withCause($chosen)->withCategory(self::category());
        }
        $track = $chosen->getValue();

        return Result::successWithObject(
            new WaveformLookup($track, $stamp[0], $stamp[1], $this->kept($mediaFileId, $stamp, $track->index)),
            'Looked for the waveform of media file ' . $mediaFileId . '.',
            LogLevel::Debug,
        )->withCategory(self::category());
    }

    /**
     * Notes that this page waits for the waveform of this audio track of the video at `$path`, and
     * answers whether it does, which it does not when the page stopped waiting before, as a request
     * the server takes after the page's Stop does.
     */
    public function wait(int $mediaFileId, int $audioStream, string $page, string $path): bool
    {
        return $this->requests->wait($mediaFileId, $audioStream, $page, $path);
    }

    /** Whether a process reads this audio track of the media file now. */
    public function isReading(int $mediaFileId, int $audioStream): bool
    {
        return $this->lock->ifFree($mediaFileId, $audioStream, static fn(): bool => false) ?? true;
    }

    /** Notes that this page no longer waits for any waveform of the media file. */
    public function release(int $mediaFileId, string $page): void
    {
        $this->requests->release($mediaFileId, $page, time());
    }

    /** Forgets the pages that wait for this audio track, as when its read could not start. */
    public function forget(int $mediaFileId, int $audioStream): void
    {
        $this->requests->forget($mediaFileId, $audioStream);
    }

    /**
     * How far the read of this audio track has got, for a page that joins it.
     *
     * @return array{read_minutes: int, total_minutes: int|null}
     */
    public function progressOf(int $mediaFileId, int $audioStream): array
    {
        return $this->requests->progressOf($mediaFileId, $audioStream);
    }

    /**
     * Reads the waveform of this audio track for the pages that wait for it, unless another
     * process reads it already. The read keeps going while any page waits, so it outlasts the
     * page that started it, and it reads the track again when a page began to wait just as it
     * stopped.
     *
     * @param Closure(int, int|null): void $onProgress Hears the whole minutes read and the minutes the track plays, or null when the video does not say.
     * @return Result<WaveformReadOutcome>
     */
    public function readWaiting(int $mediaFileId, int $audioStream, Closure $onProgress): Result
    {
        while (true) {
            $outcome = $this->lock->ifFree($mediaFileId, $audioStream, function () use ($mediaFileId, $audioStream, $onProgress): Result {
                $read = $this->readWhileWanted($mediaFileId, $audioStream, $onProgress);
                if (!$read->isSuccess() || !self::stoppedBy($read)) {
                    // The pages that waited hear the end from the caller, so they wait no longer.
                    $this->requests->forget($mediaFileId, $audioStream);
                }

                return $read;
            });
            if ($outcome === null) {
                return Result::successWithObject(WaveformReadOutcome::joined(), 'Another process reads the waveform of media file ' . $mediaFileId . '.', LogLevel::Debug)->withCategory(self::category());
            }
            // A page that began to wait after the read stopped and before the lock was let go
            // found the lock held, so no other read started for it, and this one reads again.
            if (!self::stoppedBy($outcome) || !$this->requests->isWanted($mediaFileId, $audioStream)) {
                return $outcome;
            }
        }
    }

    /** @param Result<WaveformReadOutcome> $read */
    private static function stoppedBy(Result $read): bool
    {
        $outcome = $read->isSuccess() ? $read->getValue() : null;

        return $outcome instanceof WaveformReadOutcome && $outcome->waveform === null && !$outcome->joined;
    }

    /**
     * @param Closure(int, int|null): void $onProgress
     * @return Result<WaveformReadOutcome>
     */
    private function readWhileWanted(int $mediaFileId, int $audioStream, Closure $onProgress): Result
    {
        while (true) {
            $path = $this->requests->pathOf($mediaFileId, $audioStream);
            if ($path === null) {
                return Result::successWithObject(WaveformReadOutcome::stopped(), 'No page waits for the waveform of media file ' . $mediaFileId . '.', LogLevel::Debug)->withCategory(self::category());
            }
            $stamp = self::stamp($path);
            if ($stamp === null) {
                return Result::fileNotFoundFailure('The video ' . LogText::path($path) . ' is not there.', LogLevel::Notice)->withCategory(self::category());
            }
            // Another process may have read it since the page asked.
            $kept = $this->kept($mediaFileId, $stamp, $audioStream);
            if ($kept !== null) {
                return Result::successWithObject(WaveformReadOutcome::read($kept), 'The waveform of media file ' . $mediaFileId . ' is kept.', LogLevel::Debug)->withCategory(self::category());
            }
            $found = $this->reader->trackAt($path, $audioStream)->log($this->resultHandler, __METHOD__);
            if (!$found->isSuccess()) {
                return Result::commandFailure(ReaderMessage::of($found))->withCause($found)->withCategory(self::category());
            }
            $lookup = new WaveformLookup($found->getValue(), $stamp[0], $stamp[1], null);
            $started = $this->clock->now();
            $read = $this->reader->read($path, $lookup->track, $this->stillWanted($mediaFileId, $audioStream), $this->progress($mediaFileId, $lookup, $onProgress))
                ->log($this->resultHandler, __METHOD__);
            if ($read->isNoOp()) {
                // Stopped because no page waited, which the loop asks again in case one came back.
                continue;
            }
            if (!$read->isSuccess()) {
                return Result::commandFailure(ReaderMessage::of($read))->withCause($read)->withCategory(self::category());
            }
            if (self::stamp($path) !== $stamp) {
                return Result::fileSystemFailure('The video ' . LogText::path($path) . ' changed while its waveform was read.', LogLevel::Notice)->withCategory(self::category());
            }
            $waveform = $read->getValue();
            $readMs = (int) round(($this->clock->now() - $started) * 1000);
            $this->logger->debug(sprintf('Read the waveform of %s in %d ms: %.1f minutes of audio track %d.', LogText::path($path), $readMs, strlen($waveform->levels) / WaveformCommand::VALUES_PER_SECOND / 60, $waveform->audioStream), self::category());
            $this->store->save($mediaFileId, $stamp[0], $stamp[1], $waveform, $readMs)->log($this->resultHandler, __METHOD__);

            return Result::successWithObject(WaveformReadOutcome::read($waveform), 'Read the waveform of media file ' . $mediaFileId . '.', LogLevel::Debug)->withCategory(self::category());
        }
    }

    /**
     * The question FFmpeg's watch asks while it reads: a yes ends the read once no page waits.
     *
     * @return Closure(): bool
     */
    private function stillWanted(int $mediaFileId, int $stream): Closure
    {
        $askedAt = null;

        return function () use ($mediaFileId, $stream, &$askedAt): bool {
            $now = $this->clock->now();
            if ($askedAt !== null && $now - $askedAt < self::WANTED_SECONDS) {
                return false;
            }
            $askedAt = $now;

            return !$this->requests->isWanted($mediaFileId, $stream);
        };
    }

    /**
     * Hears the seconds read and passes on the whole minutes when they changed and
     * {@see PROGRESS_SECONDS} passed since the last update, and the first update at once, so a page
     * shows that the read began.
     *
     * @param Closure(int, int|null): void $onProgress
     * @return Closure(float): void
     */
    private function progress(int $mediaFileId, WaveformLookup $lookup, Closure $onProgress): Closure
    {
        $sentAt = null;
        $sentMinutes = -1;
        $seconds = $lookup->track->durationSeconds;
        $total = $seconds === null ? null : (int) ceil($seconds / 60);

        return function (float $readSeconds) use ($mediaFileId, $lookup, $onProgress, $total, &$sentAt, &$sentMinutes): void {
            $minutes = (int) floor($readSeconds / 60);
            if ($total !== null) {
                $minutes = min($minutes, $total);
            }
            $now = $this->clock->now();
            if ($minutes === $sentMinutes || ($sentAt !== null && $now - $sentAt < self::PROGRESS_SECONDS)) {
                return;
            }
            $sentAt = $now;
            $sentMinutes = $minutes;
            $this->requests->progress($mediaFileId, $lookup->track->index, $minutes, $total);
            $onProgress($minutes, $total);
        };
    }

    /**
     * The kept waveform, or null when none is kept or the store cannot be read, which reads the
     * file again.
     *
     * @param array{int, int} $stamp
     */
    private function kept(int $mediaFileId, array $stamp, int $audioStream): ?Waveform
    {
        $found = $this->store->find($mediaFileId, $stamp[0], $stamp[1], $audioStream)->log($this->resultHandler, __METHOD__);
        $waveform = $found->isSuccess() ? $found->getValue() : null;

        return $waveform instanceof Waveform ? $waveform : null;
    }

    /**
     * The file's size and modified time from the drive, or null when it is not there.
     *
     * @return array{int, int}|null
     * @phpstan-impure
     */
    private static function stamp(string $path): ?array
    {
        clearstatcache(true, WindowsLongPath::forPhp($path));
        $size = @filesize(WindowsLongPath::forPhp($path));
        $mtime = @filemtime(WindowsLongPath::forPhp($path));

        return $size === false || $mtime === false ? null : [$size, $mtime];
    }

    private static function category(): string
    {
        return LogCategory::forClass(self::class);
    }
}
