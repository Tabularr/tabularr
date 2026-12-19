<?php

declare(strict_types=1);

namespace App\Tasks\TrackSelection;

use App\Core\Utils\NameMark;
use App\MediaProcessing\Subtitles\PlannedTracks;
use App\MediaProcessing\Subtitles\SubtitleTrack;
use App\MediaProcessing\Subtitles\SubtitleTrackCollection;
use App\Tasks\Batch\Results\FileReportDetail;
use App\Tasks\Execution\TaskRunOptions;
use App\Tasks\TrackEdit\StreamKind;
use App\Tasks\TrackEdit\TrackFlagState;
use App\Tasks\TrackEdit\TrackSnapshot;

/** Adapts subtitle metadata to the shared selector before any kind positions can be lost. */
final class SubtitleTrackSelectionFactory
{
    public function __construct(private readonly TaskRunOptions $options, private readonly TrackSelector $selector) {}

    /**
     * Decides every subtitle track and keeps a report line for each, which says in plain words
     * whether Tabularr picked the subtitle and why. The collection narrows when a Tracks option is
     * set or the caller asks for its filters, and a per-file plan replaces the run-wide choices.
     *
     * A conversion that also cleans the video's other subtitles names their formats in
     * `$cleanFormats` and the option that turns that on in `$cleanOption`. A track picked for one
     * of those formats alone says it is cleaned beside the conversion, and
     * {@see withoutConversion()} says it is not picked when nothing is
     * converted, because the cleaning runs only beside a conversion.
     *
     * @param list<string> $languages
     * @param list<string> $formats
     * @param list<string> $cleanFormats
     */
    public function select(SubtitleTrackCollection $tracks, ?PlannedTracks $planned = null, array $languages = [], array $formats = [], bool $applyFilters = false, array $cleanFormats = [], string $cleanOption = ''): SubtitleTrackSelection
    {
        $rule = TrackTaskOption::rule($this->options);
        $onlyCleaned = array_values(array_diff($cleanFormats, $formats));
        $allFormats = $onlyCleaned === [] ? $formats : array_values(array_unique([...$formats, ...$onlyCleaned]));
        $selected = [];
        $details = [];
        $withoutConversion = [];
        foreach ($tracks as $index => $track) {
            $source = self::snapshot($track, $index);
            $count = $track->getSourceKindCount() ?? $tracks->count();
            $match = $planned === null
                ? $this->selector->match($source, $count, $rule, $languages, $allFormats)
                : new TrackSelectionMatch(
                    $planned->includes($track),
                    $planned->includes($track) ? 'Per-file plan' : 'Outside per-file plan',
                    NameMark::fromStars('the plan *Edit Subtitles* made for this video ') . ($planned->includes($track) ? 'includes it' : 'leaves it out'),
                );
            if ($match->selected) {
                $selected[] = $track;
            }
            $name = $this->selector->trackName($source, 'subtitle', strtoupper($track->getExtension()));
            if ($planned === null && $match->selected && in_array(strtolower($track->getExtension()), $onlyCleaned, true)) {
                $because = $this->selector->match($source, $count, $rule, $languages)->because;
                $details[] = FileReportDetail::text(TrackSelector::note($name, true, $cleanOption . ' is on'
                    . ($because === TrackSelector::NOTHING_LEAVES_IT_OUT ? '' : ' and ' . $because), ' to clean beside the conversion'));
                $withoutConversion[count($details) - 1] = $name;
                continue;
            }
            $because = $planned === null && $match->selected && $onlyCleaned !== []
                ? $this->selector->match($source, $count, $rule, $languages, $formats)->because
                : $match->because;
            $details[] = FileReportDetail::text(TrackSelector::note($name, $match->selected, $because));
        }
        return new SubtitleTrackSelection(
            $applyFilters || ($planned === null && $rule->isActive()) ? new SubtitleTrackCollection($selected) : $tracks,
            $details,
            $withoutConversion,
        );
    }

    /**
     * The same selection for a video that has nothing to convert, where each track picked only to
     * be cleaned beside the conversion says Tabularr did not pick it, because the cleaning runs only
     * beside a conversion. `$missing` says what the video lacks, as in "the video has no English
     * VTT subtitle to convert".
     */
    public function withoutConversion(SubtitleTrackSelection $selection, string $missing): SubtitleTrackSelection
    {
        $details = [];
        foreach ($selection->details as $index => $detail) {
            $name = $selection->cleanedBesideConversion[$index] ?? null;
            $details[] = $name === null ? $detail : FileReportDetail::text(TrackSelector::note($name, false, $missing . ', and Tabularr cleans the other subtitles only beside a conversion'));
        }

        return new SubtitleTrackSelection($selection->tracks, $details);
    }

    /** Preserves source identity, kind position and flags for the shared matcher. */
    private static function snapshot(SubtitleTrack $track, int $index): TrackSnapshot
    {
        $flags = [];
        foreach (['forced' => $track->isForced(), 'hearing_impaired' => $track->isHearingImpaired(), 'commentary' => $track->isCommentary(), 'default' => $track->isDefault()] as $key => $value) {
            $flags[$key] = $value ? TrackFlagState::KnownTrue : TrackFlagState::KnownFalse;
        }
        $language = $track->getLanguageTag() !== '' ? $track->getLanguageTag() : $track->getLanguage();
        return new TrackSnapshot(
            $track->getUid(),
            StreamKind::Text,
            $track->getStreamOrder() ?? $track->getId(),
            $track->getSourceKindOrder() ?? $index,
            $language,
            $language,
            $track->getTitle(),
            $track->getExtension(),
            null,
            '',
            '',
            $flags,
        );
    }
}
