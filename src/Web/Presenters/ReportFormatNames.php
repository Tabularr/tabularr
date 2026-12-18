<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\MediaInfo\Display\MediaInfoDisplayLabels;
use App\Tasks\Batch\Results\FileReport;
use App\Tasks\Batch\Results\FileReportDetail;

/**
 * Shows a run's report with the media table's names for the formats it names, such as TrueHD for
 * MediaInfo's "MLP FBA" and MP3 for "MPEG Audio" of Layer 3, when the setting that turns those names
 * on is on, as the media table shows them.
 *
 * The report stores MediaInfo's own format and lists each one a detail names, so the names are
 * chosen when the task monitor draws the row and a stored report reads right after any change of
 * the names or of the setting. A detail that lists no format is shown as it was stored.
 */
final class ReportFormatNames
{
    /** The report as the task monitor shows it, with each listed format under the table's name for it. */
    public static function shown(FileReport $report, bool $friendlyLabels): FileReport
    {
        if (!$friendlyLabels) {
            return $report;
        }

        return new FileReport($report->summary, array_map(self::detail(...), $report->details));
    }

    private static function detail(FileReportDetail $detail): FileReportDetail
    {
        // Two tracks of one format that the table names apart, such as MP3 and MP2 for "MPEG
        // Audio", cannot be told apart in the detail's words, so that format keeps MediaInfo's name.
        $names = [];
        foreach ($detail->formats as $format) {
            $label = MediaInfoDisplayLabels::label($format['kind'], $format['format'], $format['profile'] === '' ? null : $format['profile']) ?? '';
            $names[$format['format']] = isset($names[$format['format']]) && $names[$format['format']] !== $label ? '' : $label;
        }
        $names = array_filter($names, static fn(string $label, int|string $format): bool => $label !== '' && $label !== (string) $format, ARRAY_FILTER_USE_BOTH);
        if ($names === []) {
            return $detail;
        }
        // The longest format first, so "DTS LBR" is named before a shorter format it starts with.
        uksort($names, static fn(int|string $a, int|string $b): int => strlen((string) $b) <=> strlen((string) $a));

        return $detail->withWordsMapped(static function (string $words) use ($names): string {
            foreach ($names as $format => $label) {
                $format = (string) $format;
                // A title that is not valid UTF-8 fails a `/u` match, so it is matched with ASCII letters as the boundary.
                $named = preg_replace('/(?<![\p{L}\p{N}])' . preg_quote($format, '/') . '(?![\p{L}\p{N}])/u', $label, $words)
                    ?? preg_replace('/(?<![A-Za-z0-9])' . preg_quote($format, '/') . '(?![A-Za-z0-9])/', $label, $words);
                $words = $named ?? $words;
            }

            return $words;
        });
    }
}
