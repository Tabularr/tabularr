<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Waveform;

use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Process\WindowsLongPath;
use App\Core\Utils\MonotonicClock;
use App\Core\Utils\ResultHandler;
use Closure;

/**
 * The waveform the Edit step of Edit Subtitles draws for a video: the one kept for the file as it
 * is now, or one read from it and kept.
 *
 * Two pages that ask for the same video at once read it once, because a read holds a lock named
 * after the media file in the data root's runtime folder, and the second asks the store again
 * when it gets the lock. A file that changed while FFmpeg read it is not kept, because the read
 * may be of the old file, the new one, or both.
 */
class Waveforms
{
    public function __construct(
        private readonly WaveformStore $store,
        private readonly WaveformReader $reader,
        private readonly MonotonicClock $clock,
        private readonly LoggerInterface $logger,
        private readonly ResultHandler $resultHandler,
        private readonly WaveformReadLock $lock,
    ) {}

    /**
     * The waveform of this media file at this path.
     *
     * @param Closure(): bool $shouldStop Asked while FFmpeg runs; a yes ends the read and keeps nothing.
     * @return Result<Waveform>
     */
    public function of(int $mediaFileId, string $path, Closure $shouldStop): Result
    {
        $stamp = self::stamp($path);
        if ($stamp === null) {
            return Result::fileNotFoundFailure('The video ' . LogText::path($path) . ' is not there.', LogLevel::Notice)->withCategory(self::category());
        }
        $kept = $this->kept($mediaFileId, $stamp);
        if ($kept !== null) {
            return $kept;
        }

        return $this->lock->whileReading($mediaFileId, function () use ($mediaFileId, $path, $stamp, $shouldStop): Result {
            // Another page may have read it while this one waited for the lock.
            $kept = $this->kept($mediaFileId, $stamp);
            if ($kept !== null) {
                return $kept;
            }
            $started = $this->clock->now();
            $read = $this->reader->read($path, $shouldStop)->log($this->resultHandler, __METHOD__);
            if (!$read->isSuccess()) {
                return $read;
            }
            if (self::stamp($path) !== $stamp) {
                return Result::fileSystemFailure('The video ' . LogText::path($path) . ' changed while its waveform was read.', LogLevel::Notice)->withCategory(self::category());
            }
            $waveform = $read->getValue();
            $readMs = (int) round(($this->clock->now() - $started) * 1000);
            $this->logger->debug(sprintf('Read the waveform of %s in %d ms: %.1f minutes of audio track %d.', LogText::path($path), $readMs, strlen($waveform->levels) / WaveformCommand::VALUES_PER_SECOND / 60, $waveform->audioStream), self::category());
            $this->store->save($mediaFileId, $stamp[0], $stamp[1], $waveform, $readMs)->log($this->resultHandler, __METHOD__);

            return Result::successWithObject($waveform, 'Read the waveform of media file ' . $mediaFileId . '.', LogLevel::Debug)->withCategory(self::category());
        });
    }

    /**
     * The kept waveform, or null when none is kept or the store cannot be read, which reads the
     * file again.
     *
     * @param array{int, int} $stamp
     * @return Result<Waveform>|null
     */
    private function kept(int $mediaFileId, array $stamp): ?Result
    {
        $found = $this->store->find($mediaFileId, $stamp[0], $stamp[1])->log($this->resultHandler, __METHOD__);
        $waveform = $found->isSuccess() ? $found->getValue() : null;

        return $waveform instanceof Waveform
            ? Result::successWithObject($waveform, 'The waveform of media file ' . $mediaFileId . ' is kept.', LogLevel::Debug)->withCategory(self::category())
            : null;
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
