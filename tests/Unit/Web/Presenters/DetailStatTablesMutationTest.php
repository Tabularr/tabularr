<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Core\Utils\DateFormatter;
use App\Web\Presenters\DetailStatTables;
use PHPUnit\Framework\TestCase;

/** Detail tables retain every row, heading and escaped value. */
final class DetailStatTablesMutationTest extends TestCase
{
    /** Fact tables preserve row order and escape both cells. */
    public function testFactsRetainMultipleRowsAndTheirLabels(): void
    {
        self::assertSame(
            '<table class="chip-tooltip-table chip-tooltip-table--wrap"><thead><tr><th colspan="2">&lt;File&gt;</th></tr></thead>'
            . '<tbody><tr><td class="chip-tooltip-label">A &amp; B</td><td class="chip-tooltip-num">&quot;x&quot;</td></tr>'
            . '<tr><td class="chip-tooltip-label">Empty</td><td class="chip-tooltip-num"></td></tr></tbody></table>',
            DetailStatTables::facts([['label' => 'A & B', 'value' => '"x"'], ['label' => 'Empty']], null, '<File>'),
        );
    }

    /** Event tables preserve timestamp types at the formatter boundary. */
    public function testEventsPassNumericTimestampsAndDateStringsToTheFormatter(): void
    {
        $dates = $this->createMock(DateFormatter::class);
        $dates->expects(self::exactly(2))->method('eventHtml')->willReturnCallback(
            static function (int|string|null $event): string {
                self::assertContains($event, [123, '2026-01-02 03:04:05']);
                return '<time>' . $event . '</time>';
            },
        );
        $rows = [['label' => 'Modified', 'event' => '123'], ['label' => 'Added', 'event' => '2026-01-02 03:04:05']];
        $html = DetailStatTables::facts($rows, $dates);
        self::assertStringContainsString('<time>123</time>', $html);
        self::assertStringContainsString('<time>2026-01-02 03:04:05</time>', $html);
        self::assertStringContainsString('&lt;event&gt;', DetailStatTables::facts([['label' => 'Date', 'event' => '<event>']], null));
    }

    /** Count tables preserve every row and omit an absent overflow footer. */
    public function testCountsKeepAllRowsWithoutInventingMoreEntries(): void
    {
        self::assertSame(
            '<table class="chip-tooltip-table"><thead><tr><th colspan="3">&lt;Audio&gt;</th></tr></thead><tbody>'
            . '<tr><td class="chip-tooltip-label">A &amp; B</td><td class="chip-tooltip-num">1,234</td><td class="chip-tooltip-share">&lt;50%&gt;</td></tr>'
            . '<tr><td class="chip-tooltip-label">C</td><td class="chip-tooltip-num">0</td><td class="chip-tooltip-share">0%</td></tr></tbody></table>',
            DetailStatTables::counts(['title' => '<Audio>', 'rows' => [
                ['label' => 'A & B', 'count' => 1234, 'share' => '<50%>'],
                ['label' => 'C', 'count' => 0, 'share' => '0%'],
            ], 'more' => 0]),
        );
    }

    /**
     * The presenter draws the tables the title panel shows, its facts and its counts, and
     * nothing else, because a table no panel draws keeps markup of its own that drifts from the
     * panels' as they change.
     */
    public function testItDrawsOnlyTheTablesThePanelShows(): void
    {
        $methods = array_map(
            static fn(\ReflectionMethod $method): string => $method->getName(),
            (new \ReflectionClass(DetailStatTables::class))->getMethods(\ReflectionMethod::IS_PUBLIC),
        );

        self::assertSame(['facts', 'counts'], $methods);
    }
}
