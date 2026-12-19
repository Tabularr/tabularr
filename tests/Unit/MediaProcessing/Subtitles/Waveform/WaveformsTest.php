<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Waveform;

use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\MonotonicClock;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Subtitles\Waveform\Waveform;
use App\MediaProcessing\Subtitles\Waveform\WaveformReader;
use App\MediaProcessing\Subtitles\Waveform\WaveformReadLock;
use App\MediaProcessing\Subtitles\Waveform\Waveforms;
use App\MediaProcessing\Subtitles\Waveform\WaveformStore;
use PHPUnit\Framework\TestCase;

/**
 * Mirrors: src/MediaProcessing/Subtitles/Waveform/Waveforms.php
 *
 * A waveform is read once for each state of the file: a kept one answers while the file keeps
 * its size and modified time, a read is kept under the stamp it was read with, a file that
 * changed while it was read keeps nothing, and a file that is gone is not read.
 */
final class WaveformsTest extends TestCase
{
    private string $dir;
    private string $video;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/tabularr-waveforms-' . bin2hex(random_bytes(4));
        mkdir($this->dir . '/runtime', 0777, true);
        $this->video = $this->dir . '/Episode.mkv';
        file_put_contents($this->video, str_repeat('v', 1234));
        touch($this->video, 1_700_000_000);
    }

    protected function tearDown(): void
    {
        @unlink($this->dir . '/runtime/waveform-locks/7.lock');
        @rmdir($this->dir . '/runtime/waveform-locks');
        @rmdir($this->dir . '/runtime');
        @unlink($this->video);
        @rmdir($this->dir);
    }

    public function testAKeptWaveformIsNotReadAgain(): void
    {
        $store = $this->createMock(WaveformStore::class);
        $store->expects(self::once())->method('find')->with(7, 1234, 1_700_000_000)->willReturn(Result::successWithNullableObject(new Waveform("\x01", 0), Waveform::class));
        $store->expects(self::never())->method('save');
        $reader = $this->createMock(WaveformReader::class);
        $reader->expects(self::never())->method('read');

        $found = $this->waveforms($store, $reader)->of(7, $this->video, static fn(): bool => false);

        self::assertTrue($found->isSuccess());
        self::assertEquals(new Waveform("\x01", 0), $found->getValue());
    }

    public function testAReadIsKeptUnderTheStampOfTheFileItRead(): void
    {
        $store = $this->createMock(WaveformStore::class);
        $store->method('find')->willReturn(Result::successWithNullableObject(null, Waveform::class));
        $store->expects(self::once())->method('save')->with(7, 1234, 1_700_000_000, new Waveform("\x02\x03", 1), 2500)->willReturn(Result::success());
        $reader = $this->createMock(WaveformReader::class);
        $reader->expects(self::once())->method('read')->willReturn(Result::successWithObject(new Waveform("\x02\x03", 1)));

        $read = $this->waveforms($store, $reader)->of(7, $this->video, static fn(): bool => false);

        self::assertTrue($read->isSuccess());
        self::assertEquals(new Waveform("\x02\x03", 1), $read->getValue());
    }

    public function testAFileThatChangedWhileItWasReadKeepsNothing(): void
    {
        $store = $this->createMock(WaveformStore::class);
        $store->method('find')->willReturn(Result::successWithNullableObject(null, Waveform::class));
        $store->expects(self::never())->method('save');
        $reader = $this->createStub(WaveformReader::class);
        $reader->method('read')->willReturnCallback(function (): Result {
            file_put_contents($this->video, 'more', FILE_APPEND);

            return Result::successWithObject(new Waveform("\x02", 0));
        });

        self::assertTrue($this->waveforms($store, $reader)->of(7, $this->video, static fn(): bool => false)->isFailure());
    }

    public function testAFileThatIsGoneIsNotRead(): void
    {
        $reader = $this->createMock(WaveformReader::class);
        $reader->expects(self::never())->method('read');

        $read = $this->waveforms($this->createStub(WaveformStore::class), $reader)->of(7, $this->dir . '/Gone.mkv', static fn(): bool => false);

        self::assertTrue($read->isFailure());
    }

    private function waveforms(WaveformStore $store, WaveformReader $reader): Waveforms
    {
        $clock = $this->createStub(MonotonicClock::class);
        $clock->method('now')->willReturnOnConsecutiveCalls(10.0, 12.5);
        $logger = $this->createStub(LoggerInterface::class);

        return new Waveforms($store, $reader, $clock, $logger, new ResultHandler($logger), new WaveformReadLock($this->dir . '/runtime'));
    }
}
