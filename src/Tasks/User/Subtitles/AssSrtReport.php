<?php

declare(strict_types=1);

namespace App\Tasks\User\Subtitles;

use App\Core\Utils\CountFormatter;
use App\MediaProcessing\Subtitles\Conversion\AssSrtConversion;
use App\Tasks\Batch\Results\FileReport;
use App\Tasks\Batch\Results\FileReportDetail;
use App\Tasks\Batch\Results\FileReportTagTone;

/** Words the measured formatting and timing changes for either ASS tag removal task. */
final class AssSrtReport
{
    /** The label of the detail that lists the ASS tags a run translated into SRT formatting. */
    public const string TRANSLATED_LABEL = 'Translated to SRT';

    /**
     * The number of tags a detail of this report counts, the sum of its items, each of which names
     * one kind of tag with its count, as `\i: 2` for an italic line's opening and closing tags.
     *
     * @param list<array{text: string}> $items
     */
    public static function tagCount(array $items): int
    {
        $count = 0;
        foreach ($items as $item) {
            $count += (int) str_replace(',', '', substr(strrchr($item['text'], ':') ?: ':0', 1));
        }

        return $count;
    }

    public const array NOTICE = [
        'message' => 'Subtitles placed at the top or elsewhere on screen move to the bottom. Cues that showed at the same time become one cue. Colors, fonts, and effects are removed.',
        'type' => 'warning',
    ];

    /** The same warning for Remove ASS Tags from SRT Files, which keeps the position tags by default. */
    public const array NOTICE_KEEPING_POSITIONS = [
        'message' => 'Subtitles placed with a position tag such as {\an8} keep their place while Keep Position Tags is on, and subtitles placed any other way move to the bottom. Cues that showed at the same time in other places become one cue. Colors, fonts, and effects are removed unless Other Tags to Keep lists them.',
        'type' => 'warning',
    ];

    /** @param list<AssSrtConversion> $conversions */
    public static function of(array $conversions, bool $dryRun): FileReport
    {
        $report = FileReport::summary($dryRun ? 'Would remove ASS tags' : 'Removed ASS tags');
        $translated = $removed = [];
        $merged = $trimmed = $deleted = $largest = 0;
        foreach ($conversions as $conversion) {
            foreach ($conversion->translated as $kind => $count) {
                $translated[$kind] = ($translated[$kind] ?? 0) + $count;
            }
            foreach ($conversion->removed as $kind => $count) {
                $removed[$kind] = ($removed[$kind] ?? 0) + $count;
            }
            $merged += $conversion->merged;
            $trimmed += $conversion->trimmed;
            $deleted += $conversion->deleted;
            $largest = max($largest, $conversion->largestMergedLines);
        }
        foreach ([self::TRANSLATED_LABEL => $translated, 'Removed' => $removed] as $label => $counts) {
            if ($counts === []) {
                continue;
            }
            ksort($counts);
            $items = [];
            foreach ($counts as $kind => $count) {
                $items[] = ['text' => '\\' . $kind . ': ' . CountFormatter::format($count)];
            }
            $report = $report->withDetail(FileReportDetail::tags($label, $items, $label === 'Removed' ? FileReportTagTone::Removed : FileReportTagTone::Changed));
        }
        foreach (['Cues merged' => $merged, 'Cues trimmed' => $trimmed, 'Empty cues deleted' => $deleted, 'Largest merged cue' => $largest > 3 ? $largest : 0] as $label => $count) {
            if ($count === 0) {
                continue;
            }
            $tone = match ($label) {
                'Empty cues deleted' => FileReportTagTone::Removed,
                'Largest merged cue' => FileReportTagTone::Fact,
                default => FileReportTagTone::Changed,
            };
            $report = $report->withDetail(FileReportDetail::tags($label, [['text' => CountFormatter::withNoun($count, $label === 'Largest merged cue' ? 'line' : 'cue', $label === 'Largest merged cue' ? 'lines' : 'cues')]], $tone));
        }
        return $report;
    }
}
