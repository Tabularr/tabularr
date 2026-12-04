<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views\Partials;

use PHPUnit\Framework\TestCase;

/**
 * The live library-statistics breakdown modal.
 *
 * Regression gate for a table that grew instead of clipping. With the default
 * `table-layout: auto` a column is sized by its widest content, so a single long
 * value made the whole table 677px wide inside a 463px modal. "Star Cinema
 * ABS-CBN Film Productions" under Studio / Network was the value. The scroller
 * then handed the user a horizontal bar over an otherwise short list, and the
 * value column's `max-width: 100%` was inert because the column had grown to
 * fit it.
 */
final class LibraryStatsBreakdownModalTest extends TestCase
{
    private const string PARTIAL = __DIR__ . '/../../../../../src/Web/Views/partials/library-stats-breakdown-modal.php';

    private const string DATA_TABLE_CSS = __DIR__ . '/../../../../../web/assets/css/app/data-table.css';

    private const string BREAKDOWN_CSS = __DIR__ . '/../../../../../web/assets/css/app/breakdown.css';

    public function testTheValueColumnIsCappedSoLongValuesEllipsize(): void
    {
        $html = $this->render();
        $tableCss = (string) preg_replace('/\s+/', '', (string) file_get_contents(self::DATA_TABLE_CSS));
        $breakdownCss = (string) file_get_contents(self::BREAKDOWN_CSS);

        // Only a fixed layout stops the table sizing itself to its content.
        self::assertStringContainsString('data-table--fixed', $html);
        self::assertStringContainsString(
            '.data-table--fixed{table-layout:fixed;}',
            $tableCss,
            'Without a fixed layout one long value widens the table past the modal.',
        );

        // Under a fixed layout the header row's widths are the column widths, so
        // the two numeric columns must declare one. Otherwise they split the
        // table evenly with the value column and the numbers get the same cap.
        foreach (['breakdown-num', 'breakdown-pct'] as $column) {
            self::assertStringContainsString('<th class="data-table__num ' . $column . '">', $html);
            self::assertSame(
                1,
                preg_match('/\.data-table \.' . $column . ' \{[^}]*width:/', $breakdownCss),
                "$column must declare the width its column gets under table-layout: fixed.",
            );
        }

        if (preg_match('/\.data-table__fill\{([^}]*)\}/', $tableCss, $value) !== 1) {
            self::fail('data-table.css no longer clips the .data-table__fill cell.');
        }

        self::assertStringContainsString('overflow:hidden', $value[1]);
        self::assertStringContainsString('text-overflow:ellipsis', $value[1]);
        self::assertStringContainsString('white-space:nowrap', $value[1]);
    }

    public function testTheValueCellCarriesTheClipClassAndTheUncutValue(): void
    {
        $html = $this->render();

        // The class is what the CSS above hangs on; the tooltip is the only way to
        // read a value the column just cut, and it has to be on the CELL because
        // a row whose label is not a filter link has no <a> to hang it on.
        self::assertStringContainsString(
            '<td class="data-table__fill" data-tooltip="Star Cinema – ABS-CBN Film Productions">',
            $html,
        );
        self::assertStringContainsString(
            '<td class="data-table__fill" data-tooltip="Unlinked &amp; Long Value">',
            $html,
        );
    }

    private function render(): string
    {
        $dimensionTitle = 'Title · Studio / Network';
        $dimension = 'title.studios';
        $libraryId = null;
        $scopeName = 'All Libraries';
        $rows = [
            ['label' => 'Star Cinema – ABS-CBN Film Productions', 'value' => 'Star Cinema', 'count' => 42],
            ['label' => 'Unlinked & Long Value', 'value' => 'Unlinked & Long Value', 'count' => 7],
        ];
        $uniqueValues = 2;
        $baseTotal = 100;

        ob_start();
        try {
            include self::PARTIAL;
        } finally {
            $html = (string) ob_get_clean();
        }

        return $html;
    }
}
