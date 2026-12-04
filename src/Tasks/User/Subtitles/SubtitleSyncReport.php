<?php

declare(strict_types=1);

namespace App\Tasks\User\Subtitles;

use App\Core\Utils\CountFormatter;
use App\MediaProcessing\Subtitles\Conversion\SubtitleTrackSummary;
use App\MediaProcessing\Subtitles\Timing\SubtitleRetiming;
use App\MediaProcessing\Subtitles\Timing\SubtitleSyncChange;
use App\Tasks\Batch\Results\FileReport;
use App\Tasks\Batch\Results\FileReportDetail;
use App\Tasks\Batch\Results\FileReportTagTone;

/**
 * Words the change both sync tasks made, the cues it moved, removed, and cut short, and the
 * tracks of a video it left as they were, each under its reason.
 */
final class SubtitleSyncReport
{
    /**
     * @param list<SubtitleRetiming> $retimings
     * @param list<array{track: SubtitleTrackSummary, reason: string}> $left
     */
    public static function of(SubtitleSyncChange $change, array $retimings, bool $dryRun, array $left = []): FileReport
    {
        $report = FileReport::summary(($dryRun ? 'Would sync: ' : 'Synced: ') . $change->describe());
        $cues = $dropped = $clamped = 0;
        foreach ($retimings as $retiming) {
            $cues += $retiming->cues;
            $dropped += $retiming->dropped;
            $clamped += $retiming->clamped;
        }
        $rows = [
            'Cues retimed' => [$cues - $dropped, FileReportTagTone::Changed],
            'Removed before the start' => [$dropped, FileReportTagTone::Removed],
            'Cut at the start' => [$clamped, FileReportTagTone::Changed],
        ];
        foreach ($rows as $label => [$count, $tone]) {
            if ($count > 0) {
                $report = $report->withDetail(FileReportDetail::tags($label, [['text' => CountFormatter::withNoun($count, 'cue', 'cues')]], $tone));
            }
        }

        $kept = [];
        foreach ($left as ['track' => $track, 'reason' => $reason]) {
            $kept[$reason][] = SubtitleFixReport::tag($track);
        }
        foreach ($kept as $reason => $tracks) {
            $report = $report->withDetail(FileReportDetail::tags((string) $reason, $tracks, FileReportTagTone::Kept));
        }

        return $report;
    }
}
