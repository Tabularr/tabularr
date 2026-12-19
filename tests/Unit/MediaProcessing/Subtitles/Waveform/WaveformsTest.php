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
 * process joins it, a Stop in one page leaves it running for another, and it stops with FFmpeg and
 * keeps nothing once no page waits. A request a page sent before its Stop does not make it wait
 * again. A file that changed while it was read keeps nothing, and a file that is gone is not read.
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
        $reader = $this->reader(1);
        $reader->expects(self::once())->method('read')->with($this->video, self::track(1))->willReturn(Result::successWithObject(new Waveform("\x02\x03", 1)));
        $this->requests->wait(7, 1, 'page-a', $this->video);

        $read = $this->waveforms($store, $reader, [10.0, 12.5])->readWaiting(7, 1, static fn() => null);

        self::assertTrue($read->isSuccess(), $read->getMessage());
        self::assertEquals(WaveformReadOutcome::read(new Waveform("\x02\x03", 1)), $read->getValue());
        self::assertFalse($this->requests->isWanted(7, 1), 'A read that ended leaves no page waiting.');
    }

    public function testAReadThatAnotherProcessRunsIsJoined(): void
    {
        $reader = $this->createMock(WaveformReader::class);
        $reader->expects(self::never())->method('read');
        $lock = new WaveformReadLock($this->dir . '/runtime');
        $this->requests->wait(7, 1, 'page-b', $this->video);
        $waveforms = $this->waveforms($this->emptyStore(), $reader);

        $joined = $lock->ifFree(7, 1, static fn(): array => [$waveforms->isReading(7, 1), $waveforms->readWaiting(7, 1, static fn() => null)]);

        self::assertIsArray($joined);
        self::assertTrue($joined[0], 'A held lock says that a process reads the track.');
        self::assertEquals(WaveformReadOutcome::joined(), $joined[1]->getValue());
        self::assertTrue($this->requests->isWanted(7, 1), 'The page waits for the read that runs.');
        self::assertFalse($waveforms->isReading(7, 1));
    }

    public function testNothingIsReadWhenNoPageWaits(): void
    {
        $reader = $this->createMock(WaveformReader::class);
        $reader->expects(self::never())->method('read');

        $read = $this->waveforms($this->emptyStore(), $reader)->readWaiting(7, 1, static fn() => null);

        self::assertTrue($read->isSuccess(), $read->getMessage());
        self::assertEquals(WaveformReadOutcome::stopped(), $read->getValue());
    }

    public function testAStopInOnePageLeavesTheReadRunningForAnother(): void
    {
        $this->requests->wait(7, 1, 'page-a', $this->video);
        $this->requests->wait(7, 1, 'page-b', $this->video);
        $asked = [];
        $reader = $this->reader(1);
        $reader->expects(self::once())->method('read')->willReturnCallback(function (string $path, SpeechAudioTrack $track, Closure $shouldStop) use (&$asked): Result {
            $this->requests->release(7, 'page-a', 1_800_000_000);
            $asked[] = $shouldStop();

            return Result::successWithObject(new Waveform("\x04", 1));
        });

        $read = $this->waveforms($this->emptyStore(), $reader)->readWaiting(7, 1, static fn() => null);

        self::assertSame([false], $asked);
        self::assertTrue($read->isSuccess(), $read->getMessage());
        self::assertEquals(WaveformReadOutcome::read(new Waveform("\x04", 1)), $read->getValue());
    }

    public function testTheReadStopsAndKeepsNothingOnceNoPageWaits(): void
    {
        $this->requests->wait(7, 1, 'page-a', $this->video);
        $store = $this->emptyStore(mock: true);
        self::assertInstanceOf(MockObject::class, $store);
        $store->expects(self::never())->method('save');
        $reader = $this->reader(1);
        $reader->expects(self::once())->method('read')->willReturnCallback(function (string $path, SpeechAudioTrack $track, Closure $shouldStop): Result {
            $this->requests->release(7, 'page-a', 1_800_000_000);

            return $shouldStop() ? Result::noOp('stopped') : Result::successWithObject(new Waveform("\x04", 1));
        });

        $read = $this->waveforms($store, $reader)->readWaiting(7, 1, static fn() => null);

        self::assertTrue($read->isSuccess(), $read->getMessage());
        self::assertEquals(WaveformReadOutcome::stopped(), $read->getValue());
    }

    public function testARequestThePageSentBeforeItsStopDoesNotMakeItWaitAgain(): void
    {
        $this->requests->wait(7, 1, 'page-a', $this->video);
        $waveforms = $this->waveforms($this->emptyStore(), $this->createStub(WaveformReader::class));
        $waveforms->release(7, 'page-a');

        self::assertFalse($waveforms->wait(7, 1, 'page-a', $this->video), 'The page stopped waiting, so its late request answers that it does not wait.');
        self::assertFalse($this->requests->isWanted(7, 1));
        self::assertTrue($waveforms->wait(7, 1, 'page-a2', $this->video), 'Shown again, the page waits under a new name.');
    }

    public function testAPageThatCameBackWhileTheReadStoppedIsReadFor(): void
    {
        $this->requests->wait(7, 1, 'page-a', $this->video);
        $reads = 0;
        $reader = $this->reader(1);
        $reader->expects(self::exactly(2))->method('read')->willReturnCallback(function (string $path, SpeechAudioTrack $track, Closure $shouldStop) use (&$reads): Result {
            if (++$reads === 1) {
                $this->requests->release(7, 'page-a', 1_800_000_000);
                $stop = $shouldStop();
                $this->requests->wait(7, 1, 'page-b', $this->video);

                return $stop ? Result::noOp('stopped') : Result::successWithObject(new Waveform("\x05", 1));
            }

            return Result::successWithObject(new Waveform("\x06", 1));
        });

        $read = $this->waveforms($this->emptyStore(), $reader)->readWaiting(7, 1, static fn() => null);

        self::assertTrue($read->isSuccess(), $read->getMessage());
        self::assertEquals(WaveformReadOutcome::read(new Waveform("\x06", 1)), $read->getValue());
    }

    public function testTheReadSaysHowManyMinutesItHasRead(): void
    {
        $this->requests->wait(7, 1, 'page-a', $this->video);
        $heard = [];
        $reader = $this->reader(1, 600.0);
        $reader->expects(self::once())->method('read')->willReturnCallback(static function (string $path, SpeechAudioTrack $track, Closure $shouldStop, ?Closure $onRead): Result {
            foreach ([0.5, 30.0, 61.0, 130.0] as $seconds) {
                $onRead?->__invoke($seconds);
            }

            return Result::successWithObject(new Waveform("\x01", 1));
        });
        // The clock moves 6 seconds between updates, so each new minute goes out.
        $clock = array_map(static fn(int $at): float => (float) ($at * 6), range(0, 20));

        $read = $this->waveforms($this->emptyStore(), $reader, $clock)
            ->readWaiting(7, 1, static function (int $minutes, ?int $total) use (&$heard): void {
                $heard[] = [$minutes, $total];
            });

        self::assertTrue($read->isSuccess(), $read->getMessage());
        self::assertSame([[0, 10], [1, 10], [2, 10]], $heard);
    }

    public function testAFileThatChangedWhileItWasReadKeepsNothing(): void
    {
        $this->requests->wait(7, 0, 'page-a', $this->video);
        $store = $this->emptyStore(mock: true);
        self::assertInstanceOf(MockObject::class, $store);
        $store->expects(self::never())->method('save');
        $reader = $this->reader(0);
        $reader->expects(self::once())->method('read')->willReturnCallback(function (): Result {
            file_put_contents($this->video, 'more', FILE_APPEND);

            return Result::successWithObject(new Waveform("\x02", 0));
        });

        self::assertTrue($this->waveforms($store, $reader)->readWaiting(7, 0, static fn() => null)->isFailure());
        self::assertFalse($this->requests->isWanted(7, 0), 'A read that failed leaves no page waiting.');
    }

    public function testAFileGoneBeforeTheReadBeganIsNotRead(): void
    {
        $this->requests->wait(7, 1, 'page-a', $this->dir . '/Gone.mkv');
        $reader = $this->createMock(WaveformReader::class);
        $reader->expects(self::never())->method('read');

        self::assertTrue($this->waveforms($this->emptyStore(), $reader)->readWaiting(7, 1, static fn() => null)->isFailure());
        self::assertFalse($this->requests->isWanted(7, 1), 'A read that failed leaves no page waiting.');
    }

    /** A reader that finds track `$index` of the video, as the page chose it. */
    private function reader(int $index, ?float $seconds = null): WaveformReader&MockObject
    {
        $reader = $this->createMock(WaveformReader::class);
        $reader->expects(self::atLeastOnce())->method('trackAt')->with($this->video, $index)->willReturn(Result::successWithObject(self::track($index, $seconds)));

        return $reader;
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
