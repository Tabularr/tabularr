<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Repositories;

use App\Web\Repositories\FolderTitleSpans;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The titles live at each period's end, from the periods their files lived through. */
final class FolderTitleSpansTest extends TestCase
{
    /**
     * @param list<array{int, int, int}> $files each a title, its first period and the one it ended in
     * @param list<int> $expected
     */
    #[DataProvider('spans')]
    public function testCounts(array $files, array $expected): void
    {
        $spans = new FolderTitleSpans(4);
        foreach ($files as $file) {
            $spans->add(...$file);
        }

        self::assertSame($expected, $spans->counts());
    }

    /** @return iterable<string, array{list<array{int, int, int}>, list<int>}> */
    public static function spans(): iterable
    {
        yield 'no files' => [[], [0, 0, 0, 0]];
        yield 'a live file from before the chart' => [[[1, -1, 4]], [1, 1, 1, 1]];
        yield 'a title counts once however many files it has' => [[[1, 0, 4], [1, 1, 4], [1, 2, 4]], [1, 1, 1, 1]];
        yield 'an ended file covers the periods before the live one' => [[[1, 2, 4], [1, 0, 3]], [1, 1, 1, 1]];
        yield 'a gap between two files shows' => [[[1, 0, 1], [1, 2, 3]], [1, 0, 1, 0]];
        yield 'touching spans do not break' => [[[1, 0, 2], [1, 2, 3]], [1, 1, 1, 0]];
        yield 'nested spans keep the longer' => [[[1, 0, 3], [1, 1, 2]], [1, 1, 1, 0]];
        yield 'two spans from one start keep the later end' => [[[1, 0, 3], [1, 0, 1]], [1, 1, 1, 0]];
        yield 'a span that ended before the chart does not count' => [[[1, -1, -1]], [0, 0, 0, 0]];
        yield 'titles add up' => [[[1, 0, 4], [2, 1, 4], [3, 1, 2]], [1, 3, 2, 2]];
        yield 'a file with no title is left out' => [[[0, 0, 4]], [0, 0, 0, 0]];
    }
}
