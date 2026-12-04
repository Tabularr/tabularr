<?php

declare(strict_types=1);

namespace Tests\Unit\ImageCache;

use App\Config\Config;
use App\Core\Logging\LoggerInterface;
use App\ImageCache\IconCacheStore;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use Tests\Support\ImageCache\CacheClock;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/** Holds cache parsing, expiry boundaries, and filename limits under a fixed clock. */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class IconCacheStoreMutationTest extends TestCase
{
    use CreatesTemporaryDirectories;

    protected function setUp(): void
    {
        require_once __DIR__ . '/../../Support/ImageCache/CacheClock.php';
    }

    /** @return iterable<string, array{string, bool}> */
    public static function corruptEntries(): iterable
    {
        yield 'empty' => ['', false];
        yield 'missing newline' => ['image/png', false];
        yield 'empty with miss' => ['', true];
        yield 'missing newline with miss' => ['broken', true];
    }

    #[DataProvider('corruptEntries')]
    public function testCorruptBodyFallsBackToMissOrUpstream(string $contents, bool $miss): void
    {
        $root = $this->createTemporaryDirectory('icon-corrupt');
        $store = $this->store($root);
        $store->storeBody('key', 'good', 'image/png');
        file_put_contents($root . '/cache/icons/key.cache', $contents);
        if ($miss) {
            $store->storeMiss('key');
        }
        self::assertSame($miss ? true : null, $store->read('key', 60, 30)?->isMiss());
    }

    public function testExpiryIncludesTheBoundaryAndTheSweeperUsesBothTtls(): void
    {
        $root = $this->createTemporaryDirectory('icon-expiry');
        $store = $this->store($root);
        $store->storeBody('hit', "x\ny", 'image/png');
        $store->storeMiss('miss');
        touch($root . '/cache/icons/hit.cache', CacheClock::NOW - 60);
        touch($root . '/cache/icons/miss.miss', CacheClock::NOW - 30);
        clearstatcache();
        self::assertSame("x\ny", $store->read('hit', 60, 30)?->body);
        self::assertTrue($store->read('miss', 60, 30)?->isMiss());
        self::assertSame(0, $store->sweepExpired(60, 30));
        touch($root . '/cache/icons/hit.cache', CacheClock::NOW - 61);
        touch($root . '/cache/icons/miss.miss', CacheClock::NOW - 31);
        clearstatcache();
        self::assertSame(2, $store->sweepExpired(60, 30));
        self::assertNull($store->read('hit', 60, 30));
        self::assertNull($store->read('miss', 60, 30));
    }

    public function testDatabaseFallbackAndLongHostileKeysStayInsideTheCache(): void
    {
        $root = $this->createTemporaryDirectory('icon-keys');
        $config = self::createStub(Config::class);
        $config->method('getDataDir')->willReturn('');
        $config->method('getDbDir')->willReturn($root . '/');
        $store = new IconCacheStore($config, self::createStub(LoggerInterface::class));
        foreach ([str_repeat('a', 100), str_repeat('b', 101), '../../host?query'] as $key) {
            $store->storeBody($key, $key, 'image/png');
            self::assertSame($key, $store->read($key, 60, 30)?->body);
        }
        $paths = iterator_to_array(new \FilesystemIterator($root . '/cache/icons'));
        self::assertCount(3, $paths);
        self::assertFileExists($root . '/cache/icons/' . str_repeat('a', 100) . '.cache');
        self::assertFileExists($root . '/cache/icons/' . str_repeat('b', 60) . '_' . sha1(str_repeat('b', 101)) . '.cache');
    }

    public function testBlockedDirectoryLeavesExistingBytesAndNoEntry(): void
    {
        $root = $this->createTemporaryDirectory('icon-blocked');
        file_put_contents($root . '/cache', 'keep');
        $store = $this->store($root);
        $store->storeBody('key', 'bytes', 'image/png');
        $store->storeMiss('key');
        $store->markHostDown('catalog.invalid');
        $store->markIconUndelivered();
        self::assertSame('keep', file_get_contents($root . '/cache'));
        self::assertNull($store->read('key', 60, 30));
        self::assertFalse($store->isHostDown('catalog.invalid', 30));
        self::assertFalse($store->hadUndeliveredIcon(30));
    }

    private function store(string $root): IconCacheStore
    {
        $config = self::createStub(Config::class);
        $config->method('getDataDir')->willReturn($root);
        return new IconCacheStore($config, self::createStub(LoggerInterface::class));
    }
}
