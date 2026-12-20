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
 * Words the change both sync tasks made, the cues it moved, removed, and cut short, the lines a
 * sync against the audio took out because the video lacks their scene, and the tracks of a
 * video it left as they were, each under its reason.
 */
final class SubtitleSyncReport
{
    /**
     * @param list<SubtitleRetiming> $retimings
     * @param list<array{track: SubtitleTrackSummary, reason: string}> $left
     * @param bool $speech Whether the change was found against the audio.
     */
    public static function of(SubtitleSyncChange $change, array $retimings, bool $dryRun, array $left = [], bool $speech = false): FileReport
    {
        $report = FileReport::summary(($dryRun ? 'Would sync' : 'Synced') . ($speech ? ' to the audio: ' : ': ') . $change->describe());
        $cues = $dropped = $clamped = $takenOut = 0;
        foreach ($retimings as $retiming) {
            $cues += $retiming->cues;
            $dropped += $retiming->dropped;
            $clamped += $retiming->clamped;
            $takenOut += count($retiming->takenOut);
        }
        $rows = [
            'Cues retimed' => [$cues - $dropped - $takenOut, FileReportTagTone::Changed],
            'Taken out, because the video lacks their scene' => [$takenOut, FileReportTagTone::Removed],
            'Removed before the start' => [$dropped, FileReportTagTone::Removed],
            'Cut at the start' => [$clamped, FileReportTagTone::Changed],
        ];
        foreach ($rows as $label => [$count, $tone]) {
            if ($count > 0) {
                $report = $report->withDetail(FileReportDetail::tags($label, [['text' => CountFormatter::withNoun($count, 'cue', 'cues')]], $tone));
            }
        }

        foreach (self::leftDetails($left) as $detail) {
            $report = $report->withDetail($detail);
        }

        return $report;
    }

    /**
     * The tracks a sync left as they were, each reason with its tracks.
     *
     * @param list<array{track: SubtitleTrackSummary, reason: string}> $left
     * @return list<FileReportDetail>
     */
    public static function leftDetails(array $left): array
    {
        $kept = [];
        foreach ($left as ['track' => $track, 'reason' => $reason]) {
            $kept[$reason][] = $track;
        }
        $details = [];
        foreach ($kept as $reason => $tracks) {
            $details[] = self::leftDetail((string) $reason, $tracks);
        }

        return $details;
    }

    /**
     * The tracks a sync left for one reason, as a row of tags under it.
     *
     * @param list<SubtitleTrackSummary> $tracks
     */
    public static function leftDetail(string $reason, array $tracks): FileReportDetail
    {
        return FileReportDetail::tags($reason, array_map(SubtitleFixReport::tag(...), $tracks), FileReportTagTone::Kept);
    }
}
