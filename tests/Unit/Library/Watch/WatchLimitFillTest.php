<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Watch;

use App\Library\Watch\WatchLimitFill;
use App\Library\Watch\WatchScopeCount;
use PHPUnit\Framework\TestCase;

/** The limit is filled path by path in library order, and a path that does not fit is skipped. */
final class WatchLimitFillTest extends TestCase
{
    public function testPathsFillInOrderUntilOneDoesNotFit(): void
    {
        $fill = WatchLimitFill::fill([self::entry('/a', 40), self::entry('/b', 50), self::entry('/c', 20)], 100);

        self::assertSame(['/a', '/b'], $fill['fit']);
        self::assertSame(['/c'], $fill['unfit']);
        self::assertSame(90, $fill['used']);
    }

    public function testASmallerPathAfterOneThatDoesNotFitStillFits(): void
    {
        $fill = WatchLimitFill::fill([self::entry('/large', 101, false), self::entry('/small', 30)], 100);

        self::assertSame(['/small'], $fill['fit']);
        self::assertSame(['/large'], $fill['unfit']);
    }

    public function testAPathThatFillsTheLimitExactlyFits(): void
    {
        self::assertSame(['/a'], WatchLimitFill::fill([self::entry('/a', 100)], 100)['fit']);
    }

    public function testAnEvictedPathIsLeftOutWhateverItCounts(): void
    {
        $fill = WatchLimitFill::fill([self::entry('/a', 1), self::entry('/b', 1)], 100, ['/b' => true]);

        self::assertSame(['/a'], $fill['fit']);
        self::assertSame(['/b'], $fill['unfit']);
    }

    /** @return array{path: string, count: WatchScopeCount} */
    private static function entry(string $path, int $directories, bool $complete = true): array
    {
        return ['path' => $path, 'count' => new WatchScopeCount($directories, $complete)];
    }
}
