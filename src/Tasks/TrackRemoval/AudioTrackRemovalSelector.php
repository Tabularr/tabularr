<?php

declare(strict_types=1);

namespace App\Tasks\TrackRemoval;

use App\Tasks\Batch\Results\FileReportDetail;
use App\Tasks\TrackEdit\AudioCodecMatcher;
use App\Tasks\TrackEdit\StreamKind;
use App\Tasks\TrackEdit\TrackFileSnapshot;
use App\Tasks\TrackEdit\TrackRoleDetector;
use App\Tasks\TrackEdit\TrackSnapshot;
use App\Tasks\TrackSelection\TrackSelectionRule;
use App\Tasks\TrackSelection\TrackSelector;

/** Selects audio in removal, keep, channel, role and missing-language order. */
final class AudioTrackRemovalSelector
{
    /** The name Remove Audio Tracks gives the positions option. */
    public const string POSITIONS_LABEL = 'Audio Positions to Remove';

    public function __construct(private readonly TrackRemovalLanguages $languages, private readonly TrackRoleDetector $roles, private readonly TrackSelector $selector) {}

    public function select(TrackFileSnapshot $file, AudioTrackRemovalOptions $options): TrackRemovalSelection
    {
        $removed = [];
        $details = [];
        $kindCount = count(array_filter($file->tracks, static fn(TrackSnapshot $track): bool => $track->streamKind === StreamKind::Audio));
        $rule = new TrackSelectionRule(positions: $options->positions);
        $hasRemovalRules = $options->languagesToKeep !== [] || $options->languagesToRemove !== []
            || $options->codecsToKeep !== [] || $options->codecsToRemove !== []
            || $options->minChannels > 0 || $options->maxChannels > 0 || $options->removeAudioDescription || $options->removeCommentary || $options->removeUntagged;
        foreach ($file->tracks as $track) {
            if ($track->streamKind !== StreamKind::Audio) {
                continue;
            }
            $reason = $this->reason($track, $file->originalLanguage, $options);
            $position = $this->selector->match($track, $kindCount, $rule, positionsLabel: self::POSITIONS_LABEL);
            if (!$position->selected) {
                $reason = null;
            } elseif ($options->positions !== [] && (!$hasRemovalRules || $reason !== null)) {
                $reason = $reason === null ? $position->reason : $reason . '; ' . $position->reason;
            }
            $details[] = FileReportDetail::text('Audio ' . ($track->streamKindOrder + 1)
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

    private function reason(TrackSnapshot $track, string $original, AudioTrackRemovalOptions $options): ?string
    {
        $tagged = !TrackRemovalLanguages::isUntagged($track->rawLanguage);
        return match (true) {
            $this->languages->matches($track->rawLanguage, $options->languagesToRemove, $original) => 'In Audio Languages to Remove',
            AudioCodecMatcher::matches($track, $options->codecsToRemove) => 'In Audio Codecs to Remove',
            $tagged && $options->languagesToKeep !== [] && !$this->languages->matches($track->rawLanguage, $options->languagesToKeep, $original) => 'Not in Audio Languages to Keep',
            $options->codecsToKeep !== [] && !AudioCodecMatcher::matches($track, $options->codecsToKeep) => 'Not in Audio Codecs to Keep',
            $track->channels !== null && $options->minChannels > 0 && $track->channels < $options->minChannels => 'Fewer than ' . $options->minChannels . ' channels',
            $track->channels !== null && $options->maxChannels > 0 && $track->channels > $options->maxChannels => 'More than ' . $options->maxChannels . ' channels',
            $options->removeCommentary && $this->roles->isCommentary($track) => 'Commentary',
            $options->removeAudioDescription && $this->roles->isDescriptiveAudio($track) => 'Audio description',
            $options->removeUntagged && !$tagged => 'Undetermined',
            default => null,
        };
    }
}
