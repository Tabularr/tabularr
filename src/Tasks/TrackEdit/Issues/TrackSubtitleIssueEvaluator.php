<?php

declare(strict_types=1);

namespace App\Tasks\TrackEdit\Issues;

use App\Core\Utils\CountFormatter;
use App\Core\Utils\LanguageUtils;
use App\MediaProcessing\Subtitles\Analysis\Embedded\EmbeddedSubtitleAnalysis;
use App\MediaProcessing\Subtitles\Analysis\Language\LanguageTagChecker;
use App\MediaProcessing\Subtitles\Analysis\Language\LanguageTagVerdict;
use App\Tasks\TrackEdit\StreamKind;
use App\Tasks\TrackEdit\TrackFlagState;
use App\Tasks\TrackEdit\TrackRoleDetector;
use App\Tasks\TrackEdit\TrackSnapshot;

/** Evaluates retained subtitle content using compact, fingerprint-validated analysis results. */
final class TrackSubtitleIssueEvaluator
{
    public function __construct(
        private readonly TrackSelectionGroups $groups,
        private readonly TrackRoleDetector $roles,
        private readonly TrackMetadataIssueEvaluator $metadata,
        private readonly LanguageTagChecker $languages,
        private readonly LanguageUtils $languageNames,
    ) {}

    /**
     * @param array<string,EmbeddedSubtitleAnalysis> $analysisResults
     * @return list<TrackIssue>
     */
    public function evaluate(TrackOutputProjection $projection, array $analysisResults): array
    {
        $fileId = $projection->source->mediaFileId;
        $labels = TrackIssueLabels::forProjection($projection);
        $issues = [];
        $duplicates = [];
        $subtitles = array_values(array_filter($projection->tracks, static fn(TrackSnapshot $track): bool => $track->streamKind === StreamKind::Text && $track->flag('enabled') === TrackFlagState::KnownTrue));
        $durations = array_map(
            static fn(TrackSnapshot $track): float => $track->duration ?? 0.0,
            array_filter($projection->tracks, static fn(TrackSnapshot $track): bool => $track->streamKind === StreamKind::Video),
        );
        $videoEnd = $durations === [] ? 0 : (int) round(max($durations) * 1000);
        foreach ($subtitles as $track) {
            $analysis = $analysisResults[TrackIssueRef::fromSnapshot($track)->identity()] ?? null;
            if ($analysis === null || $analysis->placeholder) {
                continue;
            }
            if ($analysis->signature !== '') {
                $duplicates[$analysis->format . ':' . $analysis->signature][] = $track;
            }
            $outside = $videoEnd > 0 ? array_values(array_filter($analysis->ends, static fn(int $end): bool => $end > $videoEnd + TrackIssuePolicy::VIDEO_TOLERANCE_MS)) : [];
            if ($outside !== []) {
                $issues[] = $this->issue(
                    TrackIssueCode::SubtitleOutsideVideo,
                    $fileId,
                    [$track],
                    $labels,
                    sprintf(
                        '%s has %s after the video ends. The last one ends %s seconds past the end.',
                        $labels->of($track),
                        CountFormatter::withNoun(count($outside), 'cue', 'cues'),
                        number_format((max($outside) - $videoEnd) / 1000),
                    ),
                    ['offending_cues' => count($outside), 'first_end_ms' => min($outside), 'last_end_ms' => max($outside), 'video_end_ms' => $videoEnd, 'overrun_ms' => max($outside) - $videoEnd],
                );
            }
            $detected = $analysis->language?->language;
            if ($analysis->language !== null && $detected !== null && $this->languages->checkDetection($analysis->language, $track->rawLanguage)->verdict === LanguageTagVerdict::Mislabeled) {
                $issues[] = $this->issue(
                    TrackIssueCode::SubtitleLanguageMismatch,
                    $fileId,
                    [$track],
                    $labels,
                    sprintf(
                        '%s is tagged %s, but its text reads as %s.',
                        $labels->of($track),
                        TrackIssueLabels::language($this->languageNames, $track->rawLanguage),
                        TrackIssueLabels::language($this->languageNames, $detected),
                    ),
                    ['tag' => $track->rawLanguage, 'detected_language' => $analysis->language->language, 'confidence' => $analysis->language->confidence],
                );
            }
            if (!$analysis->dialogueAvailable || !($track->flag('forced') === TrackFlagState::KnownTrue || $this->roles->isForcedByTitle($track))) {
                continue;
            }
            $language = $this->groups->language($track);
            if ($language === null || $analysis->language?->evidence->value === 'mixed') {
                continue;
            }
            $references = [];
            foreach ($subtitles as $candidate) {
                $other = $analysisResults[TrackIssueRef::fromSnapshot($candidate)->identity()] ?? null;
                if ($candidate !== $track && $this->metadata->full($candidate) && $this->groups->language($candidate) === $language
                    && $other !== null && $other->dialogueAvailable && !$other->placeholder && $other->language?->evidence->value !== 'mixed'
                    && count($other->dialogue) >= TrackIssuePolicy::MIN_REFERENCE_CUES) {
                    $references[] = [$candidate, $other];
                }
            }
            usort($references, static fn(array $a, array $b): int => count($b[1]->dialogue) <=> count($a[1]->dialogue) ?: $a[0]->streamOrder <=> $b[0]->streamOrder);
            if ($references === []) {
                continue;
            }
            [$reference, $other] = $references[0];
            $referenceCount = count($other->dialogue);
            if (count($analysis->dialogue) <= $referenceCount * TrackIssuePolicy::FORCED_RATIO) {
                continue;
            }
            $matched = $this->matches($analysis, $other);
            if ($matched / $referenceCount >= TrackIssuePolicy::FULL_DIALOGUE_COVERAGE) {
                $issues[] = $this->issue(
                    TrackIssueCode::ForcedFullDialogue,
                    $fileId,
                    [$track],
                    $labels,
                    sprintf(
                        "%s is forced but holds %d%% of %s's dialogue. It may be a full subtitle.",
                        $labels->of($track),
                        (int) round($matched / $referenceCount * 100),
                        $labels->of($reference),
                    ),
                    ['matched_dialogue_cues' => $matched, 'reference_dialogue_cues' => $referenceCount, 'subject_dialogue_cues' => count($analysis->dialogue), 'timing_tolerance_ms' => TrackIssuePolicy::TIMING_TOLERANCE_MS],
                    [$reference],
                );
            }
        }
        foreach ($duplicates as $group) {
            if (count($group) > 1) {
                $issues[] = $this->issue(
                    TrackIssueCode::DuplicateSubtitleContent,
                    $fileId,
                    $group,
                    $labels,
                    $labels->list($group) . ' hold identical subtitle events. One of them may be redundant.',
                    array_merge(
                        ['format' => $analysisResults[TrackIssueRef::fromSnapshot($group[0])->identity()]->format, 'identical_tracks' => count($group)],
                        $this->duplicateTrackFacts($group),
                    ),
                );
            }
        }
        return $issues;
    }

    /**
     * @param list<TrackSnapshot> $tracks
     * @return array<string,string>
     */
    private function duplicateTrackFacts(array $tracks): array
    {
        $facts = [];
        foreach ($tracks as $track) {
            $facts['track_' . ($track->streamOrder + 1)] = 'Language: ' . $track->rawLanguage
                . '; roles: ' . $this->roles->selectionSignature($track)
                . '; default: ' . $track->flag('default')->value
                . '; forced: ' . $track->flag('forced')->value;
        }
        return $facts;
    }

    /** One-to-one text matches within the declared start and end tolerance. */
    private function matches(EmbeddedSubtitleAnalysis $subject, EmbeddedSubtitleAnalysis $reference): int
    {
        $byText = [];
        foreach ($subject->dialogue as $index => $cue) {
            $byText[$cue['text']][$index] = $cue;
        }
        $matched = 0;
        foreach ($reference->dialogue as $cue) {
            foreach ($byText[$cue['text']] ?? [] as $index => $candidate) {
                if (abs($candidate['start'] - $cue['start']) <= TrackIssuePolicy::TIMING_TOLERANCE_MS && abs($candidate['end'] - $cue['end']) <= TrackIssuePolicy::TIMING_TOLERANCE_MS) {
                    unset($byText[$cue['text']][$index]);
                    $matched++;
                    break;
                }
            }
        }
        return $matched;
    }

    /**
     * @param list<TrackSnapshot> $tracks
     * @param array<string,int|float|string|bool|null> $facts
     * @param list<TrackSnapshot> $references Supporting tracks that are not themselves at fault.
     */
    private function issue(TrackIssueCode $code, ?int $fileId, array $tracks, TrackIssueLabels $labels, string $message, array $facts, array $references = []): TrackIssue
    {
        $refs = array_map(TrackIssueRef::fromSnapshot(...), $tracks);
        return new TrackIssue(
            $code,
            $fileId,
            $refs,
            $message,
            new TrackIssueEvidence($facts, [...$refs, ...array_map(TrackIssueRef::fromSnapshot(...), $references)]),
            [new TrackIssueSource('subtitle_analysis')],
            match ($code) {
                TrackIssueCode::DuplicateSubtitleContent, TrackIssueCode::SubtitleOutsideVideo => TrackIssueConfidence::Factual,
                default => TrackIssueConfidence::Heuristic,
            },
            ['show_tracks', 'preview_subtitle'],
            labels: $labels->map($tracks),
        );
    }
}
