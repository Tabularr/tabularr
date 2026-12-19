<?php

declare(strict_types=1);

namespace App\Web\Services\SubtitleManager;

use App\Core\Logging\LogChannel;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\ReaderMessage;
use App\Core\Utils\Cast;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Subtitles\Analysis\AssStyling;
use App\MediaProcessing\Subtitles\Analysis\StyledAssCheck;
use App\MediaProcessing\Subtitles\Cleaning\CleanPreview;
use App\MediaProcessing\Subtitles\Cleaning\SubtitleCleaningOptions;
use App\MediaProcessing\Subtitles\Conversion\ConvertPreview;
use App\MediaProcessing\Subtitles\Inventory\SubtitleSource;
use App\MediaProcessing\Subtitles\Inventory\VideoSubtitles;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\SubtitleApply\SubtitleApplyAction;
use App\Tasks\SubtitleApply\SubtitleApplyGates;
use App\Tasks\User\Subtitles\ConvertAssToSrt;
use App\Tasks\User\Subtitles\ConvertSubtitles;
use App\Web\Services\Subtitles\SubtitlePreviewState;

/**
 * Previews Convert on one subtitle with the options and the name its task would use.
 *
 * An external file converts as Convert Subtitle Files converts it, to the run's target format and
 * with its ASS style. An embedded track is read from the embedded text cache and converts
 * to SRT under the name its video task gives the extracted track, which then cleans it when
 * `clean_subtitle_text` is on, as the task does. A styled ASS track whose `convert_styled`
 * option is off is not converted, which the router already lists, so it answers why.
 */
final readonly class SubtitleConvertPreviewer
{
    public function __construct(
        private SubtitleStepTextReader $textReader,
        private ConvertPreview $convertPreview,
        private CleanPreview $cleanPreview,
        private StyledAssCheck $styledAss,
        private TaskRegistry $taskRegistry,
        private ResultHandler $resultHandler,
        private LoggerInterface $logger,
    ) {}

    /** @param array<string, mixed> $options the run's option values */
    public function preview(VideoSubtitles $video, SubtitleSource $source, array $options): SubtitleConvertPreview
    {
        $read = $this->textReader->read($video, $source);
        if ($read->state === SubtitlePreviewState::Pending) {
            return SubtitleConvertPreview::pending();
        }
        if (!$read->isRead()) {
            return SubtitleConvertPreview::failed($read->reason, $read->fingerprint);
        }

        $values = [...$this->defaultsOf($source), ...$options];
        $target = $source->isExternal()
            ? strtolower(Cast::toString($values['target_format'] ?? ConvertSubtitles::DEFAULT_TARGET_FORMAT))
            : 'srt';
        $name = $source->isExternal() ? $source->path : SubtitleApplyGates::extractedTrackName($source, $read->extension);

        if (!$source->isExternal() && $read->extension === 'ass'
            && !Cast::toBool($values['convert_styled'] ?? ConvertAssToSrt::DEFAULT_CONVERT_STYLED, ConvertAssToSrt::DEFAULT_CONVERT_STYLED)) {
            $styling = $this->styledAss->stylingOfFile($read->path);
            if ($styling === AssStyling::NoEvents) {
                return SubtitleConvertPreview::failed($styling->description(), $read->fingerprint);
            }
            if ($styling !== null && $styling->isStyled()) {
                return SubtitleConvertPreview::failed($styling->description() . ' ' . NameMark::of(ConvertAssToSrt::STYLED_OPTION_LABEL) . ' is off.', $read->fingerprint);
            }
        }

        $converted = $this->convertPreview
            ->fromText($read->text, $name, $target, $values)
            ->log($this->resultHandler, __METHOD__);
        if ($converted->isFailure()) {
            $this->logger->notice(NameMark::fromStars('*Edit Subtitles* could not preview Convert on ') . $source->key() . ': ' . $converted->getMessage(), LogChannel::SUBTITLE_MANAGER);

            return SubtitleConvertPreview::failed(ReaderMessage::of($converted), $read->fingerprint);
        }

        $cleaned = null;
        if (!$source->isExternal() && Cast::toBool($values['clean_subtitle_text'] ?? ConvertAssToSrt::DEFAULT_CLEAN_SUBTITLE_TEXT, ConvertAssToSrt::DEFAULT_CLEAN_SUBTITLE_TEXT)) {
            $clean = $this->cleanPreview
                ->fromText($converted->getValue()['afterText'], SubtitleApplyGates::extractedTrackName($source, 'srt'), SubtitleCleaningOptions::fromValues($values, false), [])
                ->log($this->resultHandler, __METHOD__);
            if ($clean->isFailure()) {
                $this->logger->notice(NameMark::fromStars('*Edit Subtitles* could not preview the clean after Convert on ') . $source->key() . ': ' . $clean->getMessage(), LogChannel::SUBTITLE_MANAGER);

                return SubtitleConvertPreview::failed(ReaderMessage::of($clean), $read->fingerprint);
            }
            $cleaned = $clean->getValue();
        }

        return SubtitleConvertPreview::ready($read->extension, $target, $read->text, $converted->getValue(), $cleaned, $read->fingerprint);
    }

    /** @return array<string, mixed> the defaults of the Convert task for this source */
    private function defaultsOf(SubtitleSource $source): array
    {
        $defaults = [];
        foreach ($this->taskRegistry->forClass(SubtitleApplyAction::Convert->taskClass($source->origin, $source->format))?->getDefaultOptions() ?? [] as $key => $value) {
            $defaults[(string) $key] = $value;
        }

        return $defaults;
    }
}
