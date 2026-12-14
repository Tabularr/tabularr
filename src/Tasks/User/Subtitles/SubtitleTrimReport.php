<?php

declare(strict_types=1);

namespace App\Tasks\User\Subtitles;

use App\Core\Utils\CountFormatter;
use App\Core\Utils\DurationFormatter;
use App\MediaProcessing\Subtitles\Trimming\SubtitleTrimOutcome;
use App\Tasks\Batch\Results\FileReport;
use App\Tasks\Batch\Results\FileReportDetail;
use App\Tasks\Batch\Results\FileReportTagTone;

/** Words the tracks trimmed and the reasons other tracks stayed unchanged. */
final class SubtitleTrimReport
{
    public static function of(SubtitleTrimOutcome $outcome, float $duration, string $scope): FileReport
    {
        $verb = $outcome->dryRun ? 'Would trim' : 'Trimmed';
        $summary = match (true) {
            $outcome->trimmed !== [] => $verb . ' ' . CountFormatter::withNoun(count($outcome->trimmed), 'subtitle', 'subtitles') . ' to ' . DurationFormatter::position($duration),
            $outcome->withinDuration !== [] => CountFormatter::withNoun(count($outcome->withinDuration), 'subtitle', 'subtitles') . ' already ' . (count($outcome->withinDuration) === 1 ? 'ends' : 'end') . ' before the video ends',
            $outcome->empty !== [] => CountFormatter::withNoun(count($outcome->empty), 'subtitle', 'subtitles') . (count($outcome->empty) === 1 ? ' is' : ' are') . ' empty',
            default => 'No ' . $scope . ' subtitle to trim',
        };
        $report = FileReport::summary($summary);
        if ($outcome->trimmed !== []) {
            $report = $report->withDetail(FileReportDetail::tags($verb, SubtitleConversionReport::tags($outcome->trimmed), FileReportTagTone::Changed));
        }
        foreach (self::keptDetails($outcome) as $detail) {
            $report = $report->withDetail($detail);
        }

        return $report;
    }

    /**
     * The tags of the tracks the trim left as they were, one row per reason. Trim Subtitles
     * to Video Duration puts them under its own reason for a video with no trimmed track.
     *
     * @return list<FileReportDetail>
     */
    public static function keptDetails(SubtitleTrimOutcome $outcome): array
    {
        $details = [];
        foreach ([['Within video duration', $outcome->withinDuration], ['Empty', $outcome->empty]] as [$label, $tracks]) {
            if ($tracks !== []) {
                $details[] = FileReportDetail::tags($label, SubtitleConversionReport::tags($tracks), FileReportTagTone::Kept);
            }
        }

        return $details;
    }
}
