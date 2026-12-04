<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Query;

use App\Web\Query\TagViewPage;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Checks page-count boundaries for empty totals and nonpositive page sizes.
 */
final class TagViewPageTest extends TestCase
{
    #[DataProvider('pageCounts')]
    public function testPageCountsClampEmptyAndInvalidPageSizes(int $total, int $per, int $expected): void
    {
        self::assertSame($expected, (new TagViewPage([], $total, 1, $per))->pageCount());
    }

    /** @return iterable<string, array{int, int, int}> */
    public static function pageCounts(): iterable
    {
        yield 'one row per page' => [5, 1, 5];
        yield 'zero page size' => [5, 0, 5];
        yield 'negative page size' => [5, -1, 5];
        yield 'empty page' => [0, 25, 1];
        yield 'complete last page' => [50, 25, 2];
        yield 'partial last page' => [51, 25, 3];
    }
}
