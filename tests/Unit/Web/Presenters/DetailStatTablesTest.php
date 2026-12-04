<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Web\Presenters\DetailStatTables;
use PHPUnit\Framework\TestCase;

/** The tables inside the detail panel's file and title panels. */
final class DetailStatTablesTest extends TestCase
{
    public function testFactsEscapeTheirValuesAndTakeAnOptionalHeading(): void
    {
        $html = DetailStatTables::facts([['label' => 'Name', 'value' => 'A <b> & B.mkv']], null, 'File');

        self::assertStringContainsString('<thead><tr><th colspan="2">File</th></tr></thead>', $html);
        self::assertStringContainsString('<td class="chip-tooltip-num">A &lt;b&gt; &amp; B.mkv</td>', $html);
        self::assertStringNotContainsString('<thead>', DetailStatTables::facts([['label' => 'Size', 'value' => '1 MB']], null));
        self::assertSame('', DetailStatTables::facts([], null, 'File'));
    }

    public function testACountTableEndsWithTheEntriesItDoesNotList(): void
    {
        $html = DetailStatTables::counts([
            'title' => 'Audio languages',
            'rows' => [['label' => 'English', 'count' => 1417, 'share' => '100%']],
            'more' => 3,
        ]);

        self::assertStringContainsString('<th colspan="3">Audio languages</th>', $html);
        self::assertStringContainsString('<td class="chip-tooltip-num">1,417</td><td class="chip-tooltip-share">100%</td>', $html);
        self::assertStringContainsString('<td class="chip-tooltip-label chip-tooltip-more">3 more</td>', $html);
        self::assertSame('', DetailStatTables::counts(['title' => 'Video', 'rows' => [], 'more' => 0]));
    }
}
