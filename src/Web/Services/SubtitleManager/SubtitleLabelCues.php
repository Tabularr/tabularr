<?php

declare(strict_types=1);

namespace App\Web\Services\SubtitleManager;

use App\MediaProcessing\Subtitles\Cues\Cue;
use App\MediaProcessing\Subtitles\Inventory\SubtitleInventory;
use App\MediaProcessing\Subtitles\Inventory\SubtitleSource;
use App\Realtime\Mercure\MercureSettings;
use App\Realtime\Mercure\MercureTopics;
use App\Web\Presenters\SubtitlePreviewPresenter;
use App\Web\Services\Subtitles\SubtitlePreviewState;

/**
 * The cues of one subtitle of the Label step, which the panel lists under its rows so a person
 * reads the text before labeling it. The list reads the subtitle as Basic Sync reads it, an
 * embedded track from the text Tabularr extracted, and changes nothing.
 *
 * @phpstan-type LabelCue array{n: int, start: string, lines: list<string>, class: string}
 * @phpstan-type LabelCues array{focus: string, name: string, external: bool, state: string, reason: string, mercureUrl: string, videoId: int, rows: list<LabelCue>}
 */
final readonly class SubtitleLabelCues
{
    public function __construct(
        private SubtitleSyncPreviewer $previewer,
        private MercureSettings $mercureSettings,
    ) {}

    /**
     * The cues of the subtitle `$focus` names when it is one of the rows, else of the first row.
     *
     * @param list<string> $rows the keys of the step's rows, in their order
     * @return LabelCues
     */
    public function of(SubtitleInventory $inventory, array $rows, string $focus): array
    {
        $focus = in_array($focus, $rows, true) ? $focus : ($rows[0] ?? '');
        $source = $focus === '' ? null : $inventory->find($focus);
        $video = null;
        foreach ($inventory->videos as $candidate) {
            if ($source !== null && $candidate->videoId === $source->videoId) {
                $video = $candidate;
                break;
            }
        }
        $cues = [
            'focus' => $source === null ? '' : $focus,
            'name' => $source === null ? '' : self::nameOf($source),
            'external' => $source?->isExternal() ?? false,
            'state' => 'empty',
            'reason' => '',
            'mercureUrl' => '',
            'videoId' => $video->videoId ?? 0,
            'rows' => [],
        ];
        if ($source === null || $video === null) {
            return $cues;
        }
        $preview = $this->previewer->preview($video, $source, null);
        $cues['state'] = $preview->state->value;
        $cues['reason'] = $preview->reason;
        if ($preview->state === SubtitlePreviewState::Pending) {
            $cues['mercureUrl'] = $this->mercureSettings->subscribeUrl([MercureTopics::embeddedText($video->videoId)]);
        }
        foreach ($preview->cues->cues ?? [] as $cue) {
            $cues['rows'][] = self::row($cue);
        }

        return $cues;
    }

    /** @return LabelCue */
    private static function row(Cue $cue): array
    {
        return [
            'n' => $cue->index,
            'start' => SubtitlePreviewPresenter::cueTime($cue->startMs),
            'lines' => $cue->text === '' ? [] : explode("\n", $cue->text),
            'class' => implode(' ', array_keys(array_filter(['is-italic' => $cue->italic, 'is-sound' => $cue->soundDescription, 'is-lyrics' => $cue->lyrics]))),
        ];
    }

    /** The name the list's bar shows: a file's name, or a track's number and title. */
    private static function nameOf(SubtitleSource $source): string
    {
        if ($source->isExternal()) {
            return $source->fileName;
        }

        return 'Track ' . ($source->streamOrder ?? '?') . ($source->title === '' ? '' : ', ' . $source->title);
    }
}
