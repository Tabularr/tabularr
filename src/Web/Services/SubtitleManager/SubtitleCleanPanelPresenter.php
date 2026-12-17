<?php

declare(strict_types=1);

namespace App\Web\Services\SubtitleManager;

use App\Config\Config;
use App\Core\Utils\LanguageUtils;
use App\MediaProcessing\Subtitles\Cleaning\SavedCleaningStrings;
use App\MediaProcessing\Subtitles\Cleaning\SubtitleCleaningOptions;
use App\MediaProcessing\Subtitles\Inventory\SubtitleFormat;
use App\MediaProcessing\Subtitles\Inventory\SubtitleInventory;
use App\MediaProcessing\Subtitles\Inventory\SubtitleSource;
use App\MediaProcessing\Subtitles\Inventory\VideoSubtitles;
use App\Realtime\Mercure\MercureSettings;
use App\Realtime\Mercure\MercureTopics;
use App\Web\Presenters\Diff\CueDiff;
use App\Web\Services\Subtitles\SubtitlePreviewState;

/**
 * The Clean panel of step 2: the file the preview shows, the way to the next one, the kinds
 * the cleaner found and the diff, and the result the left column shows for that file.
 *
 * One subtitle is previewed per request, the focused one, because a preview reads its file
 * and a scope can hold a season on a share. The left column keeps what earlier requests
 * found, which `app/subtitle-diff` remembers.
 *
 * @phpstan-import-type StepOptionsView from SubtitleStepOptions
 * @phpstan-type RowResult array{chips: list<array{text: string, kind: string}>, changed: bool, fingerprint: array{size: int, mtime: int}|null}
 * @phpstan-type CleanPanel array{focus: string, external: bool, videoName: string, name: string, position: int, total: int, previous: string, next: string, state: string, reason: string, resetChoices: bool, mercureUrl: string, skipped: string, playerKind: string, diff: CueDiff|null, options: StepOptionsView, videoId: int, result: RowResult|null}
 */
final readonly class SubtitleCleanPanelPresenter
{
    public function __construct(
        private LanguageUtils $languageUtils,
        private MercureSettings $mercureSettings,
        private Config $config,
    ) {}

    /**
     * @param list<string> $keys the subtitles the Clean processes, in the left column's order
     * @param StepOptionsView $options
     * @param array<string, 'keep'|'remove'> $choices the focused subtitle's Keep and Remove choices
     * @param array<string, string> $edits the focused subtitle's cues a person edited
     * @return CleanPanel
     */
    public function present(
        SubtitleInventory    $inventory,
        array                $keys,
        string               $focus,
        ?SubtitleStepPreview $preview,
        array                $options,
        array                $choices,
        array                $edits = [],
    ): array {
        $position = array_search($focus, $keys, true);
        $source = $position === false ? null : $inventory->find($focus);
        $video = $source === null ? null : self::videoOf($inventory, $source->videoId);
        if ($position === false || $source === null || $video === null || $preview === null) {
            return self::empty($options, count($keys));
        }

        // The cleaner refuses a choice that no longer names one cue of the file.
        $staleChoices = $preview->state === SubtitlePreviewState::Failed && $preview->clean === null && ($choices !== [] || $edits !== []) && $preview->fingerprint !== null;
        $clean = $preview->clean;
        $diff = null;
        if ($clean !== null && $clean['skipped'] === '') {
            // The saved strings join the step's own, as in the clean the preview ran, so a cue whose
            // text either list holds offers no Always Keep or Always Remove.
            $values = SavedCleaningStrings::joinedWith($this->config, SubtitleCleaningOptions::fromValues($options['values']));
            $threshold = $source->isExternal() ? $values->purgeThreshold : SubtitleCleaningOptions::DEFAULT_PURGE_THRESHOLD;
            $diff = SubtitleCleanDiff::rows($clean['before'], $clean['after'], $clean['changes'], $clean['wouldWrite'], $choices, $threshold, $edits, $values, $source->format->value);
        }

        return [
            'focus' => $focus,
            'external' => $source->isExternal(),
            'videoName' => $video->episodeCode() !== '' ? $video->episodeCode() : $video->titleName,
            'name' => $this->nameOf($source),
            'position' => $position + 1,
            'total' => count($keys),
            'previous' => $keys[$position - 1] ?? '',
            'next' => $keys[$position + 1] ?? '',
            'state' => $preview->state->value,
            'reason' => $staleChoices ? 'The choices and edits you made no longer match this subtitle, which changed after you made them.' : $preview->reason,
            'resetChoices' => $staleChoices,
            'mercureUrl' => $preview->state === SubtitlePreviewState::Pending
                ? $this->mercureSettings->subscribeUrl([MercureTopics::embeddedText($video->videoId)])
                : '',
            'skipped' => $clean['skipped'] ?? '',
            'playerKind' => in_array($source->format, [SubtitleFormat::Ass, SubtitleFormat::Ssa], true) ? 'ass' : 'text',
            'diff' => $diff,
            'options' => $options,
            'videoId' => $video->videoId,
            'result' => self::result($source, $preview, $diff),
        ];
    }

    /**
     * What the left column shows for the previewed subtitle: how many cues are removed,
     * corrected and flagged, and for an embedded track that the video is rewritten.
     *
     * @return RowResult|null
     */
    private static function result(SubtitleSource $source, SubtitleStepPreview $preview, ?CueDiff $diff): ?array
    {
        if ($preview->state !== SubtitlePreviewState::Ready) {
            return null;
        }
        $fingerprint = $preview->fingerprint === null ? null : ['size' => $preview->fingerprint->size, 'mtime' => $preview->fingerprint->mtime];
        if ($diff === null) {
            return ['chips' => [['text' => 'Skipped', 'kind' => 'muted']], 'changed' => false, 'fingerprint' => $fingerprint];
        }

        $removed = $diff->count('removed');
        $flagged = $diff->count('warning') + $diff->count('always_warn');
        $corrected = $diff->count('corrected');
        $trimmed = $diff->count('trimmed');
        $chips = [];
        if ($removed > 0) {
            $chips[] = ['text' => $removed . ' removed', 'kind' => 'danger'];
        }
        if ($trimmed > 0) {
            $chips[] = ['text' => $trimmed . ' trimmed', 'kind' => 'danger'];
        }
        if ($corrected > 0) {
            $chips[] = ['text' => $corrected . ' corrected', 'kind' => 'note'];
        }
        if ($flagged > 0) {
            $chips[] = ['text' => $flagged . ' flagged', 'kind' => 'warn'];
        }
        if ($chips === []) {
            $chips[] = ['text' => 'No Change', 'kind' => 'muted'];
        }
        $changed = $removed + $trimmed + $corrected > 0;
        if ($changed && !$source->isExternal()) {
            $chips[] = ['text' => 'Extracted, cleaned, and put back', 'kind' => 'note'];
        }

        return ['chips' => $chips, 'changed' => $changed, 'fingerprint' => $fingerprint];
    }

    /** The name the file bar shows: the external file's name, or the track's language, number and format. */
    private function nameOf(SubtitleSource $source): string
    {
        if ($source->isExternal()) {
            return $source->fileName;
        }
        $language = $source->languageName($this->languageUtils) ?: 'No language';
        $parts = [$source->title !== '' ? $source->title : $language, 'Track ' . ($source->streamOrder ?? '?'), $source->format->label()];

        return implode(', ', $parts);
    }

    private static function videoOf(SubtitleInventory $inventory, int $videoId): ?VideoSubtitles
    {
        foreach ($inventory->videos as $video) {
            if ($video->videoId === $videoId) {
                return $video;
            }
        }

        return null;
    }

    /**
     * @param StepOptionsView $options
     * @return CleanPanel
     */
    private static function empty(array $options, int $total): array
    {
        return [
            'focus' => '',
            'external' => false,
            'videoName' => '',
            'name' => '',
            'position' => 0,
            'total' => $total,
            'previous' => '',
            'next' => '',
            'state' => 'empty',
            'reason' => '',
            'resetChoices' => false,
            'mercureUrl' => '',
            'skipped' => '',
            'playerKind' => 'text',
            'diff' => null,
            'options' => $options,
            'videoId' => 0,
            'result' => null,
        ];
    }
}
