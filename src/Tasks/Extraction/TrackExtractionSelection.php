<?php

declare(strict_types=1);

namespace App\Tasks\Extraction;

use App\Core\Utils\NameMark;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\LanguageMatcher;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\ListWords;
use App\MediaInfo\Models\MediaInfoRecord;
use App\MediaInfo\StillImageFormat;
use App\MediaProcessing\Extraction\ExtractionTrack;
use App\Tasks\TrackEdit\AudioCodecMatcher;
use App\Tasks\TrackEdit\StreamKind;
use App\Tasks\TrackEdit\TrackFileSnapshot;
use App\Tasks\TrackEdit\TrackRoleDetector;
use App\Tasks\TrackEdit\TrackSnapshot;
use App\Tasks\TrackSelection\TrackSelectionMatch;
use App\Tasks\TrackSelection\TrackSelectionRule;
use App\Tasks\TrackSelection\TrackSelector;

/** Selects stored tracks and confirms their current container identities before extraction. */
final class TrackExtractionSelection
{
    public const string RESCAN_MESSAGE = "The file's tracks differ from its MediaInfo. Rescan the file, then run the task again.";

    public function __construct(
        private readonly LanguageMatcher $languages,
        private readonly LanguageUtils $languageUtils,
        private readonly TrackRoleDetector $roles,
        private readonly TrackSelector $selector,
    ) {}

    /**
     * @param list<string> $languages
     * @param list<string> $codecs
     * @return list<TrackSnapshot>
     */
    public function select(TrackFileSnapshot $snapshot, bool $video, array $languages, array $codecs, bool $commentary, TrackSelectionRule $rule = new TrackSelectionRule()): array
    {
        $kind = $video ? StreamKind::Video : StreamKind::Audio;
        $kindCount = count(array_filter($snapshot->tracks, static fn(TrackSnapshot $track): bool => $track->streamKind === $kind));
        return array_values(array_filter($snapshot->tracks, function (TrackSnapshot $track) use ($kind, $video, $languages, $codecs, $commentary, $rule, $kindCount): bool {
            if ($track->streamKind !== $kind || ($video && StillImageFormat::isImage($track->format))) {
                return false;
            }
            if ($video) {
                return true;
            }
            return $this->decision($track, $kindCount, $languages, $codecs, $commentary, $rule)->selected;
        }));
    }

    /** The note an audio track's decision gives in the file report, as in "Tabularr picked audio 1 (English, AAC), because ...". */
    public function note(TrackSnapshot $track, TrackSelectionMatch $decision): string
    {
        return TrackSelector::note($this->selector->trackName($track, 'audio', TrackSelector::audioFormat($track)), $decision->selected, $decision->because);
    }

    /**
     * Decides one audio track and names the choice that decided it, for the file report.
     *
     * @param list<string> $languages
     * @param list<string> $codecs
     */
    public function decision(TrackSnapshot $track, int $kindCount, array $languages, array $codecs, bool $commentary, TrackSelectionRule $rule): TrackSelectionMatch
    {
        $languageName = $this->selector->languageName($track->rawLanguage);
        $language = 'its language, ' . ($languageName !== '' ? $languageName : 'none') . ', is ';
        $codecName = TrackSelector::audioFormat($track);
        $codec = 'its codec, ' . ($codecName !== '' ? $codecName : 'unknown') . ', is ';
        if (!$commentary && ($this->roles->isCommentary($track) || $this->roles->isDescriptiveAudio($track))) {
            $role = $this->roles->isCommentary($track) ? 'a commentary track' : 'an audio description track';

            return new TrackSelectionMatch(false, 'Extract Commentary Tracks is off', 'it is ' . $role . ', and Extract Commentary Tracks is off');
        }
        if ($languages !== [] && !$this->languages->matches($track->rawLanguage, $languages)) {
            return new TrackSelectionMatch(false, NameMark::fromStars('Outside *Track Languages to Extract*: ') . implode(', ', $languages), $language . 'not in Track Languages to Extract');
        }
        if ($codecs !== [] && !AudioCodecMatcher::matches($track, $codecs)) {
            return new TrackSelectionMatch(false, NameMark::fromStars('Outside *Audio Codecs to Extract*: ') . implode(', ', $codecs), $codec . 'not in Audio Codecs to Extract');
        }
        $match = $this->selector->match($track, $kindCount, $rule);
        $because = array_values(array_filter([
            $languages === [] ? '' : $language . 'in Track Languages to Extract',
            $codecs === [] ? '' : $codec . 'in Audio Codecs to Extract',
            $match->because === TrackSelector::NOTHING_LEAVES_IT_OUT ? '' : $match->because,
        ], static fn(string $clause): bool => $clause !== ''));

        return new TrackSelectionMatch(
            $match->selected,
            $match->reason
            . ($languages === [] ? '' : NameMark::fromStars('; *Track Languages to Extract*: ') . implode(', ', $languages))
            . ($codecs === [] ? '' : NameMark::fromStars('; *Audio Codecs to Extract*: ') . implode(', ', $codecs)),
            !$match->selected ? $match->because : ($because === [] ? TrackSelector::NOTHING_LEAVES_IT_OUT : ListWords::joined($because)),
        );
    }

    /**
     * @param list<TrackSnapshot> $selected
     * @param array<array-key, mixed> $metadata
     * @return Result<list<ExtractionTrack>>
     */
    public function confirm(TrackFileSnapshot $snapshot, array $selected, MediaInfoRecord $record, array $metadata): Result
    {
        $rawTracks = $metadata['tracks'] ?? null;
        if (!is_array($rawTracks)) {
            return Result::invalidMetadataFailure(self::RESCAN_MESSAGE);
        }
        $matroska = in_array($snapshot->container, ['mkv', 'mka', 'webm', 'matroska'], true);
        $confirmed = [];
        foreach ($selected as $source) {
            $kind = $source->streamKind === StreamKind::Audio ? 'audio' : 'video';
            $stored = array_values(array_filter($snapshot->tracks, static fn(TrackSnapshot $track): bool => $track->streamKind === $source->streamKind && !StillImageFormat::isImage($track->format)));
            $current = array_values(array_filter($rawTracks, static fn(mixed $raw): bool => is_array($raw) && ($raw['type'] ?? null) === $kind && !StillImageFormat::isImage(Cast::toString($raw['codec'] ?? null))));
            if (!$matroska && count($stored) !== count($current)) {
                return Result::invalidMetadataFailure(self::RESCAN_MESSAGE);
            }
            $match = null;
            if ($matroska) {
                foreach ($current as $raw) {
                    if (is_array($raw) && Cast::toIntOrNull($raw['id'] ?? null) === $source->streamOrder) {
                        $match = $raw;
                        break;
                    }
                }
            } else {
                foreach ($stored as $position => $track) {
                    if ($track->streamOrder === $source->streamOrder) {
                        $match = $current[$position] ?? null;
                        break;
                    }
                }
            }
            if (!is_array($match) || !is_array($match['properties'] ?? null)) {
                return Result::invalidMetadataFailure(self::RESCAN_MESSAGE);
            }
            $properties = $match['properties'];
            $uid = Cast::toStringOrNull($properties['uid'] ?? null);
            $id = Cast::toIntOrNull($match['id'] ?? null);
            $codec = Cast::toString($properties['codec_id'] ?? null);
            $codecName = Cast::toString($match['codec'] ?? null);
            if ($id === null || $id < 0 || ($codec === '' && $codecName === '') || ($source->uid !== null && $uid !== null && $source->uid !== $uid)) {
                return Result::invalidMetadataFailure(self::RESCAN_MESSAGE);
            }
            $models = $kind === 'audio' ? $record->audioTracks : $record->videoTracks;
            $duration = array_values($models)[$source->streamKindOrder]->duration ?? null;
            $language = Cast::toString($properties['language_ietf'] ?? $properties['language'] ?? 'und');
            // The track's facts stand in parentheses after its number, so a list of tracks joined
            // by commas still reads as one track after another.
            $facts = $kind === 'audio' ? [$this->languageUtils->displayName($source->rawLanguage)] : [];
            $facts[] = $source->format;
            if ($kind === 'audio' && $source->channels !== null) {
                $facts[] = $source->channelLayout !== '' ? $source->channelLayout : $source->channels . ' channels';
            }
            if ($kind === 'video' && $source->height !== null) {
                $facts[] = $source->height . 'p';
            }
            $label = 'Track ' . $source->streamOrder . ' (' . implode(', ', array_filter($facts, static fn(string $fact): bool => $fact !== '')) . ')';
            $confirmed[] = new ExtractionTrack($id, $source->streamOrder, $kind, $uid, $codec, $language, $duration, $label, $source->rawLanguage, $codecName);
        }
        return Result::successWithArray($confirmed);
    }
}
