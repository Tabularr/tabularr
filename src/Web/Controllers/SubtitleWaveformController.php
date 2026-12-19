<?php

declare(strict_types=1);

namespace App\Web\Controllers;

use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Subtitles\Speech\SpeechProfileRefusal;
use App\MediaProcessing\Subtitles\Waveform\Waveform;
use App\MediaProcessing\Subtitles\Waveform\WaveformCommand;
use App\MediaProcessing\Subtitles\Waveform\WaveformLookup;
use App\MediaProcessing\Subtitles\Waveform\WaveformReadOutcome;
use App\MediaProcessing\Subtitles\Waveform\Waveforms;
use App\Realtime\Mercure\Events\WaveformReadEndedEvent;
use App\Realtime\Mercure\Events\WaveformReadProgressEvent;
use App\Realtime\Mercure\MercurePublisher;
use App\Realtime\Mercure\MercureTopics;
use App\Web\Http\ApiResponder;
use App\Web\Http\Request;
use App\Web\Http\RequestTimeLimit;
use App\Web\Http\Response;
use App\Web\Services\Files\PlayableFileLocator;

/**
 * The waveform the Edit step of Edit Subtitles draws above the cues once a person shows it.
 *
 * A waveform that is kept answers at once. Otherwise the request that finds no read of the same
 * track running reads it, which takes seconds for an episode and up to a minute and a half for a
 * long film with lossless sound, and every other page that asks meanwhile joins that read and
 * hears how far it got and when it ended on the video's {@see MercureTopics::waveforms()} topic.
 * A page stops waiting through {@see release()}, and the read stops with FFmpeg once no page waits.
 */
final class SubtitleWaveformController
{
    /** The longest a read may take, which a three-hour film with lossless sound stays well inside. */
    private const int READ_SECONDS = 900;

    public function __construct(
        private readonly PlayableFileLocator $playableFileLocator,
        private readonly Waveforms $waveforms,
        private readonly RequestTimeLimit $timeLimit,
        private readonly LanguageUtils $languages,
        private readonly MercurePublisher $publisher,
        private readonly ResultHandler $resultHandler,
        private readonly LoggerInterface $logger,
    ) {}

    /**
     * GET /ui/subtitles/waveform?media_file_id=N&language=L&page=P, with `read=1` to read
     *
     * Answers the waveform of the video's audio track in the subtitle's language `L`, or of its
     * default track when it has none in that language or `L` is empty, as bytes, one for each
     * hundredth of a second from 0 for silence to 255 for full scale, which `X-Waveform-Rate`
     * names. For a waveform that is not kept, page `P` waits for it, and the answer is 202 with
     * the track and how far a read got, so the page knows which progress on the video's topic is
     * its own. With `read=1` the request reads the track and answers the waveform once it is read,
     * or answers 202 when it joined a read another request runs, or 204 when every page stopped
     * waiting before the read ended.
     */
    public function waveform(Request $request): Response
    {
        $mediaFileId = $request->getIntQuery('media_file_id', 0);
        if ($mediaFileId < 1) {
            $this->logger->notice('A waveform was asked for with no media_file_id.', self::category());

            return ApiResponder::error('A media_file_id is required', 400, 'validation_error');
        }
        $located = $this->playableFileLocator->locate($mediaFileId, '[SubtitleWaveformController] waveform', allowTrashedCopy: false);
        if ($located instanceof Response) {
            return $located;
        }
        $looked = $this->waveforms->lookup($mediaFileId, $located, $this->languages->normalizeToIso2($request->getStringQuery('language')))->log($this->resultHandler, __METHOD__);
        if (!$looked->isSuccess()) {
            return $this->unreadable($mediaFileId, $looked);
        }
        $lookup = $looked->getValue();
        if ($lookup->kept !== null) {
            return self::levels($lookup->kept);
        }
        $page = $request->getStringQuery('page');
        $page = $page !== '' ? $page : bin2hex(random_bytes(8));
        if (!$request->getBoolQuery('read')) {
            $stream = $lookup->track->index;
            $this->waveforms->wait($mediaFileId, $stream, $page);

            return ApiResponder::ok(['audio_stream' => $stream, ...$this->waveforms->progressOf($mediaFileId, $stream)], 202);
        }

        return $this->read($mediaFileId, $located, $lookup, $page);
    }

    /**
     * POST /ui/subtitles/waveform/release, with `media_file_id` and `page`
     *
     * Notes that the page no longer waits for a waveform of the video, because the person pressed
     * Stop or Hide Waveform, closed the dialog, or left the page. A read no other page waits for
     * stops.
     */
    public function release(Request $request): Response
    {
        $mediaFileId = $request->getIntInput('media_file_id');
        $page = $request->getStringInput('page');
        if ($mediaFileId < 1 || $page === '') {
            $this->logger->notice('A waveform read was released with no media_file_id or page.', self::category());

            return ApiResponder::error('A media_file_id and a page are required', 400, 'validation_error');
        }
        $this->waveforms->release($mediaFileId, $page);

        return new Response('', 204);
    }

    private function read(int $mediaFileId, string $path, WaveformLookup $lookup, string $page): Response
    {
        $stream = $lookup->track->index;
        $topic = MercureTopics::waveforms($mediaFileId);
        /** @var Result<WaveformReadOutcome> $read */
        $read = $this->timeLimit->step(self::READ_SECONDS, fn(): Result => $this->waveforms->readFor(
            $mediaFileId,
            $path,
            $lookup,
            $page,
            function (int $minutes, ?int $total) use ($mediaFileId, $stream, $topic): void {
                $this->publisher->publishEvent($topic, new WaveformReadProgressEvent($mediaFileId, $stream, $minutes, $total))->log($this->resultHandler, __METHOD__);
            },
        ));
        if (!$read->isSuccess()) {
            $this->publisher->publishEvent($topic, new WaveformReadEndedEvent($mediaFileId, $stream, false))->log($this->resultHandler, __METHOD__);

            return $this->unreadable($mediaFileId, $read);
        }
        $outcome = $read->getValue();
        if ($outcome->joined) {
            return ApiResponder::ok(['audio_stream' => $stream, ...$this->waveforms->progressOf($mediaFileId, $stream)], 202);
        }
        if ($outcome->waveform === null) {
            return new Response('', 204);
        }
        $this->publisher->publishEvent($topic, new WaveformReadEndedEvent($mediaFileId, $stream, true))->log($this->resultHandler, __METHOD__);

        return self::levels($outcome->waveform);
    }

    private static function levels(Waveform $waveform): Response
    {
        return new Response($waveform->levels, 200, [
            'Content-Type' => 'application/octet-stream',
            'Cache-Control' => 'no-store',
            'X-Waveform-Rate' => (string) WaveformCommand::VALUES_PER_SECOND,
        ]);
    }

    /** @param Result<mixed> $failed */
    private function unreadable(int $mediaFileId, Result $failed): Response
    {
        $this->logger->notice('The waveform of media file ' . $mediaFileId . ' could not be read: ' . ReaderMessage::of($failed), self::category());

        return $failed->getFailureReason() === SpeechProfileRefusal::NoAudio
            ? ApiResponder::error('The video has no audio track, so it has no sound to draw.', 422, 'waveform_no_audio')
            : ApiResponder::error('Tabularr could not read the sound of this video.', 422, 'waveform_unreadable');
    }

    private static function category(): string
    {
        return LogCategory::forClass(self::class);
    }
}
