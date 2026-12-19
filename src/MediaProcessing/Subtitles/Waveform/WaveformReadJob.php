<?php

declare(strict_types=1);

namespace App\MediaProcessing\Subtitles\Waveform;

use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Realtime\Mercure\Events\WaveformReadEndedEvent;
use App\Realtime\Mercure\Events\WaveformReadProgressEvent;
use App\Realtime\Mercure\MercurePublisher;
use App\Realtime\Mercure\MercureTopics;

/**
 * The read `bin/waveform-read.php` runs for the pages that wait for the waveform of one audio track
 * of a video, as {@see WaveformReadLauncher} starts it. It tells the pages how far the read got
 * and how it ended on the video's {@see MercureTopics::waveforms()} topic, and a page that heard
 * the end asks for the kept waveform, or says that the sound could not be read.
 */
final readonly class WaveformReadJob
{
    public function __construct(
        private Waveforms $waveforms,
        private MercurePublisher $publisher,
        private ResultHandler $resultHandler,
    ) {}

    /**
     * Reads the waveform of this audio track while a page waits for it. A read that stopped because
     * no page waits, or that another process runs, tells nobody, because no page waits for this one.
     *
     * @return Result<WaveformReadOutcome>
     */
    public function run(int $mediaFileId, int $audioStream): Result
    {
        $topic = MercureTopics::waveforms($mediaFileId);
        $read = $this->waveforms->readWaiting($mediaFileId, $audioStream, function (int $minutes, ?int $total) use ($mediaFileId, $audioStream, $topic): void {
            $this->publisher->publishEvent($topic, new WaveformReadProgressEvent($mediaFileId, $audioStream, $minutes, $total))->log($this->resultHandler, __METHOD__);
        })->log($this->resultHandler, __METHOD__);
        if (!$read->isSuccess()) {
            $this->failed($mediaFileId, $audioStream);

            return $read;
        }
        if ($read->getValue()->waveform !== null) {
            $this->publisher->publishEvent($topic, new WaveformReadEndedEvent($mediaFileId, $audioStream, true))->log($this->resultHandler, __METHOD__);
        }

        return $read;
    }

    /**
     * Tells the pages that wait for this audio track that the read failed, so their strips stop
     * waiting with the line that says the sound could not be read. `bin/waveform-read.php` calls it
     * from a shutdown function too, for a process that ends on a PHP error or at the memory limit
     * before {@see run()} returns. A process that is killed runs no shutdown function, so its pages
     * wait until they are closed.
     */
    public function failed(int $mediaFileId, int $audioStream): void
    {
        $this->publisher->publishEvent(MercureTopics::waveforms($mediaFileId), new WaveformReadEndedEvent($mediaFileId, $audioStream, false))->log($this->resultHandler, __METHOD__);
    }
}
