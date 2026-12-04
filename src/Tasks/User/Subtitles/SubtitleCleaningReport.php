<?php

declare(strict_types=1);

namespace App\Tasks\User\Subtitles;

use App\Core\Utils\CountFormatter;
use App\MediaProcessing\Subtitles\SubtitleChangeReason;
use App\MediaProcessing\Subtitles\SubtitleFile;
use App\Tasks\Batch\Results\FileReport;
use App\Tasks\Batch\Results\FileReportDetail;
use App\Tasks\Batch\Results\FileReportTagTone;

/**
 * What cleaning did to a subtitle, for the task monitor: how many ad cues it removed, and
 * from how many cues it removed only the ad lines, the other changes it made as tags, and the
 * text it removed.
 *
 * A normalization such as a line ending or a byte order mark is left out. It rides along
 * with every rewrite and is never the reason for one.
 */
final class SubtitleCleaningReport
{
    public static function of(SubtitleFile $subtitleFile, bool $dryRun): FileReport
    {
        $purged = $subtitleFile->getCleanerData()->getPurgeLines();
        $trimmed = $subtitleFile->getCleanerData()->getTrimmedLines();
        $count = count($purged);

        $changes = [];
        foreach ($subtitleFile->getChangeReasons() as $reason) {
            if ($reason !== SubtitleChangeReason::AdBlocksRemoved && !$reason->isNormalization()) {
                $changes[] = ['text' => ucfirst($reason->value)];
            }
        }

        $removedWhat = match (true) {
            $count > 0 && $trimmed !== [] => CountFormatter::withNoun($count, 'ad cue', 'ad cues') . ' and the ad lines of ' . CountFormatter::withNoun(count($trimmed), 'cue', 'cues'),
            $count > 0 => CountFormatter::withNoun($count, 'ad cue', 'ad cues'),
            $trimmed !== [] => 'the ad lines of ' . CountFormatter::withNoun(count($trimmed), 'cue', 'cues'),
            default => '',
        };
        $summary = match (true) {
            $removedWhat !== '' => sprintf('%s %s', $dryRun ? 'Would remove' : 'Removed', $removedWhat),
            $dryRun    => 'Would clean the subtitle',
            default    => 'Cleaned the subtitle',
        };
        $report = FileReport::summary($summary);

        if ($changes !== []) {
            $report = $report->withDetail(FileReportDetail::tags($dryRun ? 'Would also' : 'Also', $changes, FileReportTagTone::Changed));
        }

        if ($purged !== [] || $trimmed !== []) {
            $lines = [];
            foreach ($purged as $line) {
                $time = $line->getOriginalStartTime() ?? '';
                $text = trim((string) preg_replace('/\s*\R\s*/u', ' / ', trim($line->getText())));
                $lines[] = trim($time . '  ' . $text);
            }
            // A trimmed cue lists only the rows it lost, because its line of dialogue stays.
            foreach ($trimmed as $line) {
                $time = $line->getOriginalStartTime() ?? '';
                $text = trim((string) preg_replace('/\s*\R\s*/u', ' / ', trim($line->getCleanerData()->getRemovedRows())));
                $lines[] = trim($time . '  ' . $text);
            }
            $report = $report->withDetail(FileReportDetail::output(implode("\n", $lines)));
        }

        return $report;
    }
}
