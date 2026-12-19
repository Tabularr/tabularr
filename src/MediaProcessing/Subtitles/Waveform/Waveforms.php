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
 * One read serves every page that waits for the same track of the same video. The request that
 * finds no read running reads the track while any page still waits for it, which
 * {@see WaveformReadRequests} records, and a request that finds one running joins it and hears how
 * far it got. The read goes on after its own page stopped waiting while another page still waits,
 * and stops, with FFmpeg, as soon as none does, so nothing half read is kept. A file that changed
 * while FFmpeg read it is not kept either, because the read may be of the old file, the new one, or
 * both.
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
     * Notes that this page waits for the waveform the lookup found not kept, and reads it when no
     * other request reads it already. A read keeps going while any page waits for it, so it may
     * outlast its own page, and it reads the track again when a page began to wait just as it
     * stopped.
     *
     * @param Closure(int, int|null): void $onProgress Hears the whole minutes read and the minutes the track plays, or null when the video does not say.
     * @return Result<WaveformReadOutcome>
     */
    public function readFor(int $mediaFileId, string $path, WaveformLookup $lookup, string $page, Closure $onProgress): Result
    {
        $stream = $lookup->track->index;
        $this->requests->wait($mediaFileId, $stream, $page);
        while (true) {
            $outcome = $this->lock->ifFree($mediaFileId, $stream, function () use ($mediaFileId, $path, $lookup, $stream, $onProgress): Result {
                // The request goes on when its own page leaves, because another page may still wait.
                $abort = ignore_user_abort(true);
                try {
                    $read = $this->readWhileWanted($mediaFileId, $path, $lookup, $onProgress);
                } finally {
                    ignore_user_abort((bool) $abort);
                }
                if (!$read->isSuccess() || !self::stoppedBy($read)) {
                    // The pages that waited hear the end from the caller, so they wait no longer.
                    $this->requests->forget($mediaFileId, $stream);
                }

                return $read;
            });
            if ($outcome === null) {
                return Result::successWithObject(WaveformReadOutcome::joined(), 'Joined the waveform read of media file ' . $mediaFileId . '.', LogLevel::Debug)->withCategory(self::category());
            }
            // A page that began to wait after the read stopped and before the lock was let go
            // found the lock held and waits for this read, so it reads again.
            if (!self::stoppedBy($outcome) || !$this->requests->isWanted($mediaFileId, $stream)) {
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

    /** Notes that this page waits for the waveform of this audio track, before it reads or joins a read. */
    public function wait(int $mediaFileId, int $audioStream, string $page): void
    {
        $this->requests->wait($mediaFileId, $audioStream, $page);
    }

    /** Notes that this page no longer waits for any waveform of the media file. */
    public function release(int $mediaFileId, string $page): void
    {
        $this->requests->release($mediaFileId, $page);
    }

    /**
     * How far the read of this track has got, for a page that joins it.
     *
     * @return array{read_minutes: int, total_minutes: int|null}
     */
    public function progressOf(int $mediaFileId, int $audioStream): array
    {
        return $this->requests->progressOf($mediaFileId, $audioStream);
    }

    /**
     * @param Closure(int, int|null): void $onProgress
     * @return Result<WaveformReadOutcome>
     */
    private function readWhileWanted(int $mediaFileId, string $path, WaveformLookup $lookup, Closure $onProgress): Result
    {
        $stream = $lookup->track->index;
        $stamp = [$lookup->fileSize, $lookup->fileMtime];
        while (true) {
            // Another request may have read it between the lookup and the lock.
            $kept = $this->kept($mediaFileId, $stamp, $stream);
            if ($kept !== null) {
                return Result::successWithObject(WaveformReadOutcome::read($kept), 'The waveform of media file ' . $mediaFileId . ' is kept.', LogLevel::Debug)->withCategory(self::category());
            }
            if (!$this->requests->isWanted($mediaFileId, $stream)) {
                return Result::successWithObject(WaveformReadOutcome::stopped(), 'No page waits for the waveform of media file ' . $mediaFileId . '.', LogLevel::Debug)->withCategory(self::category());
            }
            $started = $this->clock->now();
            $read = $this->reader->read($path, $lookup->track, $this->stillWanted($mediaFileId, $stream), $this->progress($mediaFileId, $lookup, $onProgress))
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
