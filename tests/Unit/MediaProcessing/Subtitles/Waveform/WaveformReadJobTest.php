<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Waveform;

use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Subtitles\Waveform\Waveform;
use App\MediaProcessing\Subtitles\Waveform\WaveformReadJob;
use App\MediaProcessing\Subtitles\Waveform\WaveformReadOutcome;
use App\MediaProcessing\Subtitles\Waveform\Waveforms;
use App\Realtime\Mercure\MercureEvent;
use App\Realtime\Mercure\MercureEvents;
use App\Realtime\Mercure\MercurePublisher;
use PHPUnit\Framework\TestCase;

/**
 * Mirrors: src/MediaProcessing/Subtitles/Waveform/WaveformReadJob.php
 *
 * The read in its own process tells the waiting pages how far it got and that it ended, or that it
 * failed, on the video's topic, and tells nobody when it stopped because no page waits or another
 * process reads the track.
 */
final class WaveformReadJobTest extends TestCase
{
    public function testAReadTellsThePagesHowFarItGotAndThatItEnded(): void
    {
        $published = [];
        $read = $this->job(static function (\Closure $onProgress): Result {
            $onProgress(3, 22);

            return Result::successWithObject(WaveformReadOutcome::read(new Waveform("\x07", 1)));
        }, $published)->run(9, 1);

        self::assertTrue($read->isSuccess(), $read->getMessage());
        self::assertSame([
            ['/subtitles/waveform/9', MercureEvents::WAVEFORM_READ_PROGRESS, 3],
            ['/subtitles/waveform/9', MercureEvents::WAVEFORM_READ_ENDED, true],
        ], $published);
    }

    public function testAFailedReadTellsThePagesSo(): void
    {
        $published = [];
        $read = $this->job(static fn(): Result => Result::commandFailure('FFmpeg could not read the audio.'), $published)->run(9, 1);

        self::assertTrue($read->isFailure());
        self::assertSame([['/subtitles/waveform/9', MercureEvents::WAVEFORM_READ_ENDED, false]], $published);
    }

    /**
     * A process that ends on a PHP error or at the memory limit before the read returns tells the
     * pages from its shutdown function that the read failed, so their strips stop waiting.
     */
    public function testAProcessThatEndsBeforeTheReadReturnsTellsThePagesTheReadFailed(): void
    {
        $published = [];
        $publisher = $this->createStub(MercurePublisher::class);
        $publisher->method('publishEvent')->willReturnCallback(static function (string $topic, MercureEvent $event) use (&$published): Result {
            $published[] = [$topic, $event->eventType(), $event->toArray()['read'] ?? null, $event->toArray()['audio_stream'] ?? null];

            return Result::success();
        });
        $job = new WaveformReadJob($this->createStub(Waveforms::class), $publisher, new ResultHandler($this->createStub(LoggerInterface::class)));

        $job->failed(9, 2);

        self::assertSame([['/subtitles/waveform/9', MercureEvents::WAVEFORM_READ_ENDED, false, 2]], $published);
    }

    public function testAReadNoPageWaitsForOrAnotherProcessRunsTellsNobody(): void
    {
        foreach ([WaveformReadOutcome::stopped(), WaveformReadOutcome::joined()] as $outcome) {
            $published = [];
            $read = $this->job(static fn(): Result => Result::successWithObject($outcome), $published)->run(9, 1);

            self::assertTrue($read->isSuccess());
            self::assertSame([], $published);
        }
    }

    /**
     * @param \Closure(\Closure(int, int|null): void): Result<WaveformReadOutcome> $read
     * @param list<array{string, string, int|bool}> $published
     */
    private function job(\Closure $read, array &$published): WaveformReadJob
    {
        $waveforms = $this->createMock(Waveforms::class);
        $waveforms->expects(self::once())->method('readWaiting')->with(9, 1)->willReturnCallback(static fn(int $id, int $stream, \Closure $onProgress): Result => $read($onProgress));
        $publisher = $this->createStub(MercurePublisher::class);
        $publisher->method('publishEvent')->willReturnCallback(static function (string $topic, MercureEvent $event) use (&$published): Result {
            $payload = $event->toArray();
            $published[] = [$topic, $event->eventType(), $payload['read'] ?? $payload['read_minutes'] ?? 0];

            return Result::success();
        });

        return new WaveformReadJob($waveforms, $publisher, new ResultHandler($this->createStub(LoggerInterface::class)));
    }
}
