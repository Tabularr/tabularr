<?php

declare(strict_types=1);

namespace App\Web\Controllers;

use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\MediaProcessing\Subtitles\Waveform\Waveform;
use App\MediaProcessing\Subtitles\Waveform\WaveformCommand;
use App\MediaProcessing\Subtitles\Waveform\Waveforms;
use App\Web\Http\ApiResponder;
use App\Web\Http\Request;
use App\Web\Http\RequestTimeLimit;
use App\Web\Http\Response;
use App\Web\Services\Files\PlayableFileLocator;

/**
 * The waveform the Edit step of Edit Subtitles draws above the cues once a person shows it.
 */
final class SubtitleWaveformController
{
    /** The longest a read may take, which a three-hour film with lossless sound stays well inside. */
    private const int READ_SECONDS = 900;

    public function __construct(
        private readonly PlayableFileLocator $playableFileLocator,
        private readonly Waveforms $waveforms,
        private readonly RequestTimeLimit $timeLimit,
        private readonly LoggerInterface $logger,
    ) {}

    /**
     * GET /ui/subtitles/waveform?media_file_id=N
     *
     * Answers the waveform of the video's main audio track as bytes, one for each hundredth of a
     * second from 0 for silence to 255 for full scale, which `X-Waveform-Rate` names. The first
     * request for a video reads it, which takes seconds for an episode and up to a minute and a
     * half for a long film with lossless sound, and later requests answer from the runtime cache.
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
        /** @var Result<Waveform> $read */
        $read = $this->timeLimit->step(self::READ_SECONDS, fn(): Result => $this->waveforms->of($mediaFileId, $located, static fn(): bool => false));
        if (!$read->isSuccess()) {
            $this->logger->notice('The waveform of media file ' . $mediaFileId . ' could not be read: ' . $read->getMessage(), self::category());

            return ApiResponder::error('Tabularr could not read the sound of this video.', 422, 'waveform_unreadable');
        }

        return new Response($read->getValue()->levels, 200, [
            'Content-Type' => 'application/octet-stream',
            'Cache-Control' => 'no-store',
            'X-Waveform-Rate' => (string) WaveformCommand::VALUES_PER_SECOND,
        ]);
    }

    private static function category(): string
    {
        return LogCategory::forClass(self::class);
    }
}
