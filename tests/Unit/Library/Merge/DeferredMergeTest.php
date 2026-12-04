<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Merge;

use App\Library\Merge\DeferredMerge;
use PHPUnit\Framework\TestCase;

/** Holds the pending merge set to positive, distinct title ids in arrival order. */
final class DeferredMergeTest extends TestCase
{
    /** Deferred merges retain each positive title id once. */
    public function testInvalidIdsNeverEnterThePendingSet(): void
    {
        $deferred = new DeferredMerge();
        self::assertSame([], $deferred->titleIds());

        $deferred->owe([0, -1, 5, 5, 2, 0]);
        $deferred->owe([2, 7, -2]);

        self::assertSame([5, 2, 7], $deferred->titleIds());
    }
}
