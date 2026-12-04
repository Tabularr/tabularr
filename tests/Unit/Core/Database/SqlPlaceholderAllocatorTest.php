<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Database;

use App\Core\Database\SqlPlaceholderAllocator;
use PHPUnit\Framework\TestCase;

/**
 * Covers {@see SqlPlaceholderAllocator}. The per-build counter that hands out unique bind
 * names (`:v1`, `:v2`, …) for one prepared statement's bindings.
 *
 * Pinned: the counter starts at 1 (pre-increment before use, not 0), each call advances it,
 * and a fresh allocator restarts. The property whose whole point is keeping the stateless
 * query builder re-entrant.
 */
final class SqlPlaceholderAllocatorTest extends TestCase
{
    public function testTheFirstNameIsV1(): void
    {
        // Pre-increment: the counter goes 0 -> 1 before the first name is built.
        self::assertSame(':v1', (new SqlPlaceholderAllocator())->next());
    }

    public function testSuccessiveCallsAdvanceTheCounter(): void
    {
        $allocator = new SqlPlaceholderAllocator();

        self::assertSame(':v1', $allocator->next());
        self::assertSame(':v2', $allocator->next());
        self::assertSame(':v3', $allocator->next());
    }

    public function testAFreshAllocatorRestartsAtV1(): void
    {
        // Two independent builds must not share a counter. This is the re-entrancy contract.
        $first = new SqlPlaceholderAllocator();
        $first->next();
        $first->next();

        self::assertSame(':v1', (new SqlPlaceholderAllocator())->next());
    }
}
