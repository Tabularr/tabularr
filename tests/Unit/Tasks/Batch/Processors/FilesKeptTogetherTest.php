<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Batch\Processors;

use App\Tasks\Batch\Processors\FilesKeptTogether;
use PHPUnit\Framework\TestCase;

/**
 * The files of one group are worked in one batch, whatever batches the run makes of them, and every
 * other file keeps the batch it had.
 */
final class FilesKeptTogetherTest extends TestCase
{
    public function testTheBatchesOfOneGroupBecomeTheFirstOfThem(): void
    {
        $together = new FilesKeptTogether([['/a', '/c'], ['/d', '/e']]);

        self::assertSame(
            [['/a', '/c'], ['/b'], ['/d', '/e'], ['/f']],
            self::batches($together, [['/a'], ['/b'], ['/c'], ['/d'], ['/e'], ['/f']]),
        );
    }

    /** A batch of a whole title that holds files of two groups joins both groups. */
    public function testABatchThatHoldsTwoGroupsJoinsThem(): void
    {
        $together = new FilesKeptTogether([['/a', '/c'], ['/b', '/d']]);

        self::assertSame([['/a', '/c', '/d', '/b']], self::batches($together, [['/a'], ['/c', '/d'], ['/b']]));
    }

    public function testARunWithNoGroupKeepsItsBatches(): void
    {
        self::assertSame([['/a'], ['/b']], self::batches(new FilesKeptTogether([]), [['/a'], ['/b']]));
        self::assertSame([], (new FilesKeptTogether([]))->takeAhead(['/a']));
    }

    /** The page that holds the first file of a group takes the rest, and a later page leaves them out. */
    public function testAPageTakesTheRestOfItsGroupsAheadOnce(): void
    {
        $together = new FilesKeptTogether([['/a', '/y', '/z']]);

        self::assertSame(['/z'], $together->takeAhead(['/a', '/b', '/y']));
        self::assertSame([true, true, false], [$together->isLeft('/b'), $together->isLeft('/y'), $together->isLeft('/z')]);
        self::assertSame([], $together->takeAhead(['/c']));
    }

    /**
     * @param list<list<string>> $batches
     * @return list<list<string>>
     */
    private static function batches(FilesKeptTogether $together, array $batches): array
    {
        $merged = [];
        foreach ($together->merged(array_map(static fn(array $paths): array => ['paths' => $paths, 'mode' => 'single', 'label' => $paths[0], 'meta' => []], $batches)) as $batch) {
            $merged[] = array_values($batch['paths']);
        }

        return $merged;
    }
}
