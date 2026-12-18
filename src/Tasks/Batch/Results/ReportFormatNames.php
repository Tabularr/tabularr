<?php

declare(strict_types=1);

namespace App\Tasks\Batch\Results;

use App\Core\Utils\Cast;
use App\MediaInfo\Display\MediaInfoDisplayLabels;
use App\Tasks\Contracts\StagedAdjustmentKind;
use App\Tasks\Execution\ItemsAdjustment;

/**
 * Shows a run's report with the media table's names for the formats it names, such as TrueHD for
 * MediaInfo's "MLP FBA" and MP3 for "MPEG Audio" of Layer 3, when the setting that turns those names
 * on is on, as the media table shows them.
 *
 * The report stores MediaInfo's own format and lists each one a detail names, and the Choose Items
 * adjustment lists the formats of the tracks its items name, so the names are chosen when a page
 * draws the report, as the task monitor, the Staged Files page, and its Choose Items dialog do, and
 * a stored report reads right after any change of the names or of the setting. The run's log line
 * is written once, so {@see logLine()} names the formats as the setting stands when the run writes
 * it. A detail or an adjustment that lists no format is shown as it was stored.
 */
final class ReportFormatNames
{
    /** The report as a page shows it, with each listed format under the table's name for it. */
    public static function shown(FileReport $report, bool $friendlyLabels): FileReport
    {
        if (!$friendlyLabels) {
            return $report;
        }

        $shown = new FileReport($report->summary, array_map(self::detail(...), $report->details), $report->code, $report->subject, $report->written, $report->adjustment);

        return $report->adjustment === [] ? $shown : $shown->withAdjustment(self::adjustment($report->adjustment));
    }

    /** The report as one task-log line, with each listed format under the table's name for it while the setting is on. */
    public static function logLine(FileReport $report, bool $friendlyLabels): string
    {
        return self::shown($report, $friendlyLabels)->toLogLine();
    }

    /**
     * A Choose Items adjustment's item labels with the formats its `formats` lists named as the
     * table names them, and the same for each Choose Items entry of its `also`.
     *
     * @param array<string, mixed> $adjustment
     * @return array<string, mixed>
     */
    private static function adjustment(array $adjustment): array
    {
        if (($adjustment['kind'] ?? null) === StagedAdjustmentKind::ChooseItems->value) {
            $adjustment = self::items($adjustment);
        }
        if (is_array($adjustment['also'] ?? null)) {
            $adjustment['also'] = array_map(
                static fn(mixed $entry): mixed => is_array($entry) && ($entry['kind'] ?? null) === StagedAdjustmentKind::ChooseItems->value ? self::items(Cast::toStringKeyedArray($entry)) : $entry,
                $adjustment['also'],
            );
        }

        return $adjustment;
    }

    /**
     * @param array<string, mixed> $adjustment
     * @return array<string, mixed>
     */
    private static function items(array $adjustment): array
    {
        $map = self::mapFor(FileReportDetail::formatsFrom($adjustment[ItemsAdjustment::FORMATS] ?? null));
        if ($map === null || !is_array($adjustment['items'] ?? null)) {
            return $adjustment;
        }
        $adjustment['items'] = array_map(
            static fn(mixed $item): mixed => is_array($item) && is_string($item['label'] ?? null) ? [...$item, 'label' => $map($item['label'])] : $item,
            $adjustment['items'],
        );

        return $adjustment;
    }

    private static function detail(FileReportDetail $detail): FileReportDetail
    {
        $map = self::mapFor($detail->formats);

        return $map === null ? $detail : $detail->withWordsMapped($map);
    }

    /**
     * The map that names each of the formats as the table names it in a text, or null when the table
     * names none of them apart from MediaInfo.
     *
     * @param list<array{kind: string, format: string, profile: string}> $formats
     * @return (\Closure(string): string)|null
     */
    private static function mapFor(array $formats): ?\Closure
    {
        // Two tracks of one format that the table names apart, such as MP3 and MP2 for "MPEG
        // Audio", cannot be told apart in the words, so that format keeps MediaInfo's name.
        $names = [];
        foreach ($formats as $format) {
            $label = MediaInfoDisplayLabels::label($format['kind'], $format['format'], $format['profile'] === '' ? null : $format['profile']) ?? '';
            $names[$format['format']] = isset($names[$format['format']]) && $names[$format['format']] !== $label ? '' : $label;
        }
        $names = array_filter($names, static fn(string $label, int|string $format): bool => $label !== '' && $label !== (string) $format, ARRAY_FILTER_USE_BOTH);
        if ($names === []) {
            return null;
        }
        // The longest format first, so "DTS LBR" is named before a shorter format it starts with.
        uksort($names, static fn(int|string $a, int|string $b): int => strlen((string) $b) <=> strlen((string) $a));

        return static function (string $words) use ($names): string {
            foreach ($names as $format => $label) {
                $format = (string) $format;
                // A title that is not valid UTF-8 fails a `/u` match, so it is matched with ASCII letters as the boundary.
                $named = preg_replace('/(?<![\p{L}\p{N}])' . preg_quote($format, '/') . '(?![\p{L}\p{N}])/u', $label, $words)
                    ?? preg_replace('/(?<![A-Za-z0-9])' . preg_quote($format, '/') . '(?![A-Za-z0-9])/', $label, $words);
                $words = $named ?? $words;
            }

            return $words;
        };
    }
}
