<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Web\Presenters\PageWindow;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The page numbers the shared pager shows. The first and last pages, the current page and
 * one neighbor each side are always there, and a gap never hides a single page.
 */
final class PageWindowTest extends TestCase
{
    /**
     * @param list<int|null> $expected
     */
    #[DataProvider('windows')]
    public function testThePagesShownForEachPosition(int $page, int $totalPages, array $expected): void
    {
        self::assertSame($expected, PageWindow::pages($page, $totalPages));
    }

    /**
     * @return iterable<string, array{int, int, list<int|null>}>
     */
    public static function windows(): iterable
    {
        yield 'one page' => [1, 1, [1]];
        yield 'two pages' => [2, 2, [1, 2]];
        yield 'five pages from the start fill in without a gap' => [1, 5, [1, 2, null, 5]];
        yield 'a gap of one page shows the page' => [3, 5, [1, 2, 3, 4, 5]];
        yield 'the middle of a long run gaps both sides' => [10, 20, [1, null, 9, 10, 11, null, 20]];
        yield 'near the start' => [2, 20, [1, 2, 3, null, 20]];
        yield 'near the end' => [19, 20, [1, null, 18, 19, 20]];
        yield 'the last page' => [20, 20, [1, null, 19, 20]];
        yield 'a page past the end clamps to the last' => [40, 20, [1, null, 19, 20]];
        yield 'a page below one clamps to the first' => [0, 3, [1, 2, 3]];
        yield 'no pages still shows page one' => [1, 0, [1]];
    }
}
