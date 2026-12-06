<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\ReadsFolders;

/**
 * A small table, `data-table--sm`, has rows of 30 px, so a cell that wraps to a second line grows
 * its row past the others. In the small tables that hold names, titles, paths, or sentences, each
 * cell keeps one line, cut with an ellipsis where it does not fit and shown whole in its tooltip, or
 * the table takes the base rows of 44 px, which fit two lines, by leaving `data-table--sm` off.
 *
 * A cell keeps one line through a class that holds it to one: `data-table__fill`, which takes the
 * width the others leave and cuts its value, `data-table__fit` and `data-table__num`, which never
 * wrap, or a cell that holds a control, an icon, or the message of an empty table. A detail row
 * under a row is a note of its own and is left out.
 */
#[ReadsFolders('src/Web/Views')]
final class SmallTableRowsStayEvenTest extends TestCase
{
    private const string VIEWS = __DIR__ . '/../../../../src/Web/Views/';

    /** The classes that hold a cell to one line. */
    private const array ONE_LINE = [
        'data-table__fill',
        'data-table__fit',
        'data-table__num',
        'data-table__actions',
        'data-table__icon',
        'data-table__select',
        'table-empty',
    ];

    /** @return iterable<string, array{string}> */
    public static function views(): iterable
    {
        foreach ([
            'partials/review-matches-order-changes.php',
            'partials/history-file-tasks.php',
            'partials/history-folder-chart.php',
            'partials/import-report-modal.php',
            'partials/restore-report-modal.php',
            'partials/mediainfo-fast-differences.php',
            'partials/settings/backups/watch-history-accounts.php',
            'partials/settings/backups/watch-history-lines.php',
            'partials/settings/backups/watch-history-preview.php',
            'partials/settings/tags/sync-preview.php',
            'partials/settings/tags/tag-titles.php',
            'partials/settings/metadata/plex-provider-libraries.php',
            'partials/settings/tasks/task-option-values.php',
            'pages/developer/matcher-calibration.php',
        ] as $view) {
            yield $view => [$view];
        }
    }

    #[DataProvider('views')]
    public function testEveryCellOfASmallTableKeepsOneLine(string $view): void
    {
        self::assertSame([], self::cellsThatWrap((string) file_get_contents(self::VIEWS . $view)), $view . ' has a cell in a small table that can wrap. Give it a class that keeps it on one line, with ValueTitle::attribute() for its whole value, or leave data-table--sm off the table.');
    }

    public function testTheGuardFindsACellThatWraps(): void
    {
        $source = "<table class=\"data-table data-table--sm\">\n"
            . "<tr><td class=\"data-table__fill\">a</td><td>b</td><th scope=\"row\">c</th></tr>\n"
            . "<tr class=\"data-table__detail\"><td colspan=\"2\">note</td></tr>\n"
            . "</table>\n"
            . "<table class=\"data-table\"><tr><td>d</td></tr></table>\n";

        self::assertSame([[2, '<td>'], [2, '<th scope="row">']], self::cellsThatWrap($source));
    }

    /**
     * The line and the opening tag of each body cell of a small table that no class holds to one
     * line.
     *
     * @return list<array{int, string}>
     */
    private static function cellsThatWrap(string $source): array
    {
        $found = [];
        preg_match_all('#<table\b[^>]*class="[^"]*\bdata-table--sm\b[^"]*"[^>]*>.*?</table>#s', $source, $tables, PREG_OFFSET_CAPTURE);
        foreach ($tables[0] as [$table, $offset]) {
            $body = preg_replace('#<thead\b.*?</thead>#s', '', $table) ?? $table;
            $body = preg_replace_callback('#<tr\b[^>]*\bdata-table__detail\b[^>]*>.*?</tr>#s', static fn(array $row): string => str_repeat("\n", substr_count($row[0], "\n")), $body) ?? $body;
            $start = substr_count(substr($source, 0, $offset), "\n") + 1;
            preg_match_all('#<td\b[^>]*>|<th\b[^>]*\bscope="row"[^>]*>#', $body, $cells, PREG_OFFSET_CAPTURE);
            foreach ($cells[0] as [$cell, $at]) {
                preg_match('#\bclass="([^"]*)"#', $cell, $class);
                $classes = preg_split('/\s+/', $class[1] ?? '') ?: [];
                if (array_intersect($classes, self::ONE_LINE) === []) {
                    $found[] = [$start + substr_count(substr($body, 0, $at), "\n"), $cell];
                }
            }
        }

        return $found;
    }
}
