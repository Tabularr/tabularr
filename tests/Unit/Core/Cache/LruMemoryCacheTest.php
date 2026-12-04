<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Cache;

use App\Core\Cache\LruMemoryCache;
use PHPUnit\Framework\TestCase;

final class LruMemoryCacheTest extends TestCase
{
    public function testKeepsAtMostItsCapacityAndEvictsTheColdestKey(): void
    {
        /** @var LruMemoryCache<string> $cache */
        $cache = new LruMemoryCache(3);

        $cache->put('a', 'A');
        $cache->put('b', 'B');
        $cache->put('c', 'C');
        $cache->put('d', 'D');

        $this->assertSame(3, $cache->count(), 'Capacity is a hard ceiling, not a hint.');
        $this->assertNull($cache->get('a'), 'The least recently used key is the one evicted.');
        $this->assertSame('B', $cache->get('b'));
        $this->assertSame('C', $cache->get('c'));
        $this->assertSame('D', $cache->get('d'));
    }

    public function testReadingAKeyMakesItTheFreshestSoEvictionTakesTheTrulyColdestOne(): void
    {
        // Without recency tracking this is where a bounded cache degenerates: the entry the
        // caller keeps asking for would be the one thrown away, turning every hit into a fetch.
        /** @var LruMemoryCache<string> $cache */
        $cache = new LruMemoryCache(2);

        $cache->put('a', 'A');
        $cache->put('b', 'B');
        $cache->get('a');
        $cache->put('c', 'C');

        $this->assertSame('A', $cache->get('a'), 'The re-read key survives.');
        $this->assertNull($cache->get('b'), 'The untouched key is evicted instead.');
    }

    public function testRewritingAKeyRefreshesItWithoutGrowingTheCache(): void
    {
        /** @var LruMemoryCache<string> $cache */
        $cache = new LruMemoryCache(2);

        $cache->put('a', 'A');
        $cache->put('b', 'B');
        $cache->put('a', 'A2');
        $cache->put('c', 'C');

        $this->assertSame(2, $cache->count());
        $this->assertSame('A2', $cache->get('a'), 'The rewrite both replaced and refreshed it.');
        $this->assertNull($cache->get('b'));
    }

    public function testWalkingManyDistinctKeysNeverGrowsPastCapacity(): void
    {
        // The failure this class exists to prevent: a library-sized walk that reads each key
        // exactly once used to leave every payload resident for the length of the run.
        /** @var LruMemoryCache<int> $cache */
        $cache = new LruMemoryCache(8);

        for ($i = 0; $i < 10_000; $i++) {
            $cache->put('key_' . $i, $i);
        }

        $this->assertSame(8, $cache->count());
        $this->assertSame(9999, $cache->get('key_9999'));
        $this->assertNull($cache->get('key_0'));
    }

    public function testForgetAndClearDropEntries(): void
    {
        /** @var LruMemoryCache<string> $cache */
        $cache = new LruMemoryCache(4);

        $cache->put('a', 'A');
        $cache->put('b', 'B');

        $cache->forget('a');
        $this->assertFalse($cache->has('a'));
        $this->assertTrue($cache->has('b'));

        $cache->clear();
        $this->assertSame(0, $cache->count());
        $this->assertFalse($cache->has('b'));
    }

    public function testCapacityIsFlooredAtOneSoAMisconfiguredKnobStillCaches(): void
    {
        /** @var LruMemoryCache<string> $cache */
        $cache = new LruMemoryCache(0);

        $cache->put('a', 'A');

        $this->assertSame(1, $cache->capacity());
        $this->assertSame('A', $cache->get('a'), 'A zero capacity would make every read a miss.');
    }
}
