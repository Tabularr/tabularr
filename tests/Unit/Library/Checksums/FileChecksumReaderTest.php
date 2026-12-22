<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Checksums;

use App\Config\SettingsRegistry;
use App\Core\Models\FileStop;
use App\Core\Models\LogLevel;
use App\Core\Models\RunStop;
use App\Core\Models\WorkStop;
use App\Library\Checksums\ChecksumReadLimits;
use App\Library\Checksums\FileChecksumReader;
use PHPUnit\Framework\TestCase;
use Tests\Support\Clock\SettableMonotonicClock;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The reader gives XXH128 of every byte, ends when the run asks it to, keeps to the speed limit
 * in waits a stop can break, says how far it got only on a long read, and says when something
 * wrote to the file while it read.
 */
final class FileChecksumReaderTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $dir;

    protected function setUp(): void
    {
        $this->dir = $this->createTemporaryDirectory('checksum-reader');
    }

    protected function tearDown(): void
    {
        $this->removeTemporaryDirectories();
    }

    private function file(int $bytes): string
    {
        $path = $this->dir . '/video.mkv';
        $data = '';
        for ($i = 0; strlen($data) < $bytes; $i++) {
            $data .= hash('sha256', (string) $i, true);
        }
        file_put_contents($path, substr($data, 0, $bytes));

        return $path;
    }

    public function testTheChecksumIsXxh128OfEveryByteWithTheSizeAndTimeTheFileHad(): void
    {
        $path = $this->file(3 * SettingsRegistry::CHECKSUM_READ_CHUNK_BYTES + 17);
        touch($path, 1_700_000_000);

        $read = (new FileChecksumReader(new SettableMonotonicClock()))->read($path, ChecksumReadLimits::none());

        self::assertTrue($read->isSuccess(), $read->getMessage());
        $reading = $read->getValue();
        self::assertSame('xxh128', $reading->kind);
        self::assertSame(hash_file('xxh128', $path), $reading->checksum);
        self::assertSame(3 * SettingsRegistry::CHECKSUM_READ_CHUNK_BYTES + 17, $reading->fileSize);
        self::assertSame(1_700_000_000, $reading->fileMtime);
        self::assertFalse($reading->changedWhileRead);
    }

    public function testAnEmptyFileHasAChecksumToo(): void
    {
        $path = $this->file(0);

        $reading = (new FileChecksumReader(new SettableMonotonicClock()))->read($path, ChecksumReadLimits::none())->getValue();

        self::assertSame(hash('xxh128', ''), $reading->checksum);
        self::assertFalse($reading->changedWhileRead);
    }

    public function testAReadThatIsToldToStopEndsAsAFailure(): void
    {
        $path = $this->file(4 * SettingsRegistry::CHECKSUM_READ_CHUNK_BYTES);
        $asked = 0;
        $limits = new ChecksumReadLimits(0, static function () use (&$asked): ?WorkStop {
            return ++$asked > 2 ? RunStop::Stop : null;
        }, static function (int $done, int $total): void {});

        $read = (new FileChecksumReader(new SettableMonotonicClock()))->read($path, $limits);

        self::assertTrue($read->isFailure());
        self::assertSame('The checksum read stopped before the end of the file', $read->getMessage());
        self::assertSame(RunStop::Stop, $read->getFailureReason(), 'the failure says what stopped the read');
        self::assertSame(LogLevel::Info, $read->getLogLevel(), 'a stop of the run is no error');
        self::assertSame(3, $asked, 'the read asks before each piece and stops at the first yes');
    }

    public function testTheSpeedLimitWaitsUntilTheBytesTookTheirTime(): void
    {
        $path = $this->file(3 * SettingsRegistry::CHECKSUM_READ_CHUNK_BYTES);
        $clock = new SettableMonotonicClock();
        $slept = [];
        $reader = new FileChecksumReader($clock, static function (int $microseconds) use ($clock, &$slept): void {
            $slept[] = $microseconds;
            $clock->advance($microseconds / 1_000_000);
        });

        $limits = new ChecksumReadLimits(1_000_000, static fn(): ?WorkStop => null, static function (int $done, int $total): void {});
        self::assertTrue($reader->read($path, $limits)->isSuccess());

        self::assertEqualsWithDelta(3 * SettingsRegistry::CHECKSUM_READ_CHUNK_BYTES / 1_000_000, array_sum($slept) / 1_000_000, 0.001, '3 MiB at 1 MB/s takes 3.15 s');
        self::assertNotSame([], $slept);
        self::assertLessThanOrEqual(250_000, max([0, ...$slept]), 'each wait is short, so a stop is answered within a quarter second');
    }

    public function testNoLimitNeverWaits(): void
    {
        $path = $this->file(2 * SettingsRegistry::CHECKSUM_READ_CHUNK_BYTES);
        $slept = 0;
        $reader = new FileChecksumReader(new SettableMonotonicClock(), static function (int $microseconds) use (&$slept): void {
            $slept += $microseconds;
        });

        self::assertTrue($reader->read($path, ChecksumReadLimits::none())->isSuccess());
        self::assertSame(0, $slept);
    }

    public function testAStopDuringAWaitEndsTheRead(): void
    {
        $path = $this->file(3 * SettingsRegistry::CHECKSUM_READ_CHUNK_BYTES);
        $clock = new SettableMonotonicClock();
        $stopped = false;
        $reader = new FileChecksumReader($clock, static function (int $microseconds) use ($clock, &$stopped): void {
            $clock->advance($microseconds / 1_000_000);
            $stopped = true;
        });

        $stop = static function () use (&$stopped): ?WorkStop {
            return $stopped ? FileStop::TimeLimit : null;
        };
        $read = $reader->read($path, new ChecksumReadLimits(1_000, $stop, static function (int $done, int $total): void {}));

        self::assertTrue($read->isFailure());
        self::assertSame('The checksum read stopped before the end of the file', $read->getMessage());
        self::assertSame(FileStop::TimeLimit, $read->getFailureReason());
        self::assertSame(LogLevel::Error, $read->getLogLevel(), 'a file its own time limit stopped failed');
    }

    public function testAShortReadSaysNothingAndALongOneSaysHowFarItGot(): void
    {
        $path = $this->file(4 * SettingsRegistry::CHECKSUM_READ_CHUNK_BYTES);
        $clock = new SettableMonotonicClock();
        $said = [];
        $progress = static function (int $done, int $total) use (&$said): void {
            $said[] = [$done, $total];
        };
        $reader = new FileChecksumReader($clock, static function (int $microseconds) use ($clock): void {
            $clock->advance($microseconds / 1_000_000);
        });

        self::assertTrue($reader->read($path, new ChecksumReadLimits(0, static fn(): ?WorkStop => null, $progress))->isSuccess());
        self::assertSame([], $said, 'a read under five seconds says nothing');

        // 1 MiB every 3 seconds: the pieces end at 0, 3, 6, and 9 seconds, the first word comes
        // once five seconds passed, and the next no sooner than two seconds after it.
        self::assertTrue($reader->read($path, new ChecksumReadLimits(349_526, static fn(): ?WorkStop => null, $progress))->isSuccess());
        self::assertSame([[3 * SettingsRegistry::CHECKSUM_READ_CHUNK_BYTES, 4 * SettingsRegistry::CHECKSUM_READ_CHUNK_BYTES], [4 * SettingsRegistry::CHECKSUM_READ_CHUNK_BYTES, 4 * SettingsRegistry::CHECKSUM_READ_CHUNK_BYTES]], $said);
    }

    public function testAFileWrittenWhileItIsReadSaysSo(): void
    {
        $path = $this->file(3 * SettingsRegistry::CHECKSUM_READ_CHUNK_BYTES);
        $clock = new SettableMonotonicClock();
        $reader = new FileChecksumReader($clock, static function (int $microseconds) use ($clock, $path): void {
            $clock->advance($microseconds / 1_000_000);
            file_put_contents($path, 'more', FILE_APPEND);
        });

        $read = $reader->read($path, new ChecksumReadLimits(10_000_000, static fn(): ?WorkStop => null, static function (int $done, int $total): void {}));

        self::assertTrue($read->isSuccess(), $read->getMessage());
        self::assertTrue($read->getValue()->changedWhileRead);
    }

    public function testAFileThatIsNotThereFails(): void
    {
        $read = (new FileChecksumReader(new SettableMonotonicClock()))->read($this->dir . '/gone.mkv', ChecksumReadLimits::none());

        self::assertTrue($read->isFailure());
        self::assertStringStartsWith('Could not read the file\'s size and modified time', $read->getMessage());
    }
}
