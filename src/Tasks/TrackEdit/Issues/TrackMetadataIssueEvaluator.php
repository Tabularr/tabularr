<?php

declare(strict_types=1);

namespace App\Tasks\TrackEdit\Issues;

use App\Core\Utils\CountFormatter;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\ListWords;
use App\MediaProcessing\Pipeline\Services\MovTrackLimits;
use App\MediaProcessing\Pipeline\Services\Mp4TrackDefaults;
use App\Tasks\Plans\TrackEditPlan;
use App\Tasks\TrackEdit\StreamKind;
use App\Tasks\TrackEdit\TrackFlagState;
use App\Tasks\TrackEdit\TrackLanguageNormalizer;
use App\Tasks\TrackEdit\TrackRoleDetector;
use App\Tasks\TrackEdit\TrackSnapshot;

/** Evaluates metadata findings from the final output and immutable source inventory. */
final class TrackMetadataIssueEvaluator
{
    public function __construct(
        private readonly TrackSelectionGroups $groups,
        private readonly TrackRoleDetector $roles,
        private readonly TrackLanguageNormalizer $languages,
        private readonly LanguageUtils $languageNames,
    ) {}

    /**
     * @param list<string> $blankKeys
     * @return list<TrackIssue>
     */
    public function evaluate(TrackOutputProjection $projection, array $blankKeys = []): array
    {
        $fileId = $projection->source->mediaFileId;
        $tracks = $projection->tracks;
        $labels = TrackIssueLabels::forProjection($projection);
        $issues = $this->safety($projection, $labels);
        $missing = [];
        foreach ($tracks as $track) {
            $ref = TrackIssueRef::fromSnapshot($track);
            if ($track->streamKind !== StreamKind::Video && $this->languages->isMissing($track->rawLanguage)) {
                $missing[] = $track;
            }
            $conflicts = [];
            if ($this->roles->isForcedByTitle($track) && $track->flag('forced') === TrackFlagState::KnownFalse) {
                $conflicts['forced'] = 'off';
            } elseif ($this->roles->isFullDialogueByTitle($track) && $track->flag('forced') === TrackFlagState::KnownTrue) {
                $conflicts['forced'] = 'on';
            }
            if ($this->roles->isCommentaryByTitle($track) && $track->flag('commentary') === TrackFlagState::KnownFalse) {
                $conflicts['commentary'] = 'off';
            }
            if ($this->roles->isSdhByTitle($track) && $track->flag('hearing_impaired') === TrackFlagState::KnownFalse) {
                $conflicts['hearing_impaired'] = 'off';
            }
            if ($conflicts !== []) {
                $issues[] = $this->issue(
                    TrackIssueCode::TitleFlagConflict,
                    $fileId,
                    [$track],
                    $labels,
                    self::conflictMessage($labels->of($track), $track->title, $conflicts),
                    new TrackIssueEvidence($conflicts + ['title' => $track->title]),
                );
            }
            if ($track->flag('enabled') === TrackFlagState::KnownFalse) {
                $flags = array_filter(['default' => $track->flag('default')->value(), 'forced' => $track->flag('forced')->value()], static fn(?bool $value): bool => $value === true);
                if ($flags !== []) {
                    $issues[] = $this->issue(
                        TrackIssueCode::DisabledSelectionTrack,
                        $fileId,
                        [$track],
                        $labels,
                        $labels->of($track) . ' is disabled but marked ' . implode(' and ', array_keys($flags)) . '. Players skip a disabled track.',
                        new TrackIssueEvidence($flags),
                    );
                }
            }
            if ($track->streamKind === StreamKind::Text && !in_array($ref->identity(), $blankKeys, true)) {
                array_push($issues, ...$this->cueCounts($fileId, $track, $tracks, $blankKeys, $labels));
            }
        }
        if ($missing !== []) {
            $issues[] = $this->issue(
                TrackIssueCode::UnknownTrackLanguage,
                $fileId,
                $missing,
                $labels,
                $labels->list($missing) . (count($missing) === 1 ? ' has no language. Players may not select it as intended.' : ' have no language. Players may not select them as intended.'),
            );
        }
        foreach ($this->groups->defaults($tracks) as $group) {
            $issues[] = $this->issue(
                TrackIssueCode::CompetingDefaults,
                $fileId,
                $group,
                $labels,
                $labels->list($group) . (count($group) === 2 ? ' are both default ' : ' are all default ') . $this->groupName($group[0]) . '. Players pick one, so choose which.',
                new TrackIssueEvidence(['language' => $this->groups->language($group[0]), 'roles' => $this->roles->selectionSignature($group[0]), 'channels' => $group[0]->channels]),
            );
        }
        $forced = [];
        $audio = [];
        foreach ($tracks as $track) {
            if ($track->flag('enabled') !== TrackFlagState::KnownTrue) {
                continue;
            }
            if ($track->streamKind === StreamKind::Audio) {
                $audio[] = $track;
            }
            $language = $this->groups->language($track);
            if ($track->streamKind === StreamKind::Text && $track->flag('forced') === TrackFlagState::KnownTrue && $language !== null) {
                $forced[$language][] = $track;
            }
        }
        foreach ($forced as $language => $group) {
            if (count($group) > 1) {
                $issues[] = $this->issue(
                    TrackIssueCode::CompetingForcedSubtitles,
                    $fileId,
                    $group,
                    $labels,
                    $labels->list($group) . (count($group) === 2 ? ' are both forced ' : ' are all forced ') . TrackIssueLabels::language($this->languageNames, $language) . ' subtitles. They may be alternatives or complement each other.',
                    new TrackIssueEvidence(['language' => $language]),
                );
            }
        }
        if ($audio !== [] && count(array_filter($audio, fn(TrackSnapshot $track): bool => $this->specialAudio($track))) === count($audio)) {
            $regularSource = array_filter($projection->source->tracks, fn(TrackSnapshot $track): bool => $track->streamKind === StreamKind::Audio && !$this->specialAudio($track));
            $issues[] = $this->issue(
                TrackIssueCode::OnlySpecialAudio,
                $fileId,
                $audio,
                $labels,
                $regularSource === []
                ? 'The file holds only commentary or descriptive audio.' : 'Only commentary or descriptive audio remains. The regular soundtrack is removed or disabled.',
                new TrackIssueEvidence([], $this->refs(array_values($regularSource))),
            );
        }
        array_push($issues, ...$this->subtitleLoss($projection, $blankKeys, $labels));
        return TrackIssueCollection::normalize($issues);
    }

    /** @return list<TrackIssue> */
    private function safety(TrackOutputProjection $projection, TrackIssueLabels $labels): array
    {
        $id = $projection->source->mediaFileId;
        if ($projection->tracks === []) {
            return [$this->issue(TrackIssueCode::NoTracks, $id, [], $labels, 'Every file must keep at least one track.')];
        }
        $issues = [];
        foreach ([StreamKind::Video, StreamKind::Audio] as $kind) {
            if ($projection->source->streamCount($kind) > 0 && array_filter($projection->tracks, static fn(TrackSnapshot $t): bool => $t->streamKind === $kind) === []) {
                $code = $kind === StreamKind::Video ? TrackIssueCode::LastVideoRemoved : TrackIssueCode::LastAudioRemoved;
                $issues[] = $this->issue($code, $id, [], $labels, sprintf('A file keeps at least one %s track. To keep only the %s, run Extract %s.', $kind->value, $kind === StreamKind::Video ? 'audio' : 'video', $kind === StreamKind::Video ? 'Audio' : 'Video'));
            }
        }
        $rank = -1;
        $videoAfter = false;
        foreach ($projection->tracks as $track) {
            $current = (int) array_search($track->streamKind, StreamKind::ordered(), true);
            if ($current < $rank) {
                $issues[] = $this->issue(TrackIssueCode::TrackOrder, $id, [], $labels, 'Tracks are out of the usual order of video, audio, then subtitles.');
                $videoAfter = $videoAfter || $track->streamKind === StreamKind::Video;
            }
            $rank = max($rank, $current);
        }
        if ($videoAfter) {
            $issues[] = $this->issue(TrackIssueCode::InvalidPlan, $id, [], $labels, 'Video tracks must come before audio and subtitles. Drag the video track to the top.');
        }
        $streams = array_map(static fn(TrackSnapshot $track): array => ['kind' => $track->streamKind->value, 'default' => $track->flag('default')->value()], $projection->tracks);
        $refusal = Mp4TrackDefaults::refusalReason($projection->source->container, $streams);
        if ($refusal !== null) {
            $issues[] = $this->issue(TrackIssueCode::Mp4DefaultsCleared, $id, [], $labels, $refusal);
        }
        // Only what the dialog changes counts, as TrackEditDefaultProjection::written() says.
        $sources = [];
        foreach ($projection->source->tracks as $track) {
            $sources[$track->streamOrder] = $track;
        }
        // A language the dialog sets that has no language tag's form is one Tabularr does not know,
        // which the launch refuses, so it is a problem of its own track rather than a refused check.
        foreach ($projection->tracks as $track) {
            $tag = trim($track->languageTag());
            if ($tag !== '' && $tag !== ($sources[$track->streamOrder] ?? null)?->languageTag() && !TrackEditPlan::isLanguageTag($tag)) {
                $issues[] = $this->issue(TrackIssueCode::LanguageNotKnown, $id, [$track], $labels, 'Tabularr does not know the language "' . $tag . '". Enter a language code, such as en or eng, or choose one with the Pick language button.');
            }
        }
        $written = array_map(static fn(TrackSnapshot $track): array => [
            'kind' => $track->streamKind->value,
            'language' => $track->languageTag() === ($sources[$track->streamOrder] ?? null)?->languageTag() ? '' : $track->languageTag(),
            'flags' => array_map(
                static fn(string $flag): ?bool => $track->flag($flag)->value() === ($sources[$track->streamOrder] ?? null)?->flag($flag)->value() ? null : $track->flag($flag)->value(),
                array_combine(MovTrackLimits::projectedFlags(), MovTrackLimits::projectedFlags()),
            ),
        ], $projection->tracks);
        $unheld = MovTrackLimits::refusalReason($projection->source->container, $written);
        if ($unheld !== null) {
            $issues[] = $this->issue(TrackIssueCode::MovCannotHold, $id, [], $labels, $unheld);
        }
        return $issues;
    }

    /**
     * @param list<TrackSnapshot> $tracks
     * @param list<string> $blankKeys
     * @return list<TrackIssue>
     */
    private function cueCounts(int $fileId, TrackSnapshot $subject, array $tracks, array $blankKeys, TrackIssueLabels $labels): array
    {
        $language = $this->groups->language($subject);
        $format = strtolower(trim($subject->format));
        if ($subject->flag('enabled') === TrackFlagState::KnownFalse || $language === null || $subject->cueCount === null || $subject->cueCount < 1 || in_array($format, ['ass', 'ssa'], true)) {
            return [];
        }
        $references = array_values(array_filter($tracks, fn(TrackSnapshot $track): bool => $track !== $subject && $track->flag('enabled') !== TrackFlagState::KnownFalse && $this->full($track)
            && $this->groups->language($track) === $language && strtolower(trim($track->format)) === $format
            && $track->cueCount !== null && $track->cueCount >= TrackIssuePolicy::MIN_REFERENCE_CUES
            && !in_array(TrackIssueRef::fromSnapshot($track)->identity(), $blankKeys, true)));
        usort($references, static fn(TrackSnapshot $a, TrackSnapshot $b): int => [$b->cueCount, $a->streamOrder] <=> [$a->cueCount, $b->streamOrder]);
        $reference = $references[0] ?? null;
        $referenceCount = $reference?->cueCount;
        if ($reference === null || $referenceCount === null) {
            return [];
        }
        $ratio = $subject->cueCount / $referenceCount;
        $forced = $this->roles->isForced($subject);
        if ($forced && $subject->cueCount >= TrackIssuePolicy::MIN_FORCED_CUES && $ratio > TrackIssuePolicy::FORCED_RATIO) {
            $code = TrackIssueCode::ForcedCueRatio;
            $lead = $labels->of($subject) . ($subject->flag('forced') === TrackFlagState::KnownTrue ? ' is forced but has ' : ' is titled as forced but has ');
            $consequence = 'It may contain full dialogue.';
            $threshold = TrackIssuePolicy::FORCED_RATIO;
        } elseif ($this->full($subject) && $ratio <= TrackIssuePolicy::SPARSE_RATIO) {
            $code = TrackIssueCode::SparseFullSubtitle;
            $lead = $labels->of($subject) . ' has only ';
            $consequence = 'It may be incomplete or hold only signs and foreign dialogue.';
            $threshold = TrackIssuePolicy::SPARSE_RATIO;
        } else {
            return [];
        }
        $message = sprintf(
            "%s%s cues, %s%% of %s's %s. %s",
            $lead,
            CountFormatter::format($subject->cueCount),
            self::percent($ratio),
            $labels->of($reference),
            CountFormatter::format($referenceCount),
            $consequence,
        );
        return [$this->issue($code, $fileId, [$subject], $labels, $message, new TrackIssueEvidence([
            'subject_count' => $subject->cueCount, 'reference_count' => $referenceCount, 'ratio' => $ratio, 'threshold' => $threshold,
            'language' => $language, 'format' => $format, 'forced_flag' => $subject->flag('forced')->value(), 'forced_title' => $this->roles->isForcedByTitle($subject),
        ], $this->refs([$reference])), TrackIssueConfidence::Heuristic)];
    }

    public function full(TrackSnapshot $track): bool
    {
        return $track->streamKind === StreamKind::Text && $track->flag('forced') === TrackFlagState::KnownFalse
            && !$this->roles->isForcedByTitle($track) && !$this->roles->isSongsOnly($track) && !$this->roles->isCommentary($track);
    }

    private function specialAudio(TrackSnapshot $track): bool
    {
        return $this->roles->isCommentary($track) || $this->roles->isDescriptive($track);
    }

    /**
     * @param list<string> $blankKeys
     * @return list<TrackIssue>
     */
    private function subtitleLoss(TrackOutputProjection $projection, array $blankKeys, TrackIssueLabels $labels): array
    {
        $source = [];
        $remaining = [];
        $kept = [];
        foreach ($projection->tracks as $track) {
            $key = TrackIssueRef::fromSnapshot($track)->identity();
            $kept[$key] = $track->flag('enabled') !== TrackFlagState::KnownFalse;
            $language = $this->groups->language($track);
            if ($track->streamKind === StreamKind::Text && $kept[$key] && $language !== null && !in_array($key, $blankKeys, true)) {
                $remaining[$language][] = $track;
            }
        }
        foreach ($projection->source->tracks as $track) {
            $language = $this->groups->language($track);
            if ($track->streamKind === StreamKind::Text && $language !== null && !in_array(TrackIssueRef::fromSnapshot($track)->identity(), $blankKeys, true)) {
                $source[$language][] = $track;
            }
        }
        $issues = [];
        foreach ($source as $language => $group) {
            foreach ([true, false] as $forced) {
                $original = array_values(array_filter($group, fn(TrackSnapshot $track): bool => $forced ? $this->roles->isForced($track) : $this->full($track)));
                $lost = array_values(array_filter($original, static fn(TrackSnapshot $track): bool => !($kept[TrackIssueRef::fromSnapshot($track)->identity()] ?? false)));
                $alternatives = array_values(array_filter($remaining[$language] ?? [], fn(TrackSnapshot $track): bool => $forced ? $this->full($track) : $this->roles->isForced($track)));
                if ($original === [] || count($lost) !== count($original) || $alternatives === []) {
                    continue;
                }
                $name = TrackIssueLabels::language($this->languageNames, $language);
                $issues[] = $this->issue(
                    $forced ? TrackIssueCode::LastForcedSubtitleRemoved : TrackIssueCode::LastFullSubtitleRemoved,
                    $projection->source->mediaFileId,
                    $lost,
                    $labels,
                    sprintf('Only %s %s subtitles remain. The %s %s subtitles are removed or disabled.', $forced ? 'full' : 'forced', $name, $forced ? 'forced' : 'full', $name),
                    new TrackIssueEvidence(['language' => $language], $this->refs($alternatives)),
                );
            }
        }
        return $issues;
    }

    /** A ratio as a whole percentage, with one decimal where rounding would land on a threshold. */
    private static function percent(float $ratio): string
    {
        $whole = (int) round($ratio * 100);
        return in_array($whole, [10, 50], true) && abs($ratio * 100 - $whole) > 0.0001 ? number_format($ratio * 100, 1) : (string) $whole;
    }

    /** @param array<string,string> $conflicts Flag name to the state the flag is in. */
    private static function conflictMessage(string $label, string $title, array $conflicts): string
    {
        $names = ['forced' => 'Forced', 'commentary' => 'Commentary', 'hearing_impaired' => 'Hearing Impaired (SDH)'];
        $flags = array_map(static fn(string $flag): string => $names[$flag] ?? $flag, array_keys($conflicts));
        if (count($flags) === 1) {
            return sprintf('%s is titled "%s", but its %s flag is %s.', $label, $title, $flags[0], reset($conflicts));
        }
        return sprintf('%s is titled "%s", which disagrees with its %s flags.', $label, $title, ListWords::joined($flags));
    }

    /** Names a competing-default group, such as "English 5.1 audio tracks" or "English SDH subtitles". */
    private function groupName(TrackSnapshot $track): string
    {
        if ($track->streamKind === StreamKind::Video) {
            return 'video tracks';
        }
        $language = $this->groups->language($track);
        $parts = [$language === null ? '' : TrackIssueLabels::language($this->languageNames, $language)];
        $roles = $this->roles->selectionSignature($track);
        if ($roles !== 'regular') {
            $parts[] = str_replace(['+', 'sdh'], [' ', 'SDH'], $roles);
        } elseif ($track->streamKind === StreamKind::Audio && $track->channels !== null) {
            $parts[] = match ($track->channels) {
                1 => 'mono',
                2 => 'stereo',
                6 => '5.1',
                8 => '7.1',
                default => $track->channels . '-channel',
            };
        }
        $parts[] = TrackIssueLabels::noun($track->streamKind, 2);
        return implode(' ', array_filter($parts, static fn(string $part): bool => $part !== ''));
    }

    /**
     * @param list<TrackSnapshot> $tracks
     * @return list<TrackIssueRef>
     */
    private function refs(array $tracks): array
    {
        return array_map(TrackIssueRef::fromSnapshot(...), $tracks);
    }

    /** @param list<TrackSnapshot> $tracks */
    private function issue(
        TrackIssueCode $code,
        int $fileId,
        array $tracks,
        TrackIssueLabels $labels,
        string $message,
        TrackIssueEvidence $evidence = new TrackIssueEvidence(),
        TrackIssueConfidence $confidence = TrackIssueConfidence::Factual,
    ): TrackIssue {
        return new TrackIssue(
            $code,
            $fileId,
            $this->refs($tracks),
            $message,
            $evidence,
            [new TrackIssueSource('track_check')],
            $confidence,
            $tracks === [] ? [] : (array_any($tracks, static fn(TrackSnapshot $track): bool => $track->streamKind === StreamKind::Text)
                ? ['show_tracks', 'preview_subtitle'] : ['show_tracks']),
            labels: $labels->map($tracks),
        );
    }
}
