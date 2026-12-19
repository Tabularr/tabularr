<?php

declare(strict_types=1);

namespace App\Web\Services\SubtitleManager;

use App\Core\Logging\LogChannel;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\ReaderMessage;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Subtitles\Cues\CueListLoader;
use App\MediaProcessing\Subtitles\Inventory\SubtitleSource;
use App\MediaProcessing\Subtitles\Inventory\VideoSubtitles;
use App\MediaProcessing\Subtitles\SubtitleTextNormalizer;
use App\MediaProcessing\Subtitles\Timing\SubtitleRetimer;
use App\MediaProcessing\Subtitles\Timing\SubtitleSyncChange;
use App\Web\Services\Subtitles\SubtitlePreviewState;

/**
 * Previews Basic Sync on one subtitle with the engine its task runs.
 *
 * An external file is read as it is, and an embedded track from the embedded text cache, as
 * the SRT its video task extracts. A change the options do not describe previews the cues
 * with no retiming, and the panel says why.
 */
final readonly class SubtitleSyncPreviewer
{
    public function __construct(
        private SubtitleStepTextReader $textReader,
        private SubtitleTextNormalizer $normalizer,
        private CueListLoader $cueLoader,
        private SubtitleRetimer $retimer,
        private ResultHandler $resultHandler,
        private LoggerInterface $logger,
    ) {}

    public function preview(VideoSubtitles $video, SubtitleSource $source, ?SubtitleSyncChange $change): SubtitleSyncPreview
    {
        $read = $this->textReader->read($video, $source);
        if ($read->state === SubtitlePreviewState::Pending) {
            return SubtitleSyncPreview::pending();
        }
        if (!$read->isRead()) {
            return SubtitleSyncPreview::failed($read->reason, $read->fingerprint);
        }
        if (!SubtitleRetimer::canRetime($read->extension)) {
            return SubtitleSyncPreview::failed(SubtitleActionRules::SYNC_FORMAT, $read->fingerprint);
        }

        $text = $this->normalizer->normalize($read->text);
        $cues = $this->cueLoader->fromText($text, $read->extension, basename($read->path))->log($this->resultHandler, __METHOD__);
        if ($cues->isFailure()) {
            $this->logger->notice(NameMark::fromStars('*Edit Subtitles* could not read the cues of ') . $source->key() . NameMark::fromStars(' for *Basic Sync*: ') . $cues->getMessage(), LogChannel::SUBTITLE_MANAGER);

            return SubtitleSyncPreview::failed('The subtitle\'s cues could not be read.', $read->fingerprint);
        }
        if ($change === null) {
            return SubtitleSyncPreview::ready($read->extension, $text, $cues->getValue(), null, $read->fingerprint);
        }
        $retimed = $this->retimer->retime($text, $read->extension, $change)->log($this->resultHandler, __METHOD__);
        if ($retimed->isFailure()) {
            return SubtitleSyncPreview::failed(ReaderMessage::of($retimed), $read->fingerprint);
        }

        return SubtitleSyncPreview::ready($read->extension, $text, $cues->getValue(), $retimed->getValue(), $read->fingerprint);
    }
}
