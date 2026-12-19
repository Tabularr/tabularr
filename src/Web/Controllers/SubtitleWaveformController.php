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
use App\MediaProcessing\Subtitles\Waveform\WaveformReadLauncher;
use App\MediaProcessing\Subtitles\Waveform\Waveforms;
use App\Realtime\Mercure\Events\WaveformReadEndedEvent;
use App\Realtime\Mercure\MercurePublisher;
use App\Realtime\Mercure\MercureTopics;
use App\Web\Http\ApiResponder;
use App\Web\Http\Request;
use App\Web\Http\Response;
use App\Web\Services\Files\PlayableFileLocator;

/**
 * The waveform the Edit step of Edit Subtitles draws above the cues once a person shows it.
 *
 * A waveform that is kept answers at once. Otherwise the page waits for it, and a read in a process
 * of its own, which {@see WaveformReadLauncher} starts when none of the same track runs, reads it,
 * which takes seconds for an episode and about a minute for a long film with lossless sound. Every
 * page that waits hears how far the read got and when it ended on the video's
 * {@see MercureTopics::waveforms()} topic. A page stops waiting through {@see release()}, and the
 * read stops with FFmpeg once no page waits.
 */
final class SubtitleWaveformController
{
    public function __construct(
        private readonly PlayableFileLocator $playableFileLocator,
        private readonly Waveforms $waveforms,
        private readonly WaveformReadLauncher $launcher,
        private readonly LanguageUtils $languages,
        private readonly MercurePublisher $publisher,
        private readonly ResultHandler $resultHandler,
        private readonly LoggerInterface $logger,
    ) {}

    /**
     * GET /ui/subtitles/waveform?media_file_id=N&language=L&page=P
     *
     * Answers the waveform of the video's audio track in the subtitle's language `L`, or of its
     * default track when it has none in that language or `L` is empty, as bytes, one for each
     * hundredth of a second from 0 for silence to 255 for full scale, which `X-Waveform-Rate`
     * names. For a waveform that is not kept, the page's wait `P` waits for it, a read starts when
     * none runs, and the answer is 202 with the track and how far the read got, so the page knows
     * which progress on the video's topic is its own. The answer is 204 for a wait that ended
     * before, as a request the page sent before its Stop.
     */
    public function waveform(Request $request): Response
    {
        $mediaFileId = $request->getIntQuery('media_file_id', 0);
        $page = $request->getStringQuery('page');
        if ($mediaFileId < 1 || $page === '') {
            $this->logger->notice('A waveform was asked for with no media_file_id or page.', self::category());

            return ApiResponder::error('A media_file_id and a page are required', 400, 'validation_error');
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
        $stream = $lookup->track->index;
        if (!$this->waveforms->wait($mediaFileId, $stream, $page, $located)) {
            return new Response('', 204);
        }
        if (!$this->waveforms->isReading($mediaFileId, $stream)) {
            $launched = $this->launcher->launch($mediaFileId, $stream)->log($this->resultHandler, __METHOD__);
            if ($launched->isFailure()) {
                // Every page that waits hears that the read could not start, so none waits on.
                $this->waveforms->forget($mediaFileId, $stream);
                $this->publisher->publishEvent(MercureTopics::waveforms($mediaFileId), new WaveformReadEndedEvent($mediaFileId, $stream, false))->log($this->resultHandler, __METHOD__);

                return $this->unreadable($mediaFileId, $launched);
            }
        }

        return ApiResponder::ok(['audio_stream' => $stream, ...$this->waveforms->progressOf($mediaFileId, $stream)], 202);
    }

    /**
     * POST /ui/subtitles/waveform/release, with `media_file_id` and `page`
     *
     * Notes that the page's wait `page` ended, because the person pressed Stop or Hide Waveform,
     * closed the dialog, or left the page. A read no other page waits for stops.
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
