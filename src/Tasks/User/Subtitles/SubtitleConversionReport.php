<?php

declare(strict_types=1);

namespace App\Tasks\User\Subtitles;

use App\Core\Utils\CountFormatter;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\ListWords;
use App\MediaProcessing\Subtitles\Conversion\SubtitleConversionOutcome;
use App\MediaProcessing\Subtitles\Conversion\SubtitleTrackSummary;
use App\MediaProcessing\Subtitles\Conversion\TrackLeftReason;
use App\Tasks\Batch\Results\FileReport;
use App\Tasks\Batch\Results\FileReportDetail;
use App\Tasks\Batch\Results\FileReportTagTone;
use App\Tasks\Batch\Results\SkipNote;
use App\Tasks\Batch\Results\SubtitleOutput;
use App\Tasks\Batch\Results\SubtitleOutputName;
use App\Tasks\Batch\Results\TaskSkip;

/**
 * What a subtitle conversion did to a video, for the task monitor: "Converted 2 ASS
 * subtitles to SRT", then one tag per converted track, per track only cleaned, and per
 * track left as it was under the reason.
 *
 * A dry run words the same report as what a real run would do. A task words a video the
 * workflow left as it was from {@see leftNotes()}.
 */
final class SubtitleConversionReport
{
    /** The order in which a reason wins the summary of a video left as it was. */
    private const array REASON_PRIORITY = [
        TrackLeftReason::ConversionFailed,
        TrackLeftReason::Styled,
        TrackLeftReason::EveryCueIsAnAd,
        TrackLeftReason::Empty,
        TrackLeftReason::SameAsVideo,
        TrackLeftReason::AlreadyAdded,
        TrackLeftReason::OutsideCleaningLanguages,
        TrackLeftReason::AlreadyClean,
    ];

    public static function of(SubtitleConversionOutcome $outcome, string $convertFrom, string $convertTo): FileReport
    {
        $dryRun = $outcome->isDryRun();
        $convertVerb = $dryRun ? 'Would convert' : 'Converted';
        $cleanVerb = $dryRun ? 'Would clean' : 'Cleaned';
        $converted = count($outcome->converted);
        $cleaned = count($outcome->cleaned);

        $summary = $converted > 0
            ? sprintf(
                '%s %s to %s',
                $convertVerb,
                CountFormatter::withNoun($converted, strtoupper($convertFrom) . ' subtitle', strtoupper($convertFrom) . ' subtitles'),
                strtoupper($convertTo),
            )
            : sprintf('%s %s', $cleanVerb, CountFormatter::withNoun($cleaned, 'subtitle', 'subtitles'));

        $report = FileReport::summary($summary);
        if ($converted > 0) {
            $report = $report->withDetail(FileReportDetail::tags($convertVerb, self::tags($outcome->converted), FileReportTagTone::Changed));
        }
        if ($cleaned > 0) {
            $report = $report->withDetail(FileReportDetail::tags($cleanVerb, self::tags($outcome->cleaned), FileReportTagTone::Changed));
        }

        return self::withLeftTags($report, $outcome);
    }

    /**
     * What a task that adds an SRT track beside each converted track did, "Added 2 SRT tracks",
     * with the tracks each was converted from and the tracks left as they were.
     */
    public static function added(SubtitleConversionOutcome $outcome): FileReport
    {
        $dryRun = $outcome->isDryRun();
        $count = CountFormatter::withNoun(count($outcome->converted), 'SRT track', 'SRT tracks');
        $report = FileReport::summary(($dryRun ? 'Would add ' : 'Added ') . $count);
        if ($outcome->converted !== []) {
            $report = $report->withDetail(FileReportDetail::tags($dryRun ? 'Would convert from' : 'Converted from', self::tags($outcome->converted), FileReportTagTone::Changed));
        }
        $outputs = array_map(static fn(array $added): SubtitleOutput => new SubtitleOutput(
            $added['ordinal'],
            SubtitleOutputName::of($added['ordinal'], $added['name']),
            $added['sourceOrdinal'],
            $added['sourceFormat'],
        ), $outcome->addedTracks);

        return self::withLeftTags($report, $outcome)->withSubtitleOutputs($outputs);
    }

    /**
     * The task's languages as a reader names them, such as "English" or "English or
     * French", for "No English ASS subtitle".
     *
     * @param list<string> $codes
     */
    public static function languageNames(LanguageUtils $languages, array $codes): string
    {
        $names = array_values(array_unique(array_filter(array_map(
            static fn(string $code): string => $languages->displayName($code),
            $codes,
        ), static fn(string $name): bool => $name !== '')));

        return ListWords::joined($names, 'or');
    }

    /**
     * The tracks a run looks at, named by language and format, such as "English SRT or
     * ASS", for "No English SRT or ASS subtitle".
     *
     * @param list<string> $codes
     * @param list<string> $formats
     */
    public static function scope(LanguageUtils $languages, array $codes, array $formats): string
    {
        return trim(self::languageNames($languages, $codes) . ' ' . implode(' or ', array_map(strtoupper(...), $formats)));
    }

    /**
     * The reason that wins the summary of a video left as it was, with the number of tracks
     * it holds, or null when the workflow left no track.
     *
     * @return array{reason: TrackLeftReason, count: int}|null
     */
    public static function firstLeft(SubtitleConversionOutcome $outcome): ?array
    {
        $groups = self::leftByReason($outcome);
        $reason = array_key_first($groups);

        return $reason === null ? null : ['reason' => TrackLeftReason::from($reason), 'count' => count($groups[$reason])];
    }

    /**
     * The tags of the tracks left as they were, one row per reason.
     *
     * @return list<FileReportDetail>
     */
    public static function leftDetails(SubtitleConversionOutcome $outcome): array
    {
        $details = [];
        foreach (self::leftByReason($outcome) as $reason => $tracks) {
            $details[] = FileReportDetail::tags(self::reasonLabel(TrackLeftReason::from($reason)), self::tags($tracks), FileReportTagTone::Kept);
        }

        return $details;
    }

    /**
     * One note for each cause the workflow left tracks for, in the report's order. The note's cause
     * is the task's reason for that many tracks and carries their tags, and its line is the same
     * tags, so {@see TaskSkip::fromNotes()} heads the report with the cause where every track gives
     * the same one, and counts the causes where they differ with a row of tags for each.
     *
     * @param \Closure(TrackLeftReason, int): TaskSkip $cause the task's reason for this many tracks left for this cause
     * @return list<SkipNote>
     */
    public static function leftNotes(SubtitleConversionOutcome $outcome, \Closure $cause): array
    {
        $notes = [];
        foreach (self::leftByReason($outcome) as $reason => $tracks) {
            $left = TrackLeftReason::from($reason);
            $tags = FileReportDetail::tags(self::reasonLabel($left), self::tags($tracks), FileReportTagTone::Kept);
            $notes[] = new SkipNote($cause($left, count($tracks))->withDetail($tags), $tags);
        }

        return $notes;
    }

    private static function withLeftTags(FileReport $report, SubtitleConversionOutcome $outcome): FileReport
    {
        foreach (self::leftDetails($outcome) as $detail) {
            $report = $report->withDetail($detail);
        }

        return $report;
    }

    /**
     * The tracks left as they were, grouped by reason in priority order.
     *
     * @return array<string, list<SubtitleTrackSummary>>
     */
    private static function leftByReason(SubtitleConversionOutcome $outcome): array
    {
        $groups = [];
        foreach (self::REASON_PRIORITY as $reason) {
            foreach ($outcome->left as $left) {
                if ($left['reason'] === $reason) {
                    $groups[$reason->value][] = $left['track'];
                }
            }
        }

        return $groups;
    }

    private static function reasonLabel(TrackLeftReason $reason): string
    {
        return match ($reason) {
            TrackLeftReason::ConversionFailed => 'Could not convert',
            TrackLeftReason::Styled           => 'Styled',
            TrackLeftReason::EveryCueIsAnAd   => 'Every cue scores as an ad',
            TrackLeftReason::Empty            => 'Empty',
            TrackLeftReason::SameAsVideo      => 'Same as in the video',
            TrackLeftReason::AlreadyAdded     => 'Already has its SRT track',
            TrackLeftReason::OutsideCleaningLanguages => 'Outside Subtitle Languages to Clean',
            TrackLeftReason::AlreadyClean     => 'Already clean',
        };
    }

    /**
     * One tag per track, named by its number, language and format, with its title on hover.
     *
     * @param list<SubtitleTrackSummary> $tracks
     * @return list<array{text: string, title: string}>
     */
    public static function tags(array $tracks): array
    {
        $items = [];
        foreach ($tracks as $track) {
            $items[] = [
                'text'  => implode(', ', array_filter([
                    'Track ' . $track->trackId,
                    $track->language,
                    strtoupper($track->format),
                ], static fn(string $part): bool => $part !== '')),
                'title' => $track->title,
            ];
        }

        return $items;
    }
}
