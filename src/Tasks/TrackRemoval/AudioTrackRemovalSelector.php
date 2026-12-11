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

    /** Why a track no removal option names stays, in the words its note gives. */
    private const string NOTHING_REMOVES_IT = 'no removal option names it';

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
            [$reason, $because] = $this->reason($track, $file->originalLanguage, $options) ?? [null, null];
            $position = $this->selector->match($track, $kindCount, $rule, positionsLabel: self::POSITIONS_LABEL);
            if (!$position->selected) {
                $reason = null;
                $because = null;
            } elseif ($options->positions !== [] && (!$hasRemovalRules || $reason !== null)) {
                $reason = $reason === null ? $position->reason : $reason . '; ' . $position->reason;
                $because = $because === null ? $position->because : $because . ' and ' . $position->because;
            }
            $name = $this->selector->trackName($track, 'audio', TrackSelector::audioFormat($track));
            $details[] = FileReportDetail::text(TrackSelector::note(
                $name,
                $reason !== null,
                $because ?? ($position->selected ? self::NOTHING_REMOVES_IT : $position->because),
                ' to remove',
            ));
            if ($reason !== null) {
                $removed[] = new TrackRemovalMatch($track, $reason, $name, $because ?? '');
            }
        }
        return new TrackRemovalSelection(
            $removed,
            $this->languages->notice($options->languagesToKeep, $options->languagesToRemove, $file->originalLanguage),
            $details,
            $this->languages->keepNeedsMissingOriginal($options->languagesToKeep, $file->originalLanguage),
        );
    }

    /**
     * The first rule that removes the track, as the option it names and in plain words, or null
     * when no rule removes it.
     *
     * @return array{string, string}|null
     */
    private function reason(TrackSnapshot $track, string $original, AudioTrackRemovalOptions $options): ?array
    {
        $tagged = !TrackRemovalLanguages::isUntagged($track->rawLanguage);
        $language = 'its language, ' . self::named($this->selector->languageName($track->rawLanguage), $track->rawLanguage) . ', is ';
        $codec = 'its codec, ' . self::named(TrackSelector::audioFormat($track), $track->format) . ', is ';
        $channels = 'it has ' . $track->channels . ' channels, ';
        return match (true) {
            $this->languages->matches($track->rawLanguage, $options->languagesToRemove, $original) => ['In Audio Languages to Remove', $language . 'in Audio Languages to Remove'],
            AudioCodecMatcher::matches($track, $options->codecsToRemove) => ['In Audio Codecs to Remove', $codec . 'in Audio Codecs to Remove'],
            $tagged && $options->languagesToKeep !== [] && !$this->languages->matches($track->rawLanguage, $options->languagesToKeep, $original) => ['Not in Audio Languages to Keep', $language . 'not in Audio Languages to Keep'],
            $options->codecsToKeep !== [] && !AudioCodecMatcher::matches($track, $options->codecsToKeep) => ['Not in Audio Codecs to Keep', $codec . 'not in Audio Codecs to Keep'],
            $track->channels !== null && $options->minChannels > 0 && $track->channels < $options->minChannels => ['Fewer than ' . $options->minChannels . ' channels', $channels . 'fewer than Minimum Channels to Keep, which is ' . $options->minChannels],
            $track->channels !== null && $options->maxChannels > 0 && $track->channels > $options->maxChannels => ['More than ' . $options->maxChannels . ' channels', $channels . 'more than Maximum Channels to Keep, which is ' . $options->maxChannels],
            $options->removeCommentary && $this->roles->isCommentary($track) => ['Commentary', 'it is a commentary track, which Remove Commentary Tracks removes'],
            $options->removeAudioDescription && $this->roles->isDescriptiveAudio($track) => ['Audio description', 'it is an audio description track, which Remove Audio Description Tracks removes'],
            $options->removeUntagged && !$tagged => ['Undetermined', 'it has no language, and Remove Undetermined Audio is on'],
            default => null,
        };
    }

    /** A value as a note names it, its tag as written when it has no name, or "none". */
    private static function named(string $name, string $raw): string
    {
        return $name !== '' ? $name : (trim($raw) !== '' ? trim($raw) : 'none');
    }
}
