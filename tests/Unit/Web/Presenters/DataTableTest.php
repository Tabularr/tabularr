<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Web\Presenters\Badge;
use App\Web\Presenters\BadgeTone;
use App\Web\Presenters\DataTable;
use PHPUnit\Framework\TestCase;

/**
 * The sortable heads every data table draws.
 *
 * The arrow shows only once the rows leave their default order, so the `aria-sort` value,
 * the `is-sorted` mark, the icon of each order, the attributes and the escaping are pinned.
 */
final class DataTableTest extends TestCase
{
    /** A reserve puts each value on a line of its own, hidden from a screen reader, which reads the rows instead. */
    public function testAReserveHoldsEachValueOnALineOfItsOwn(): void
    {
        self::assertSame(
            '<span class="data-table__reserve" aria-hidden="true"><span>Warning</span><span>Error</span></span>',
            DataTable::reserve(['Warning', 'Error']),
        );
    }

    /** A reserve escapes the texts it holds, so a view hands it words rather than markup. */
    public function testAReserveEscapesItsTexts(): void
    {
        self::assertSame(
            '<span class="data-table__reserve" aria-hidden="true"><span>&lt;b&gt; &amp; &quot;</span></span>',
            DataTable::reserve(['<b> & "']),
        );
    }

    /** A reserve of badges draws each label as a badge in its tone, escaped as every badge is. */
    public function testAReserveOfBadgesDrawsEachLabelInItsTone(): void
    {
        self::assertSame(
            '<span class="data-table__reserve" aria-hidden="true"><span>'
            . Badge::html('Warning', BadgeTone::Warning) . '</span><span>' . Badge::html('<Area>') . '</span></span>',
            DataTable::reserveBadges(['Warning' => BadgeTone::Warning, '<Area>' => BadgeTone::Neutral]),
        );
        self::assertStringContainsString('&lt;Area&gt;', DataTable::reserveBadges(['<Area>' => BadgeTone::Neutral]));
    }

    public function testAColumnThatDoesNotSortTheRowsSaysNoneAndDrawsNoArrow(): void
    {
        self::assertSame(
            '<th aria-sort="none"><button type="button" class="data-table__sort">Size</button></th>',
            DataTable::sortHead('Size', null),
        );
    }

    public function testTheDefaultOrderSaysItsDirectionWithoutTheArrow(): void
    {
        self::assertSame(
            '<th class="data-table__num" aria-sort="descending"><button type="button" class="data-table__sort">Trashed</button></th>',
            DataTable::sortHead('Trashed', 'desc', changed: false, class: 'data-table__num'),
        );
    }

    public function testAChangedOrderMarksAndDrawsOnlyTheSortedColumn(): void
    {
        self::assertSame(
            '<th aria-sort="ascending"><button type="button" class="data-table__sort is-sorted">Name'
            . '<i class="fa-solid fa-sort-up data-table__sort-icon" aria-hidden="true"></i></button></th>',
            DataTable::sortHead('Name', 'asc', changed: true),
        );
        self::assertStringContainsString('fa-sort-down data-table__sort-icon', DataTable::sortHead('Name', 'desc', changed: true));
        self::assertSame(
            '<th aria-sort="none"><button type="button" class="data-table__sort">Size</button></th>',
            DataTable::sortHead('Size', null, changed: true),
        );
    }

    public function testTheAttributesAndTheDefaultAreWrittenAndEscaped(): void
    {
        self::assertSame(
            '<th aria-sort="ascending" data-sort-default="asc" data-sort-key="index">'
            . '<button type="button" class="data-table__sort" data-action="cues.sort" hx-get="/x?a=1&amp;b=&quot;2&quot;" disabled>'
            . '&lt;#&gt;</button></th>',
            DataTable::sortHead(
                '<#>',
                'asc',
                attributes: ['data-action' => 'cues.sort', 'hx-get' => '/x?a=1&b="2"', 'disabled' => true],
                cellAttributes: ['data-sort-key' => 'index'],
                defaultDirection: 'asc',
            ),
        );
    }
}
