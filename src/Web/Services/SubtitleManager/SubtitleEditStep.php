<?php

declare(strict_types=1);

namespace App\Web\Services\SubtitleManager;

use App\Core\Files\FileExtension;
use App\Core\Logging\LogChannel;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\ReaderMessage;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Subtitles\Editing\OneCueAtATime;
use App\MediaProcessing\Subtitles\Editing\SubtitleCueEditor;
use App\MediaProcessing\Subtitles\Inventory\SourceFingerprint;
use App\MediaProcessing\Subtitles\Inventory\SubtitleInventory;
use App\Realtime\Mercure\MercureSettings;
use App\Realtime\Mercure\MercureTopics;
use App\Tasks\SubtitleApply\SubtitleApplyRequest;
use App\Tasks\SubtitleApply\SubtitleApplyRouting;
use App\Tasks\SubtitleApply\SubtitleApplySelection;
use App\Web\Services\Subtitles\SubtitlePreviewState;

/**
 * Builds the Edit panel of Edit Subtitles: the cues of the focused subtitle as its file or its video
 * holds them, or of a track of a copy that waits in Staged Files as the run left it, which the page's
 * editor changes in the browser and sends back with the Apply. A track inside a library video comes
 * from the embedded text cache, so the panel says the video is being read until it is.
 *
 * The editor keeps a person's cues in the page, so a redraw draws the person's list over the
 * file's own. A list of an earlier version of the file never gets here, because {@see SubtitleEditFit}
 * takes it out first. A redraw that only brings the list on the left and the footer up to date names
 * the text of each subtitle whose cues the page holds, and `cuesHeld` says that the focused one still
 * has that text, so its cues are not sent again, which a subtitle of thousands would take seconds for.
 * The panel names the format, because the editor writes the text of a WebVTT cue for the video as the
 * file will hold it, and whether the subtitle goes into a video that shows one cue at a time, whose
 * overlapping cues a save shortens and joins.
 *
 * @phpstan-type EditCue array{key: string, start: int, end: int, text: string}
 * @phpstan-type RowResult array{chips: list<array{text: string, kind: string}>, changed: bool, fingerprint: array{size: int, mtime: int, text?: string}|null}
 * @phpstan-type EditPanel array{focus: string, videoName: string, name: string, position: int, total: int, previous: string, next: string, state: string, reason: string, videoId: int, format: string, oneCueAtATime: bool, language: string, mercureUrl: string, cuesHeld: bool, spellingRefusal: string, cues: list<EditCue>}
 */
final readonly class SubtitleEditStep
{
    public function __construct(
        private SubtitleStepTextReader $textReader,
        private SubtitleCueEditor $cueEditor,
        private ResultHandler $resultHandler,
        private LoggerInterface $logger,
        private MercureSettings $mercureSettings,
        private LanguageUtils $languages,
    ) {}

    /** @return array{text: string, kind: string} what an Apply makes of one subtitle's cues */
    private static function chip(SubtitleApplySelection $selection): array
    {
        return match (true) {
            $selection->editedCues === null => ['text' => 'No Change', 'kind' => 'muted'],
            $selection->hasNoCueLeft() => ['text' => 'No Cue Left', 'kind' => 'warn'],
            default => ['text' => 'Edited', 'kind' => 'note'],
        };
    }

    /**
     * @param list<string> $excluded
     * @param array<array-key, string> $held the text of each subtitle whose cues the page holds, as {@see SourceFingerprint} tells it
     * @return array{panel: EditPanel, results: array<string, RowResult>, focus: string}
     */
    public function panel(SubtitleApplyRequest $request, SubtitleApplyRouting $routing, SubtitleInventory $inventory, array $excluded, string $focus, array $held = []): array
    {
        $refused = array_column($routing->refused, 'key');
        $keys = [];
        $results = [];
        foreach ($request->selections as $selection) {
            // A subtitle whose cues a person took away is refused, and stays in the step, so the person can bring one back.
            $stays = $selection->hasNoCueLeft() || !in_array($selection->key, $refused, true);
            if (in_array($selection->key, $excluded, true) || !$stays || $inventory->find($selection->key) === null) {
                continue;
            }
            $keys[] = $selection->key;
            $fingerprint = $selection->fingerprint();
            $results[$selection->key] = [
                'chips' => [self::chip($selection)],
                'changed' => $selection->editedCues !== null && !$selection->hasNoCueLeft(),
                // A subtitle that is not shown now keeps the date and the text the page knows.
                'fingerprint' => $fingerprint === null ? null : new SourceFingerprint($fingerprint->size, $fingerprint->mtime, $selection->readText)->toPage(),
            ];
        }
        $focus = in_array($focus, $keys, true) ? $focus : ($keys[0] ?? '');
        $position = array_search($focus, $keys, true);
        $source = $focus === '' ? null : $inventory->find($focus);
        $video = null;
        foreach ($inventory->videos as $candidate) {
            if ($source !== null && $candidate->videoId === $source->videoId) {
                $video = $candidate;
                break;
            }
        }
        $panel = [
            'focus' => $focus,
            'videoName' => $video === null ? '' : ($video->episodeCode() !== '' ? $video->episodeCode() : $video->titleName),
            'name' => $source?->displayName($this->languages) ?? '',
            'position' => $position === false ? 0 : $position + 1,
            'total' => count($keys),
            'previous' => $position === false ? '' : ($keys[$position - 1] ?? ''),
            'next' => $position === false ? '' : ($keys[$position + 1] ?? ''),
            'state' => 'empty',
            'reason' => '',
            'videoId' => $video === null ? 0 : $video->videoId,
            'format' => $source === null ? '' : $source->format->sidecarExtension(),
            'oneCueAtATime' => $source !== null && !$source->isExternal() && OneCueAtATime::isShownBy(FileExtension::of($source->path)),
            // The waveform draws the video's audio track in this language where it has one.
            'language' => $source->languageCode ?? '',
            // A waveform read the strip waits for says how far it got, and when it ended, here.
            'mercureUrl' => $video === null ? '' : $this->mercureSettings->subscribeUrl([MercureTopics::waveforms($video->videoId)]),
            'cuesHeld' => false,
            // Why the same cues cannot be shown beside their images, which the button to Spelling says.
            'spellingRefusal' => $source === null ? '' : SubtitleActionRules::spelling($source, $video),
            'cues' => [],
        ];
        if ($source === null || $video === null) {
            return ['panel' => $panel, 'results' => $results, 'focus' => $focus];
        }

        $read = $this->textReader->read($video, $source);
        if ($read->state === SubtitlePreviewState::Pending) {
            $panel['state'] = 'pending';
            $panel['mercureUrl'] = $this->mercureSettings->subscribeUrl([MercureTopics::embeddedText($video->videoId)]);

            return ['panel' => $panel, 'results' => $results, 'focus' => $focus];
        }
        if (!$read->isRead()) {
            $panel['state'] = 'failed';
            $panel['reason'] = $read->reason;

            return ['panel' => $panel, 'results' => $results, 'focus' => $focus];
        }
        $fingerprint = $read->fingerprint;
        if (isset($results[$focus])) {
            $results[$focus]['fingerprint'] = $fingerprint?->toPage();
        }
        if ($fingerprint?->text !== null && ($held[$focus] ?? '') === $fingerprint->text) {
            $panel['state'] = 'ready';
            $panel['cuesHeld'] = true;

            return ['panel' => $panel, 'results' => $results, 'focus' => $focus];
        }
        // A track is named by its format, because its path is the video that holds it.
        $cues = $this->cueEditor->cues($read->text, $source->isExternal() ? $source->path : 'track.' . $read->extension)->log($this->resultHandler, __METHOD__);
        if ($cues->isFailure()) {
            $this->logger->notice(NameMark::fromStars('*Edit Subtitles* could not read the cues of ') . $source->key() . ': ' . $cues->getMessage(), LogChannel::SUBTITLE_MANAGER);
            $panel['state'] = 'failed';
            $panel['reason'] = ReaderMessage::of($cues);

            return ['panel' => $panel, 'results' => $results, 'focus' => $focus];
        }
        $panel['state'] = 'ready';
        $panel['cues'] = $cues->getValue();

        return ['panel' => $panel, 'results' => $results, 'focus' => $focus];
    }
}
