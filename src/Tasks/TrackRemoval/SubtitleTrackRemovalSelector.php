<?php

declare(strict_types=1);

namespace App\Tasks\TrackRemoval;

use App\MediaProcessing\Subtitles\Inventory\SubtitleFormat;
use App\Tasks\Batch\Results\FileReportDetail;
use App\Tasks\TrackEdit\StreamKind;
use App\Tasks\TrackEdit\TrackFileSnapshot;
use App\Tasks\TrackEdit\TrackRoleDetector;
use App\Tasks\TrackEdit\TrackSnapshot;
use App\Tasks\TrackSelection\TrackSelectionRule;
use App\Tasks\TrackSelection\TrackSelector;

/** Selects subtitles while forced tracks bypass only the language rules. */
final class SubtitleTrackRemovalSelector
{
    /** The name Remove Subtitle Tracks gives the positions option. */
    public const string POSITIONS_LABEL = 'Subtitle Positions to Remove';

    public function __construct(private readonly TrackRemovalLanguages $languages, private readonly TrackRoleDetector $roles, private readonly TrackSelector $selector) {}

    public function select(TrackFileSnapshot $file, SubtitleTrackRemovalOptions $options): TrackRemovalSelection
    {
        $removed = [];
        $details = [];
        $kindCount = count(array_filter($file->tracks, static fn(TrackSnapshot $track): bool => $track->streamKind === StreamKind::Text));
        $rule = new TrackSelectionRule(positions: $options->positions);
        $hasRemovalRules = $options->languagesToKeep !== [] || $options->languagesToRemove !== []
            || $options->formatsToKeep !== [] || $options->formatsToRemove !== []
            || $options->removeSdh || $options->removeCommentary || $options->removeUntagged;
        foreach ($file->tracks as $track) {
            if ($track->streamKind !== StreamKind::Text) {
                continue;
            }
            $reason = $this->reason($track, $file->originalLanguage, $options);
            $position = $this->selector->match($track, $kindCount, $rule, positionsLabel: self::POSITIONS_LABEL);
            if (!$position->selected) {
                $reason = null;
            } elseif ($options->positions !== [] && (!$hasRemovalRules || $reason !== null)) {
                $reason = $reason === null ? $position->reason : $reason . '; ' . $position->reason;
            }
            $details[] = FileReportDetail::text('Subtitle ' . ($track->streamKindOrder + 1)
                . ($reason === null ? ' left unchanged: ' : ' selected: ')
                . ($reason ?? ($position->selected ? 'Outside removal options' : $position->reason)));
            if ($reason !== null) {
                $removed[] = new TrackRemovalMatch($track, $reason);
            }
        }
        return new TrackRemovalSelection(
            $removed,
            $this->languages->notice($options->languagesToKeep, $options->languagesToRemove, $file->originalLanguage),
            $details,
            $this->languages->keepNeedsMissingOriginal($options->languagesToKeep, $file->originalLanguage),
        );
    }

    private function reason(TrackSnapshot $track, string $original, SubtitleTrackRemovalOptions $options): ?string
    {
        $languageApplies = !TrackRemovalLanguages::isUntagged($track->rawLanguage) && !($options->keepForced && $this->roles->isForced($track));
        $format = SubtitleFormat::fromMediaInfo($track->format, $track->codecId)->value;
        return match (true) {
            $languageApplies && $this->languages->matches($track->rawLanguage, $options->languagesToRemove, $original) => 'In Subtitle Languages to Remove',
            in_array($format, $options->formatsToRemove, true) => 'In Subtitle Formats to Remove',
            $languageApplies && $options->languagesToKeep !== [] && !$this->languages->matches($track->rawLanguage, $options->languagesToKeep, $original) => 'Not in Subtitle Languages to Keep',
            $options->formatsToKeep !== [] && !in_array($format, $options->formatsToKeep, true) => 'Not in Subtitle Formats to Keep',
            $options->removeSdh && $this->roles->isSdh($track) => 'SDH',
            $options->removeCommentary && $this->roles->isCommentary($track) => 'Commentary',
            $options->removeUntagged && TrackRemovalLanguages::isUntagged($track->rawLanguage) => 'Undetermined',
            default => null,
        };
    }
}
