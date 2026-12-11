<?php

declare(strict_types=1);

namespace App\Tasks\TrackSelection;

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
     * whether Tabularr picked the subtitle and why. The collection narrows
     * when a Tracks option is set or the caller asks for its filters, and a per-file plan
     * replaces the run-wide choices.
     *
     * @param list<string> $languages
     * @param list<string> $formats
     */
    public function select(SubtitleTrackCollection $tracks, ?PlannedTracks $planned = null, array $languages = [], array $formats = [], bool $applyFilters = false): SubtitleTrackSelection
    {
        $rule = TrackTaskOption::rule($this->options);
        $selected = [];
        $details = [];
        foreach ($tracks as $index => $track) {
            $source = self::snapshot($track, $index);
            $match = $planned === null
                ? $this->selector->match($source, $track->getSourceKindCount() ?? $tracks->count(), $rule, $languages, $formats)
                : new TrackSelectionMatch(
                    $planned->includes($track),
                    $planned->includes($track) ? 'Per-file plan' : 'Outside per-file plan',
                    'the plan Edit Subtitles made for this video ' . ($planned->includes($track) ? 'includes it' : 'leaves it out'),
                );
            if ($match->selected) {
                $selected[] = $track;
            }
            $details[] = FileReportDetail::text('Tabularr ' . ($match->selected ? 'picked ' : 'did not pick ')
                . $this->selector->trackName($source, 'subtitle') . ', because ' . $match->because . '.');
        }
        return new SubtitleTrackSelection(
            $applyFilters || ($planned === null && $rule->isActive()) ? new SubtitleTrackCollection($selected) : $tracks,
            $details,
        );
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
