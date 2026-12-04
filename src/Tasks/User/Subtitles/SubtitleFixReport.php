<?php

declare(strict_types=1);

namespace App\Tasks\User\Subtitles;

use App\Core\Utils\CountFormatter;
use App\MediaProcessing\Subtitles\Conversion\SubtitleTrackSummary;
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
 * listed under Empty rather than No fix needed, so the row says why it was left, as the rows of
 * the conversion tasks do.
 */
final class SubtitleFixReport
{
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
     * The tracks the fix looked at and left, each with its reason on hover: those that needed no
     * fix, then the empty ones under a line of their own. None when every track was fixed.
     *
     * @return list<FileReportDetail>
     */
    public static function kept(EmbeddedFixOutcome $outcome): array
    {
        $groups = ['No fix needed' => [], 'Empty' => []];
        foreach ($outcome->unchanged as $left) {
            $groups[$left['reason'] === SubtitlesWorkflow::TRACK_IS_EMPTY ? 'Empty' : 'No fix needed'][] = ['text' => self::tag($left['track'])['text'], 'title' => $left['reason']];
        }
        $details = [];
        foreach ($groups as $label => $items) {
            if ($items !== []) {
                $details[] = FileReportDetail::tags($label, $items, FileReportTagTone::Kept);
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
            'text'  => implode(' · ', array_filter([
                'Track ' . $track->trackId,
                $track->language,
                strtoupper($track->format),
            ], static fn(string $part): bool => $part !== '')),
            'title' => $track->title,
        ];
    }
}
