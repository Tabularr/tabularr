<?php

declare(strict_types=1);

namespace App\Library\Checksums;

use App\Config\SettingsRegistry;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Models\WorkStops;
use App\Core\Process\WindowsLongPath;
use App\Core\Utils\MonotonicClock;

/**
 * Reads every byte of a file once and gives its checksum, for finding damage and not for
 * security.
 *
 * The checksum is XXH128, which PHP's own hash extension computes, so no tool is needed. On a
 * lab guest (AMD Ryzen 7 9700X, PHP 8.4) it hashed a file held in memory at 10.4 GB/s, against
 * 2.1 GB/s for SHA-256 with the processor's SHA instructions and about 0.9 GB/s without them, and
 * from disk every candidate ran at the disk's speed, 45 to 530 MB/s, while SHA-256 took five
 * times the processor time of XXH128. So the read, not the checksum, sets how long a run takes,
 * and XXH128 leaves the most processor time to the rest of the machine on a small one.
 *
 * The file is read in pieces of {@see SettingsRegistry::CHECKSUM_READ_CHUNK_BYTES}, so the read holds about 4 MB of memory
 * whatever the file's size, and between two pieces it asks whether to stop, waits as long as the
 * speed limit needs, and says how far it has got.
 */
final class FileChecksumReader
{
    /** The checksum every read gives, as `media_file_checksums.kind` names it. */
    public const string KIND = 'xxh128';

    /** The longest one wait for the speed limit, so a stop is answered within it. */
    private const int MAX_PAUSE_MICROSECONDS = 250_000;

    /** @var \Closure(int): void sleeps for the given number of microseconds */
    private readonly \Closure $sleep;

    /** @param (callable(int): void)|null $sleep Sleeps for the given number of microseconds. */
    public function __construct(
        private readonly MonotonicClock $clock,
        ?callable $sleep = null,
    ) {
        $this->sleep = $sleep === null ? static function (int $microseconds): void {
            usleep($microseconds);
        } : \Closure::fromCallable($sleep);
    }

    /**
     * Reads the whole file at `$path` and gives its checksum, with the size and modified time it
     * had when the read began. A file that something wrote to during the read gives a reading
     * that says so. A file that cannot be opened or read fails, and so does a read that was told to
     * stop, whose failure names what stopped it.
     *
     * @return Result<ChecksumReading>
     */
    public function read(string $path, ChecksumReadLimits $limits): Result
    {
        $category = LogCategory::forClass(self::class);
        $before = self::stamp($path);
        if ($before === null) {
            return Result::fileNotFoundFailure('Could not read the file\'s size and modified time: ' . LogText::path($path))->withCategory($category);
        }
        [$size, $mtime] = $before;

        $handle = @fopen(WindowsLongPath::forPhp($path), 'rb');
        if ($handle === false) {
            return Result::fileSystemFailure('Could not open the file to read its checksum: ' . LogText::path($path))->withCategory($category);
        }

        $hash = hash_init(self::KIND);
        $read = 0;
        try {
            $startedAt = $this->clock->now();
            $reportedAt = null;
            while (!feof($handle)) {
                $stop = ($limits->stop)();
                if ($stop !== null) {
                    return WorkStops::mark(Result::runtimeFailure('The checksum read stopped before the end of the file'), $stop)->withCategory($category);
                }
                $piece = fread($handle, SettingsRegistry::CHECKSUM_READ_CHUNK_BYTES);
                if ($piece === false) {
                    return Result::fileSystemFailure('Could not read the file to the end: ' . LogText::path($path))->withCategory($category);
                }
                if ($piece === '') {
                    break;
                }
                hash_update($hash, $piece);
                $read += strlen($piece);
                $reportedAt = $this->report($limits, $read, $size, $startedAt, $reportedAt);
                $this->pace($limits, $read, $startedAt);
            }
        } finally {
            fclose($handle);
        }

        $after = self::stamp($path);
        $changed = $after === null || $after !== $before || $read !== $size;

        return Result::successWithObject(
            new ChecksumReading(self::KIND, hash_final($hash), $size, $mtime, $changed),
            'Read the checksum of ' . LogText::path($path),
            LogLevel::Debug,
        )->withCategory($category);
    }

    /**
     * The file's size and modified time as the disk has them now, read past PHP's own cache, or
     * null when the file cannot be read.
     *
     * @return array{0: int, 1: int}|null
     */
    public static function stamp(string $path): ?array
    {
        $phpPath = WindowsLongPath::forPhp($path);
        clearstatcache(true, $phpPath);
        $stat = @stat($phpPath);

        return $stat === false ? null : [(int) $stat['size'], (int) $stat['mtime']];
    }

    /**
     * Says how far the read has got, after {@see SettingsRegistry::TRANSFER_PROGRESS_AFTER_SECONDS}
     * and then at most once every {@see SettingsRegistry::TRANSFER_PROGRESS_MIN_INTERVAL_SECONDS},
     * as a long copy does, so a short read says nothing.
     */
    private function report(ChecksumReadLimits $limits, int $read, int $size, float $startedAt, ?float $reportedAt): ?float
    {
        $now = $this->clock->now();
        if ($now - $startedAt < SettingsRegistry::TRANSFER_PROGRESS_AFTER_SECONDS) {
            return $reportedAt;
        }
        if ($reportedAt !== null && $now - $reportedAt < SettingsRegistry::TRANSFER_PROGRESS_MIN_INTERVAL_SECONDS) {
            return $reportedAt;
        }
        ($limits->progress)($read, max($size, $read));

        return $now;
    }

    /**
     * Waits until the bytes read so far took as long as the speed limit allows, in waits short
     * enough that a stop is answered soon. A read under no limit never waits.
     */
    private function pace(ChecksumReadLimits $limits, int $read, float $startedAt): void
    {
        if ($limits->bytesPerSecond < 1) {
            return;
        }
        $due = $startedAt + $read / $limits->bytesPerSecond;
        while (($wait = $due - $this->clock->now()) > 0) {
            if (($limits->stop)() !== null) {
                return;
            }
            ($this->sleep)(min(self::MAX_PAUSE_MICROSECONDS, (int) ceil($wait * 1_000_000)));
        }
    }
}
