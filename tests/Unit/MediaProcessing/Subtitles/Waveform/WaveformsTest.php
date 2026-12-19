<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Waveform;

use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\MonotonicClock;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Subtitles\Speech\SpeechAudioTrack;
use App\MediaProcessing\Subtitles\Speech\SpeechProfileRefusal;
use App\MediaProcessing\Subtitles\Waveform\Waveform;
use App\MediaProcessing\Subtitles\Waveform\WaveformLookup;
use App\MediaProcessing\Subtitles\Waveform\WaveformReader;
use App\MediaProcessing\Subtitles\Waveform\WaveformReadLock;
use App\MediaProcessing\Subtitles\Waveform\WaveformReadOutcome;
use App\MediaProcessing\Subtitles\Waveform\WaveformReadRequests;
use App\MediaProcessing\Subtitles\Waveform\Waveforms;
use App\MediaProcessing\Subtitles\Waveform\WaveformStore;
use Closure;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Mirrors: src/MediaProcessing/Subtitles/Waveform/Waveforms.php
 *
 * A waveform is read once for each state of the file and audio track: a kept one of the track the
 * subtitle's language chooses answers while the file keeps its size and modified time, and a read
 * is kept under the stamp it was read with. One read serves every page that waits for it: a second
 * request joins it, a Stop in one page leaves it running for another, and it stops with FFmpeg and
 * keeps nothing once no page waits. A file that changed while it was read keeps nothing, and a
 * file that is gone is not read.
 */
final class WaveformsTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $dir;
    private string $video;
    private WaveformReadRequests $requests;

    protected function setUp(): void
    {
        $this->dir = $this->createTemporaryDirectory('waveforms');
        mkdir($this->dir . '/runtime');
        $this->video = $this->dir . '/Episode.mkv';
        file_put_contents($this->video, str_repeat('v', 1234));
        touch($this->video, 1_700_000_000);
        $this->requests = new WaveformReadRequests($this->dir . '/runtime');
    }

    public function testAKeptWaveformOfTheTrackTheLanguageChoosesIsFound(): void
    {
        $store = $this->createMock(WaveformStore::class);
        $store->expects(self::once())->method('find')->with(7, 1234, 1_700_000_000, 1)->willReturn(Result::successWithNullableObject(new Waveform("\x01", 1), Waveform::class));
        $reader = $this->createMock(WaveformReader::class);
        $reader->expects(self::once())->method('trackOf')->with($this->video, 'EN')->willReturn(Result::successWithObject(self::track(1)));
        $reader->expects(self::never())->method('read');

        $found = $this->waveforms($store, $reader)->lookup(7, $this->video, 'EN');

        self::assertTrue($found->isSuccess());
        self::assertEquals(new WaveformLookup(self::track(1), 1234, 1_700_000_000, new Waveform("\x01", 1)), $found->getValue());
    }

    public function testAVideoWithNoTrackToDrawIsNotLookedUp(): void
    {
        $reader = $this->createMock(WaveformReader::class);
        $reader->method('trackOf')->willReturn(Result::invalidArgumentFailure('The video has no audio track to draw.')->withFailureReason(SpeechProfileRefusal::NoAudio));
        $reader->expects(self::never())->method('read');

        $found = $this->waveforms($this->createStub(WaveformStore::class), $reader)->lookup(7, $this->video, 'EN');

        self::assertTrue($found->isFailure());
        self::assertSame('The video has no audio track to draw.', $found->getMessage());
        self::assertSame(SpeechProfileRefusal::NoAudio, $found->getFailureReason(), 'A page says this in its own words.');
    }

    public function testAFileThatIsGoneIsNotRead(): void
    {
        $reader = $this->createMock(WaveformReader::class);
        $reader->expects(self::never())->method('trackOf');

        self::assertTrue($this->waveforms($this->createStub(WaveformStore::class), $reader)->lookup(7, $this->dir . '/Gone.mkv', 'EN')->isFailure());
    }

    public function testAReadIsKeptUnderTheStampOfTheFileItRead(): void
    {
        $store = $this->createMock(WaveformStore::class);
        $store->method('find')->willReturn(Result::successWithNullableObject(null, Waveform::class));
        $store->expects(self::once())->method('save')->with(7, 1234, 1_700_000_000, new Waveform("\x02\x03", 1), 2500)->willReturn(Result::success());
        $reader = $this->createMock(WaveformReader::class);
        $reader->expects(self::once())->method('read')->with($this->video, self::track(1))->willReturn(Result::successWithObject(new Waveform("\x02\x03", 1)));

        $read = $this->waveforms($store, $reader, [10.0, 12.5])->readFor(7, $this->video, $this->lookup(1), 'page-a', static fn() => null);

        self::assertTrue($read->isSuccess(), $read->getMessage());
        self::assertTrue($read->isSuccess(), $read->getMessage());
        self::assertEquals(WaveformReadOutcome::read(new Waveform("\x02\x03", 1)), $read->getValue());
        self::assertFalse($this->requests->isWanted(7, 1), 'A read that ended leaves no page waiting.');
    }

    public function testASecondRequestJoinsTheReadThatRuns(): void
    {
        $reader = $this->createMock(WaveformReader::class);
        $reader->expects(self::never())->method('read');
        $lock = new WaveformReadLock($this->dir . '/runtime');

        $joined = $lock->ifFree(7, 1, fn(): Result => $this->waveforms($this->emptyStore(), $reader)->readFor(7, $this->video, $this->lookup(1), 'page-b', static fn() => null));

        self::assertInstanceOf(Result::class, $joined);
        self::assertEquals(WaveformReadOutcome::joined(), $joined->getValue());
        self::assertTrue($this->requests->isWanted(7, 1), 'The page that joined waits for the read.');
    }

    public function testAStopInOnePageLeavesTheReadRunningForAnother(): void
    {
        $this->requests->wait(7, 1, 'page-b');
        $asked = [];
        $reader = $this->createMock(WaveformReader::class);
        $reader->expects(self::once())->method('read')->willReturnCallback(function (string $path, SpeechAudioTrack $track, Closure $shouldStop) use (&$asked): Result {
            $this->requests->release(7, 'page-a');
            $asked[] = $shouldStop();

            return Result::successWithObject(new Waveform("\x04", 1));
        });

        $read = $this->waveforms($this->emptyStore(), $reader)->readFor(7, $this->video, $this->lookup(1), 'page-a', static fn() => null);

        self::assertSame([false], $asked);
        self::assertTrue($read->isSuccess(), $read->getMessage());
        self::assertEquals(WaveformReadOutcome::read(new Waveform("\x04", 1)), $read->getValue());
    }

    public function testTheReadStopsAndKeepsNothingOnceNoPageWaits(): void
    {
        $store = $this->emptyStore(mock: true);
        self::assertInstanceOf(MockObject::class, $store);
        $store->expects(self::never())->method('save');
        $reader = $this->createMock(WaveformReader::class);
        $reader->expects(self::once())->method('read')->willReturnCallback(function (string $path, SpeechAudioTrack $track, Closure $shouldStop): Result {
            $this->requests->release(7, 'page-a');

            return $shouldStop() ? Result::noOp('stopped') : Result::successWithObject(new Waveform("\x04", 1));
        });

        $read = $this->waveforms($store, $reader)->readFor(7, $this->video, $this->lookup(1), 'page-a', static fn() => null);

        self::assertTrue($read->isSuccess(), $read->getMessage());

        self::assertEquals(WaveformReadOutcome::stopped(), $read->getValue());
    }

    public function testAPageThatCameBackWhileTheReadStoppedIsReadFor(): void
    {
        $reads = 0;
        $reader = $this->createMock(WaveformReader::class);
        $reader->expects(self::exactly(2))->method('read')->willReturnCallback(function (string $path, SpeechAudioTrack $track, Closure $shouldStop) use (&$reads): Result {
            if (++$reads === 1) {
                $this->requests->release(7, 'page-a');
                $stop = $shouldStop();
                $this->requests->wait(7, 1, 'page-b');

                return $stop ? Result::noOp('stopped') : Result::successWithObject(new Waveform("\x05", 1));
            }

            return Result::successWithObject(new Waveform("\x06", 1));
        });

        $read = $this->waveforms($this->emptyStore(), $reader)->readFor(7, $this->video, $this->lookup(1), 'page-a', static fn() => null);

        self::assertTrue($read->isSuccess(), $read->getMessage());

        self::assertEquals(WaveformReadOutcome::read(new Waveform("\x06", 1)), $read->getValue());
    }

    public function testTheReadSaysHowManyMinutesItHasRead(): void
    {
        $heard = [];
        $reader = $this->createMock(WaveformReader::class);
        $reader->expects(self::once())->method('read')->willReturnCallback(static function (string $path, SpeechAudioTrack $track, Closure $shouldStop, ?Closure $onRead): Result {
            foreach ([0.5, 30.0, 61.0, 130.0] as $seconds) {
                $onRead?->__invoke($seconds);
            }

            return Result::successWithObject(new Waveform("\x01", 1));
        });
        // The clock moves 6 seconds between updates, so each new minute goes out.
        $clock = array_map(static fn(int $at): float => (float) ($at * 6), range(0, 20));

        $read = $this->waveforms($this->emptyStore(), $reader, $clock)
            ->readFor(7, $this->video, $this->lookup(1, 600.0), 'page-a', static function (int $minutes, ?int $total) use (&$heard): void {
                $heard[] = [$minutes, $total];
            });

        self::assertTrue($read->isSuccess(), $read->getMessage());
        self::assertSame([[0, 10], [1, 10], [2, 10]], $heard);
    }

    public function testAFileThatChangedWhileItWasReadKeepsNothing(): void
    {
        $store = $this->emptyStore(mock: true);
        self::assertInstanceOf(MockObject::class, $store);
        $store->expects(self::never())->method('save');
        $reader = $this->createMock(WaveformReader::class);
        $reader->expects(self::once())->method('read')->willReturnCallback(function (): Result {
            file_put_contents($this->video, 'more', FILE_APPEND);

            return Result::successWithObject(new Waveform("\x02", 0));
        });

        self::assertTrue($this->waveforms($store, $reader)->readFor(7, $this->video, $this->lookup(0), 'page-a', static fn() => null)->isFailure());
        self::assertFalse($this->requests->isWanted(7, 0), 'A read that failed leaves no page waiting.');
    }

    private function lookup(int $index, ?float $seconds = null): WaveformLookup
    {
        return new WaveformLookup(self::track($index, $seconds), 1234, 1_700_000_000, null);
    }

    private static function track(int $index, ?float $seconds = null): SpeechAudioTrack
    {
        return new SpeechAudioTrack($index, 'aac', 2, 'stereo', 'EN', '', durationSeconds: $seconds);
    }

    private function emptyStore(bool $mock = false): WaveformStore
    {
        $store = $mock ? $this->createMock(WaveformStore::class) : $this->createStub(WaveformStore::class);
        $store->method('find')->willReturn(Result::successWithNullableObject(null, Waveform::class));
        $store->method('save')->willReturn(Result::success());

        return $store;
    }

    /** @param list<float> $clock */
    private function waveforms(WaveformStore $store, WaveformReader $reader, array $clock = [10.0, 12.5, 13.0, 14.0, 15.0, 16.0]): Waveforms
    {
        $monotonic = $this->createStub(MonotonicClock::class);
        $monotonic->method('now')->willReturnOnConsecutiveCalls(...$clock);
        $logger = $this->createStub(LoggerInterface::class);

        return new Waveforms($store, $reader, $monotonic, $logger, new ResultHandler($logger), new WaveformReadLock($this->dir . '/runtime'), $this->requests);
    }
}
