<?php

declare(strict_types=1);

namespace Tests\Unit\MediaServer\Support;

use App\Config\SettingsRegistry;
use App\MediaServer\Support\MediaServerReadKeys;
use App\MediaServer\Support\MediaServerSyncStats;
use PHPUnit\Framework\TestCase;

/**
 * The change keys a pass read tell a change it read from a later save of the same item, and the
 * keys a run keeps stop at their limit, which leaves the rest to the next run.
 */
final class MediaServerReadKeysTest extends TestCase
{
    public function testAKeptKeyIsHeldAndAnotherVersionOfTheItemIsNot(): void
    {
        $keys = new MediaServerReadKeys();
        $keys->note('item-1:etag-a');

        self::assertTrue($keys->holds('item-1:etag-a'));
        self::assertFalse($keys->holds('item-1:etag-b'), 'A later save gives the item another etag.');
        self::assertFalse($keys->holds('item-2:etag-a'));
        self::assertSame(1, $keys->count());
    }

    public function testAnEmptyKeyIsNeitherKeptNorHeld(): void
    {
        $keys = new MediaServerReadKeys();
        $keys->note('');

        self::assertSame(0, $keys->count());
        self::assertFalse($keys->holds(''));
    }

    public function testAbsorbAddsTheKeysOfAnotherPass(): void
    {
        $first = new MediaServerReadKeys();
        $first->note('a:1');
        $second = new MediaServerReadKeys();
        $second->note('b:2');
        $first->absorb($second);

        self::assertTrue($first->holds('a:1'));
        self::assertTrue($first->holds('b:2'));
        self::assertSame(2, $first->count());
    }

    public function testNoKeyIsKeptPastTheLimit(): void
    {
        $keys = new MediaServerReadKeys();
        for ($i = 0; $i < SettingsRegistry::MEDIASERVER_READ_KEYS_LIMIT; $i++) {
            $keys->note('item-' . $i . ':etag');
        }
        $keys->note('one-more:etag');

        self::assertSame(SettingsRegistry::MEDIASERVER_READ_KEYS_LIMIT, $keys->count());
        self::assertFalse($keys->holds('one-more:etag'), 'A key past the limit is left to the next run.');
    }

    public function testStatsKeepNoKeyUntilAPassAsksForThem(): void
    {
        $stats = new MediaServerSyncStats();
        $stats->noteReadKey('a:1');
        self::assertSame(0, $stats->readKeys()->count());

        $stats->keepReadKeys();
        $stats->noteReadKey('a:1');
        $other = new MediaServerSyncStats();
        $other->keepReadKeys();
        $other->noteReadKey('b:2');
        $stats->absorb($other);

        self::assertTrue($stats->readKeys()->holds('a:1'));
        self::assertTrue($stats->readKeys()->holds('b:2'));
    }
}
