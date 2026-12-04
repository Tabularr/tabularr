<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Core\Utils\CountFormatter;
use App\Core\Utils\DateFormatter;

/**
 * The tables inside the detail panel's file and title panels, in the chip tooltip's markup.
 *
 * `facts()` draws label and value rows, and `counts()` the library panel's label, count and
 * share columns. Every method escapes what it prints, and a table with no rows renders nothing.
 */
final class DetailStatTables
{
    /**
     * Label and value rows. An `event` row is an instant, drawn through the request's formatter.
     * `$hug` starts each value beside the longest label, for a table set in a row of columns.
     *
     * @param list<array{label: string, value?: string, event?: string}> $rows
     */
    public static function facts(array $rows, ?DateFormatter $dates, string $heading = '', bool $hug = false): string
    {
        if ($rows === []) {
            return '';
        }
        $body = '';
        foreach ($rows as $row) {
            if (isset($row['event'])) {
                // A file's mtime arrives as a Unix timestamp in a string, which strtotime() cannot read.
                $event = ctype_digit($row['event']) ? (int) $row['event'] : $row['event'];
                $value = $dates !== null ? $dates->eventHtml($event) : ViewEscape::escape($row['event']);
            } else {
                $value = ViewEscape::escape($row['value'] ?? '');
            }
            $body .= '<tr><td class="chip-tooltip-label">' . ViewEscape::escape($row['label']) . '</td>'
                . '<td class="chip-tooltip-num">' . $value . '</td></tr>';
        }

        return '<table class="chip-tooltip-table chip-tooltip-table--wrap' . ($hug ? ' chip-tooltip-table--hug' : '') . '">'
            . self::head($heading, 2) . '<tbody>' . $body . '</tbody></table>';
    }

    /**
     * A count table, with an `N more` row for the entries it does not list.
     *
     * @param array{title: string, rows: list<array{label: string, count: int, share: string}>, more: int} $table
     */
    public static function counts(array $table): string
    {
        if ($table['rows'] === []) {
            return '';
        }
        $body = '';
        foreach ($table['rows'] as $row) {
            $body .= '<tr><td class="chip-tooltip-label">' . ViewEscape::escape($row['label']) . '</td>'
                . '<td class="chip-tooltip-num">' . CountFormatter::format($row['count']) . '</td>'
                . '<td class="chip-tooltip-share">' . ViewEscape::escape($row['share']) . '</td></tr>';
        }
        if ($table['more'] > 0) {
            $body .= '<tr><td class="chip-tooltip-label chip-tooltip-more">' . CountFormatter::format($table['more']) . ' more</td></tr>';
        }

        return '<table class="chip-tooltip-table">' . self::head($table['title'], 3) . '<tbody>' . $body . '</tbody></table>';
    }

    /** A table heading, or nothing when the panel's own title already names the table. */
    private static function head(string $heading, int $columns): string
    {
        return $heading === ''
            ? ''
            : '<thead><tr><th colspan="' . $columns . '">' . ViewEscape::escape($heading) . '</th></tr></thead>';
    }
}
