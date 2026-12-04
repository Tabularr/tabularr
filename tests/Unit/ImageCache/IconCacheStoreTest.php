<?php

declare(strict_types=1);

namespace Tests\Unit\ImageCache;

use App\Config\Config;
use App\Config\SettingsRegistry;
use App\Core\Logging\LoggerInterface;
use App\ImageCache\IconCacheStore;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The store answers three things, and the third is why it exists: the catalog was asked
 * and has nothing. A misspelled icon name renders on every row of every page, so without
 * a remembered miss each of those rows is an upstream round trip.
 */
final class IconCacheStoreTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const int HIT_TTL = 3600;
    private const int MISS_TTL = 600;

    private string $dataDir;
    private IconCacheStore $store;

    protected function setUp(): void
    {
        $this->dataDir = $this->createTemporaryDirectory('iconstore');

        $config = self::createStub(Config::class);
        $config->method('getDataDir')->willReturn($this->dataDir);
        $config->method('getDbDir')->willReturn($this->dataDir);

        $this->store = new IconCacheStore($config, self::createStub(LoggerInterface::class));
    }

    /** Empty-path guard removals cannot turn disabled caching into a rooted path. */
    public function testPathsStayEmptyWhenLocalEmptyGuardsAreRemoved(): void
    {
        $source = file_get_contents(__DIR__ . '/../../../src/ImageCache/IconCacheStore.php');
        self::assertIsString($source);
        $class = 'IconCacheStoreWithoutEmptyGuards' . bin2hex(random_bytes(4));
        $source = str_replace(
            ['final class IconCacheStore', "        if (\$baseDir === '') {\n            return '';\n        }\n", "\$dir === '' ? '' : "],
            ['final class ' . $class, '', ''],
            $source,
        );
        $fixture = $this->dataDir . '/mutated-store.php';
        file_put_contents($fixture, $source);
        require_once $fixture;

        $config = self::createStub(Config::class);
        $config->method('getDataDir')->willReturn('');
        $config->method('getDbDir')->willReturn('');
        $className = 'App\\ImageCache\\' . $class;
        if (!class_exists($className)) {
            self::fail('The mutated cache fixture does not define its class.');
        }
        $reflection = new \ReflectionClass($className);
        $store = $reflection->newInstance($config, self::createStub(LoggerInterface::class));

        self::assertSame('', $reflection->getMethod('directory')->invoke($store));
        self::assertSame('', $reflection->getMethod('pathFor')->invoke($store, 'probe', 'cache'));
    }

    public function testNothingCachedReadsAsNull(): void
    {
        self::assertNull($this->store->read('never_asked', self::HIT_TTL, self::MISS_TTL));
    }

    public function testAStoredIconComesBackByteForByte(): void
    {
        // Binary with embedded newlines: the content type is the first line, so a body
        // carrying "\n" must not be read as a header boundary.
        $body = "\x89PNG\r\n\x1a\n" . "row1\nrow2";
        $this->store->storeBody('selfhst_sonarr', $body, 'image/png');

        $entry = $this->store->read('selfhst_sonarr', self::HIT_TTL, self::MISS_TTL);

        self::assertNotNull($entry);
        self::assertFalse($entry->isMiss());
        self::assertSame($body, $entry->body);
        self::assertSame('image/png', $entry->contentType);
    }

    public function testAStoredMissReadsAsAMissRatherThanAsNothing(): void
    {
        $this->store->storeMiss('iconify_mdi_nosuch');

        $entry = $this->store->read('iconify_mdi_nosuch', self::HIT_TTL, self::MISS_TTL);

        self::assertNotNull($entry, 'a remembered miss must not read as "never asked"');
        self::assertTrue($entry->isMiss());
    }

    /** An icon that arrives after a miss was recorded takes over, and the miss goes. */
    public function testStoringAnIconClearsTheMissBesideIt(): void
    {
        $this->store->storeMiss('iconify_mdi_movie');
        $this->store->storeBody('iconify_mdi_movie', '<svg/>', 'image/svg+xml');

        $entry = $this->store->read('iconify_mdi_movie', self::HIT_TTL, self::MISS_TTL);

        self::assertNotNull($entry);
        self::assertFalse($entry->isMiss());
        self::assertSame([], glob($this->dataDir . '/cache/icons/*.miss'));
    }

    public function testAnEntryPastItsTtlReadsAsNothing(): void
    {
        $this->store->storeBody('iconify_mdi_movie', '<svg/>', 'image/svg+xml');
        $this->age('iconify_mdi_movie.cache', self::HIT_TTL + 60);

        self::assertNull($this->store->read('iconify_mdi_movie', self::HIT_TTL, self::MISS_TTL));
    }

    public function testAMissPastItsTtlReadsAsNothing(): void
    {
        $this->store->storeMiss('iconify_mdi_nosuch');
        $this->age('iconify_mdi_nosuch.miss', self::MISS_TTL + 60);

        self::assertNull($this->store->read('iconify_mdi_nosuch', self::HIT_TTL, self::MISS_TTL));
    }

    /**
     * The sweeper takes what a read has stopped serving and nothing a read would still
     * serve, which is what keeps the two from disagreeing.
     */
    public function testTheSweeperTakesTheExpiredAndLeavesTheRest(): void
    {
        $this->store->storeBody('fresh', '<svg/>', 'image/svg+xml');
        $this->store->storeBody('stale', '<svg/>', 'image/svg+xml');
        $this->age('stale.cache', self::HIT_TTL + 60);

        self::assertSame(1, $this->store->sweepExpired(self::HIT_TTL, self::MISS_TTL));
        self::assertNotNull($this->store->read('fresh', self::HIT_TTL, self::MISS_TTL));
        self::assertNull($this->store->read('stale', self::HIT_TTL, self::MISS_TTL));
    }

    /**
     * Two icons cannot reach one file.
     *
     * The key used to be the three parts joined by `_`, which left collision freedom
     * resting on `_` being absent from every collection and every name. That is true of
     * the six collections the app fetches today and is not a property either catalog
     * promises, so the key is a digest of the parts instead.
     */
    public function testTwoIconsThatWouldFlattenAlikeGetDifferentKeys(): void
    {
        self::assertNotSame(
            IconCacheStore::iconKey('iconify', 'mdi', 'movie_open'),
            IconCacheStore::iconKey('iconify', 'mdi_movie', 'open'),
        );
        self::assertNotSame(
            IconCacheStore::iconKey('iconify', '', 'sonarr'),
            IconCacheStore::iconKey('selfhst', '', 'sonarr'),
        );
    }

    /** The two icons above are two files, which is the property the key exists for. */
    public function testTwoIconsThatWouldFlattenAlikeAreTwoEntries(): void
    {
        $one = IconCacheStore::iconKey('iconify', 'mdi', 'movie_open');
        $two = IconCacheStore::iconKey('iconify', 'mdi_movie', 'open');

        $this->store->storeBody($one, 'ONE', 'image/svg+xml');
        $this->store->storeBody($two, 'TWO', 'image/svg+xml');

        $first = $this->store->read($one, self::HIT_TTL, self::MISS_TTL);
        $second = $this->store->read($two, self::HIT_TTL, self::MISS_TTL);
        self::assertNotNull($first);
        self::assertNotNull($second);
        self::assertSame('ONE', $first->body);
        self::assertSame('TWO', $second->body);
    }

    /** A finished write leaves the entry and nothing beside it. */
    public function testAFinishedWriteLeavesNoTemporaryFile(): void
    {
        $this->store->storeBody('iconify_mdi_movie', '<svg/>', 'image/svg+xml');

        self::assertSame([], glob($this->dataDir . '/cache/icons/*.tmp'));
    }

    /**
     * A write that did not finish leaves a file nothing will ever read or rename, so the
     * sweeper collects it rather than leaving it in the directory for good.
     */
    public function testTheSweeperTakesAnOrphanedTemporary(): void
    {
        $orphan = $this->dataDir . '/cache/icons/abandoned.cache.deadbeef.tmp';
        $this->store->storeBody('iconify_mdi_movie', '<svg/>', 'image/svg+xml');
        file_put_contents($orphan, 'half an ic');
        touch($orphan, time() - self::MISS_TTL - 60);
        clearstatcache();

        self::assertSame(1, $this->store->sweepExpired(self::HIT_TTL, self::MISS_TTL));
        self::assertFileDoesNotExist($orphan);
        self::assertNotNull($this->store->read('iconify_mdi_movie', self::HIT_TTL, self::MISS_TTL));
    }

    /** A search key folds a whole query into one filename, so it is hashed past the limit. */
    public function testAnOversizedKeyStillRoundTrips(): void
    {
        $key = 'search_' . str_repeat('abcdefghij', 30);

        $this->store->storeBody($key, '{"icons":[]}', 'application/json');

        $entry = $this->store->read($key, self::HIT_TTL, self::MISS_TTL);
        self::assertNotNull($entry);
        self::assertSame('{"icons":[]}', $entry->body);
    }

    /** Two keys that flatten to the same characters must not read as one another. */
    public function testTwoKeysThatFlattenAlikeStayApart(): void
    {
        $this->store->storeBody('search_' . str_repeat('a', 200) . '_one', 'ONE', 'application/json');
        $this->store->storeBody('search_' . str_repeat('a', 200) . '_two', 'TWO', 'application/json');

        $one = $this->store->read('search_' . str_repeat('a', 200) . '_one', self::HIT_TTL, self::MISS_TTL);
        $two = $this->store->read('search_' . str_repeat('a', 200) . '_two', self::HIT_TTL, self::MISS_TTL);

        self::assertNotNull($one);
        self::assertNotNull($two);
        self::assertSame('ONE', $one->body);
        self::assertSame('TWO', $two->body);
    }

    /**
     * The host marker is the store's third answer, beside a hit and a miss, and it is
     * about the catalog rather than about any icon.
     */
    public function testAHostMarkerIsRememberedUntilItsTtlAndCanBeCleared(): void
    {
        self::assertFalse($this->store->isHostDown('api.iconify.design', 120));

        $this->store->markHostDown('api.iconify.design');
        self::assertTrue($this->store->isHostDown('api.iconify.design', 120));
        self::assertFalse($this->store->isHostDown('cdn.jsdelivr.net', 120), 'one host answered for another');

        $this->age('host_api.iconify.design.down', 180);
        self::assertFalse($this->store->isHostDown('api.iconify.design', 120));

        $this->store->markHostDown('api.iconify.design');
        $this->store->markHostAnswered('api.iconify.design');
        self::assertFalse($this->store->isHostDown('api.iconify.design', 120));
    }

    /**
     * The sweeper is about entries that stop being asked for, and a marker is neither.
     * There is one per catalog host and each is overwritten in place.
     */
    public function testTheSweeperLeavesTheHostMarkers(): void
    {
        $this->store->storeBody('iconify_mdi_stale', '<svg/>', 'image/svg+xml');
        $this->age('iconify_mdi_stale.cache', self::HIT_TTL + 60);
        $this->store->markHostDown('api.iconify.design');

        self::assertSame(1, $this->store->sweepExpired(self::HIT_TTL, self::MISS_TTL));
        self::assertFileExists($this->dataDir . '/cache/icons/host_api.iconify.design.down');
    }

    /** Caching is off rather than broken when the app has nowhere to write. */
    public function testNoWritableLocationMeansNoCacheAndNoError(): void
    {
        $previous = getcwd();
        self::assertIsString($previous);
        $root = $this->createTemporaryDirectory('icon-cache-disabled');
        chdir($root);
        try {
            $config = self::createStub(Config::class);
            $config->method('getDataDir')->willReturn('');
            $config->method('getDbDir')->willReturn('');
            $store = new IconCacheStore($config, self::createStub(LoggerInterface::class));

            $store->storeBody('k', '<svg/>', 'image/svg+xml');
            $store->storeMiss('k');
            $store->markHostDown('api.iconify.design');
            self::assertFalse($store->isHostDown('api.iconify.design', 120));
            $store->markHostAnswered('api.iconify.design');
            self::assertFalse($store->isHostAnswering('api.iconify.design', 120));
            self::assertFalse($store->claimHostProbe('api.iconify.design')->isHeldElsewhere());
            self::assertFalse($store->claimHostProbe('api.iconify.design')->isHeldElsewhere(), 'a gate with no lock file stopped a fetch');
            $store->markIconUndelivered();
            self::assertFalse($store->hadUndeliveredIcon(3600));
            self::assertFalse($store->hasFreshBody('k', self::HIT_TTL));
            self::assertFalse($store->hasFreshMiss('k', self::MISS_TTL));

            self::assertNull($store->read('k', self::HIT_TTL, self::MISS_TTL));
            self::assertSame(0, $store->sweepExpired(self::HIT_TTL, self::MISS_TTL));
            self::assertSame(['.', '..'], scandir($root));
        } finally {
            chdir($previous);
        }
    }

    /**
     * The existence question is asked once per distinct icon on a page, and reading the
     * SVG to answer it would pay for the icon on every row that shows it.
     */
    public function testAFreshBodyIsSeenWithoutBeingRead(): void
    {
        self::assertFalse($this->store->hasFreshBody('iconify_mdi_movie', self::HIT_TTL));

        $this->store->storeBody('iconify_mdi_movie', '<svg/>', 'image/svg+xml');

        self::assertTrue($this->store->hasFreshBody('iconify_mdi_movie', self::HIT_TTL));
        self::assertFalse($this->store->hasFreshMiss('iconify_mdi_movie', self::MISS_TTL));

        $this->age('iconify_mdi_movie.cache', self::HIT_TTL + 60);
        self::assertFalse($this->store->hasFreshBody('iconify_mdi_movie', self::HIT_TTL));
    }

    /** A remembered miss is the answer that stops a renderer emitting a mask that cannot draw. */
    public function testAFreshMissIsSeenWithoutBeingRead(): void
    {
        self::assertFalse($this->store->hasFreshMiss('iconify_mdi_nosuch', self::MISS_TTL));

        $this->store->storeMiss('iconify_mdi_nosuch');

        self::assertTrue($this->store->hasFreshMiss('iconify_mdi_nosuch', self::MISS_TTL));
        self::assertFalse($this->store->hasFreshBody('iconify_mdi_nosuch', self::HIT_TTL));

        $this->age('iconify_mdi_nosuch.miss', self::MISS_TTL + 60);
        self::assertFalse($this->store->hasFreshMiss('iconify_mdi_nosuch', self::MISS_TTL));
    }

    /**
     * The undelivered marker outlives the host marker on purpose. The host marker is about
     * how long a catalog is left alone, and this is about what the user saw.
     */
    public function testAnUndeliveredIconIsRememberedUntilItsTtl(): void
    {
        self::assertFalse($this->store->hadUndeliveredIcon(3600));

        $this->store->markIconUndelivered();
        self::assertTrue($this->store->hadUndeliveredIcon(3600));

        $this->age('undelivered.marker', 7200);
        self::assertFalse($this->store->hadUndeliveredIcon(3600));
    }

    /** It is a marker rather than an entry, so the sweeper leaves it where it leaves the others. */
    public function testTheSweeperLeavesTheUndeliveredMarker(): void
    {
        $this->store->storeBody('iconify_mdi_stale', '<svg/>', 'image/svg+xml');
        $this->age('iconify_mdi_stale.cache', self::HIT_TTL + 60);
        $this->store->markIconUndelivered();

        self::assertSame(1, $this->store->sweepExpired(self::HIT_TTL, self::MISS_TTL));
        self::assertTrue($this->store->hadUndeliveredIcon(3600));
    }

    /**
     * The two host markers contradict each other, so writing one removes the other.
     *
     * The `.down` file also outlives its TTL as the host's last known state, which is how a
     * request knows the probe in flight is most likely confirming an outage.
     */
    public function testAnAnswerAndAnOutageReplaceEachOther(): void
    {
        self::assertFalse($this->store->isHostAnswering('api.iconify.design', 10));
        self::assertFalse($this->store->wasHostDownWhenLastAsked('api.iconify.design'));

        $this->store->markHostDown('api.iconify.design');
        $this->age('host_api.iconify.design.down', 180);
        self::assertFalse($this->store->isHostDown('api.iconify.design', 120));
        self::assertTrue($this->store->wasHostDownWhenLastAsked('api.iconify.design'), 'the expired marker forgot the outage');

        $this->store->markHostAnswered('api.iconify.design');
        self::assertTrue($this->store->isHostAnswering('api.iconify.design', 10));
        self::assertFalse($this->store->wasHostDownWhenLastAsked('api.iconify.design'));
        self::assertFalse($this->store->isHostAnswering('cdn.jsdelivr.net', 10), 'one host answered for another');

        $this->age('host_api.iconify.design.up', 30);
        self::assertFalse($this->store->isHostAnswering('api.iconify.design', 10));

        $this->store->markHostDown('api.iconify.design');
        self::assertFileDoesNotExist($this->dataDir . '/cache/icons/host_api.iconify.design.up');
    }

    /**
     * One request at a time holds a host's probe, and the others learn when it was taken.
     *
     * Two handles in one process refuse each other here, which is the property that makes
     * the lock hold between two FrankenPHP threads of one process.
     */
    public function testAHostProbeIsHeldByOneClaimUntilItIsReleased(): void
    {
        $first = $this->store->claimHostProbe('api.iconify.design');
        self::assertFalse($first->isHeldElsewhere());

        $before = (int) hrtime(true);
        $second = $this->store->claimHostProbe('api.iconify.design');
        self::assertTrue($second->isHeldElsewhere());
        self::assertLessThanOrEqual($before, $second->heldElsewhereSince(), 'the stamp is not the one the holder wrote');
        self::assertGreaterThan($before - 1_000_000_000, $second->heldElsewhereSince());
        self::assertFalse(
            $this->store->claimHostProbe('cdn.jsdelivr.net')->isHeldElsewhere(),
            'a probe on one host held another',
        );

        $first->release();
        $first->release();
        $third = $this->store->claimHostProbe('api.iconify.design');
        self::assertFalse($third->isHeldElsewhere(), 'a released probe stayed held');
        $third->release();
    }

    /**
     * A stamp left by an earlier claim reads as now.
     *
     * The holder stamps just after it locks, so a request in between reads the last
     * holder's stamp. Taken at face value it would end that request's wait at once.
     */
    public function testAStampOlderThanAnyFetchReadsAsNow(): void
    {
        $holder = $this->store->claimHostProbe('api.iconify.design');
        $stale = (int) hrtime(true) - (SettingsRegistry::ICON_PROXY_TIMEOUT_SECONDS + 5) * 1_000_000_000;
        file_put_contents($this->dataDir . '/cache/icons/host_api.iconify.design.probing', (string) $stale);

        $before = (int) hrtime(true);
        $refused = $this->store->claimHostProbe('api.iconify.design');

        self::assertGreaterThanOrEqual($before, $refused->heldElsewhereSince());
        $holder->release();
    }

    private function age(string $file, int $seconds): void
    {
        $path = $this->dataDir . '/cache/icons/' . $file;
        self::assertFileExists($path);
        touch($path, time() - $seconds);
        clearstatcache(true, $path);
    }
}
