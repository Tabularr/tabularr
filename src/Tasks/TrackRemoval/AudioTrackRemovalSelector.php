<?php

declare(strict_types=1);

namespace App\Tasks\TrackRemoval;

use App\Core\Utils\CountFormatter;
use App\Core\Utils\ListWords;
use App\Core\Utils\NameMark;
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
                $because ?? ($position->selected ? $this->keptBecause($track, $file->originalLanguage, $options) ?? self::NOTHING_REMOVES_IT : $position->because),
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
        $channels = self::hasChannels($track) . ', ';
        return match (true) {
            $this->languages->matches($track->rawLanguage, $options->languagesToRemove, $original) => ['In Audio Languages to Remove', $language . 'in Audio Languages to Remove'],
            AudioCodecMatcher::matches($track, $options->codecsToRemove) => ['In Audio Codecs to Remove', $codec . 'in Audio Codecs to Remove'],
            $tagged && $options->languagesToKeep !== [] && !$this->languages->matches($track->rawLanguage, $options->languagesToKeep, $original) => ['Not in Audio Languages to Keep', $language . 'not in Audio Languages to Keep'],
            $options->codecsToKeep !== [] && !AudioCodecMatcher::matches($track, $options->codecsToKeep) => ['Not in Audio Codecs to Keep', $codec . 'not in Audio Codecs to Keep'],
            $track->channels !== null && $options->minChannels > 0 && $track->channels < $options->minChannels => ['Fewer than ' . $options->minChannels . ' channels', $channels . NameMark::fromStars('fewer than *Minimum Channels to Keep*, which is ') . $options->minChannels],
            $track->channels !== null && $options->maxChannels > 0 && $track->channels > $options->maxChannels => ['More than ' . $options->maxChannels . ' channels', $channels . NameMark::fromStars('more than *Maximum Channels to Keep*, which is ') . $options->maxChannels],
            $options->removeCommentary && $this->roles->isCommentary($track) => ['Commentary', NameMark::fromStars('it is a commentary track, which *Remove Commentary Tracks* removes')],
            $options->removeAudioDescription && $this->roles->isDescriptiveAudio($track) => ['Audio description', NameMark::fromStars('it is an audio description track, which *Remove Audio Description Tracks* removes')],
            $options->removeUntagged && !$tagged => ['Undetermined', NameMark::fromStars('it has no language, and *Remove Undetermined Audio* is on')],
            default => null,
        };
    }

    /**
     * Each setting that keeps a track no rule removes, in the words its note gives, as in "its
     * language, English, is in Audio Languages to Keep", or null when no setting names the track.
     */
    private function keptBecause(TrackSnapshot $track, string $original, AudioTrackRemovalOptions $options): ?string
    {
        $because = [];
        if (TrackRemovalLanguages::isUntagged($track->rawLanguage)) {
            $because[] = NameMark::fromStars('it has no language, and *Remove Undetermined Audio* is off');
        } elseif ($options->languagesToKeep !== []) {
            $because[] = $this->languages->keptBy($track->rawLanguage, self::named($this->selector->languageName($track->rawLanguage), $track->rawLanguage), $options->languagesToKeep, $original, 'Audio Languages to Keep');
        }
        if ($options->codecsToKeep !== [] && AudioCodecMatcher::matches($track, $options->codecsToKeep)) {
            $because[] = 'its codec, ' . self::named(TrackSelector::audioFormat($track), $track->format) . NameMark::fromStars(', is in *Audio Codecs to Keep*');
        }
        if ($track->channels !== null) {
            $because[] = match (true) {
                $options->minChannels > 0 && $options->maxChannels > 0 => self::hasChannels($track) . ', Minimum Channels to Keep is ' . $options->minChannels . ', and Maximum Channels to Keep is ' . $options->maxChannels,
                $options->minChannels > 0 => self::hasChannels($track) . ', and Minimum Channels to Keep is ' . $options->minChannels,
                $options->maxChannels > 0 => self::hasChannels($track) . ', and Maximum Channels to Keep is ' . $options->maxChannels,
                default => null,
            };
        }
        $because = array_values(array_filter($because, static fn(?string $clause): bool => $clause !== null));

        return $because === [] ? null : ListWords::joined($because);
    }

    /** How many channels the track has, as a note says it, as in "it has 6 channels" or "it has 1 channel". */
    private static function hasChannels(TrackSnapshot $track): string
    {
        return 'it has ' . CountFormatter::withNoun($track->channels ?? 0, 'channel', 'channels');
    }

    /** A value as a note names it, its tag as written when it has no name, or "none". */
    private static function named(string $name, string $raw): string
    {
        return $name !== '' ? $name : (trim($raw) !== '' ? trim($raw) : 'none');
    }
}
