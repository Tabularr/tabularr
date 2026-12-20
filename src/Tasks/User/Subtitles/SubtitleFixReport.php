<?php

declare(strict_types=1);

namespace App\Tasks\User\Subtitles;

use App\Core\Utils\CountFormatter;
use App\MediaProcessing\Subtitles\Conversion\SubtitleTrackSummary;
use App\MediaProcessing\Subtitles\Fixing\CueLossGuard;
use App\MediaProcessing\Subtitles\Fixing\EmbeddedFixOutcome;
use App\MediaProcessing\Subtitles\SubtitlesWorkflow;
use App\Tasks\Batch\Results\FileReport;
use App\Tasks\Batch\Results\FileReportDetail;
use App\Tasks\Batch\Results\FileReportTagTone;

/**
 * What Fix Embedded Subtitles did to a video, for the task monitor: "Fixed 2 subtitles", then
 * one tag per fixed track under the video's row.
 *
 * A dry run words the same report as what a real run would do. A video with no fixed track
 * takes the task's declared reason instead, with {@see kept()} as its details. An empty track is
 * listed under Empty rather than No fix needed, and one whose fix was refused under Would lose too
 * many cues, so the row says why it was left, as the rows of the conversion tasks do.
 */
final class SubtitleFixReport
{
    /** The row of the tracks whose every cue would stay as it is. */
    public const string NO_FIX_NEEDED = 'No fix needed';

    /** The row of the empty tracks. */
    public const string EMPTY = 'Empty';

    /** The row of the tracks whose fix {@see CueLossGuard} refused, because it would lose too many cues. */
    public const string LOSES_TOO_MUCH = 'Would lose too many cues';

    public static function of(EmbeddedFixOutcome $outcome): FileReport
    {
        $verb = $outcome->isDryRun() ? 'Would fix' : 'Fixed';
        $report = FileReport::summary(sprintf('%s %s', $verb, CountFormatter::withNoun(count($outcome->fixed), 'subtitle', 'subtitles')))
            ->withDetail(FileReportDetail::tags($verb, array_map(self::tag(...), $outcome->fixed), FileReportTagTone::Changed));
        foreach (self::kept($outcome) as $kept) {
            $report = $report->withDetail($kept);
        }

        return $report;
    }

    /**
     * The tracks the fix looked at and left, each with its reason in its tooltip, as a row of tags
     * for each cause, keyed by the row's label: those that needed no fix, then those whose fix would
     * lose too many cues, then the empty ones. None when every track was fixed.
     *
     * @return array<string, FileReportDetail>
     */
    public static function kept(EmbeddedFixOutcome $outcome): array
    {
        $groups = [self::NO_FIX_NEEDED => [], self::LOSES_TOO_MUCH => [], self::EMPTY => []];
        foreach ($outcome->unchanged as $left) {
            $label = match (true) {
                $left['reason'] === SubtitlesWorkflow::TRACK_IS_EMPTY => self::EMPTY,
                CueLossGuard::isRefusal($left['reason'])              => self::LOSES_TOO_MUCH,
                default                                               => self::NO_FIX_NEEDED,
            };
            $groups[$label][] = ['text' => self::tag($left['track'])['text'], 'title' => $left['reason']];
        }
        $details = [];
        foreach ($groups as $label => $items) {
            if ($items !== []) {
                $details[$label] = FileReportDetail::tags($label, $items, FileReportTagTone::Kept);
            }
        }

        return $details;
    }

    /**
     * A track named by its number, language and format, with its title on hover, as the
     * conversion report names one.
     *
     * @return array{text: string, title: string}
     */
    public static function tag(SubtitleTrackSummary $track): array
    {
        return [
            'text'  => implode(', ', array_filter([
                'Track ' . $track->trackId,
                $track->language,
                strtoupper($track->format),
            ], static fn(string $part): bool => $part !== '')),
            'title' => $track->title,
        ];
    }
}
