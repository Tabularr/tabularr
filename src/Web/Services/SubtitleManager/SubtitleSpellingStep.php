<?php

declare(strict_types=1);

namespace App\Web\Services\SubtitleManager;

use App\MediaProcessing\Subtitles\Inventory\SubtitleInventory;
use App\Realtime\Mercure\MercureSettings;
use App\Realtime\Mercure\MercureTopics;
use App\Tasks\SubtitleApply\SubtitleApplyRequest;
use App\Tasks\SubtitleApply\SubtitleApplyRouting;

/**
 * Builds the Spelling panel of Edit Subtitles: the cues the Edit panel shows, each with the image it was
 * read from, for a person who reads the text against the images.
 *
 * It is the Edit panel with images. Both steps show, change, and save one list of cues, so what a person
 * typed in one stands in the other, and {@see SubtitleEditStep} reads the cues for both.
 *
 * @phpstan-import-type CueImages from SubtitleCueImageFinder
 */
final readonly class SubtitleSpellingStep
{
    public function __construct(
        private SubtitleEditStep $editStep,
        private SubtitleCueImageFinder $images,
        private MercureSettings $mercureSettings,
    ) {}

    /**
     * What {@see SubtitleEditStep::panel()} gives, with `images`, and `imagesUrl`, where the end of a read the
     * images wait for is told.
     *
     * @param list<string> $excluded
     * @param array<array-key, string> $held
     * @return array{panel: array<string, mixed>, results: array<string, array{chips: list<array{text: string, kind: string}>, changed: bool, fingerprint: array{size: int, mtime: int, text?: string}|null}>, focus: string}
     */
    public function panel(SubtitleApplyRequest $request, SubtitleApplyRouting $routing, SubtitleInventory $inventory, array $excluded, string $focus, array $held = []): array
    {
        // The cues are read whether or not the page holds them, because they tell which track is theirs.
        $built = $this->editStep->panel($request, $routing, $inventory, $excluded, $focus);
        $panel = $built['panel'];
        $source = $built['focus'] === '' ? null : $inventory->find($built['focus']);
        $images = ['state' => 'none', 'reason' => '', 'track' => -1, 'letter' => 0, 'cues' => []];
        $imagesUrl = '';
        foreach ($panel['state'] === 'ready' ? $inventory->videos : [] as $video) {
            if ($source !== null && $video->videoId === $source->videoId) {
                $images = $this->images->find($video, $source, array_map(static fn(array $cue): array => ['start' => $cue['start'], 'text' => $cue['text']], $panel['cues']));
                $imagesUrl = $this->mercureSettings->subscribeUrl([MercureTopics::embeddedText($video->videoId)]);
                break;
            }
        }
        $text = $built['results'][$built['focus']]['fingerprint']['text'] ?? null;
        if ($text !== null && ($held[$built['focus']] ?? '') === $text) {
            $panel['cuesHeld'] = true;
            $panel['cues'] = [];
        }

        return ['panel' => ['images' => $images, 'imagesUrl' => $imagesUrl] + $panel, 'results' => $built['results'], 'focus' => $built['focus']];
    }
}
