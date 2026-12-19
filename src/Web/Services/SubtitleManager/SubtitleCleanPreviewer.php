<?php

declare(strict_types=1);

namespace App\Web\Services\SubtitleManager;

use App\Core\Logging\LogChannel;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\ReaderMessage;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Subtitles\Cleaning\CleanPreview;
use App\MediaProcessing\Subtitles\Cleaning\SubtitleCleaningOptions;
use App\MediaProcessing\Subtitles\Inventory\SubtitleOrigin;
use App\MediaProcessing\Subtitles\Inventory\SubtitleSource;
use App\MediaProcessing\Subtitles\Inventory\VideoSubtitles;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\SubtitleApply\SubtitleApplyAction;
use App\Tasks\SubtitleApply\SubtitleApplyGates;
use App\Web\Services\Subtitles\SubtitlePreviewState;

/**
 * Previews Clean on one subtitle with the options and the name its task would use.
 *
 * An external file is cleaned as Clean Subtitle Files cleans it, with the run's threshold, gap
 * and grace. An embedded track is read from the embedded text cache and cleaned as Clean
 * Video Subtitles cleans it, which declares the language gate alone, under the name the task
 * gives the extracted track. A track still being extracted answers pending.
 */
final readonly class SubtitleCleanPreviewer
{
    public function __construct(
        private SubtitleStepTextReader $textReader,
        private CleanPreview $cleanPreview,
        private TaskRegistry $taskRegistry,
        private ResultHandler $resultHandler,
        private LoggerInterface $logger,
    ) {}

    /**
     * @param array<string, mixed> $options the run's option values
     * @param array<string, 'keep'|'remove'> $lineOverrides
     * @param array<string, string> $cueEdits the text a person wrote for a cue, keyed by its identity
     */
    public function preview(VideoSubtitles $video, SubtitleSource $source, array $options, array $lineOverrides, array $cueEdits = []): SubtitleStepPreview
    {
        $read = $this->textReader->read($video, $source);
        if ($read->state === SubtitlePreviewState::Pending) {
            return SubtitleStepPreview::pending();
        }
        if (!$read->isRead()) {
            return SubtitleStepPreview::failed($read->reason, $read->fingerprint);
        }
        $name = $source->isExternal() ? $source->path : SubtitleApplyGates::extractedTrackName($source, $read->extension);

        $values = [...$this->defaultsOf($source->origin), ...$options];
        $cleaned = $this->cleanPreview
            ->fromText($read->text, $name, SubtitleCleaningOptions::fromValues($values, $source->isExternal()), $lineOverrides, $cueEdits)
            ->log($this->resultHandler, __METHOD__);
        if ($cleaned->isFailure()) {
            $this->logger->notice(NameMark::fromStars('*Edit Subtitles* could not preview Clean on ') . $source->key() . ': ' . $cleaned->getMessage(), LogChannel::SUBTITLE_MANAGER);

            return SubtitleStepPreview::failed(ReaderMessage::of($cleaned), $read->fingerprint);
        }

        return SubtitleStepPreview::ready($cleaned->getValue(), $read->fingerprint, $name);
    }

    /** @return array<string, mixed> the defaults of the Clean task for this kind */
    private function defaultsOf(SubtitleOrigin $kind): array
    {
        $defaults = [];
        foreach ($this->taskRegistry->forClass(SubtitleApplyAction::Clean->taskClass($kind))?->getDefaultOptions() ?? [] as $key => $value) {
            $defaults[(string) $key] = $value;
        }

        return $defaults;
    }
}
