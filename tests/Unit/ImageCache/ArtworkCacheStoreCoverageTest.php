<?php

declare(strict_types=1);

namespace Tests\Unit\ImageCache;

use App\Config\Config;
use App\Config\SettingsRegistry;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\PathNormalizer;
use App\ImageCache\ArtworkCacheStore;
use App\ImageCache\CoverImage;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

final class ArtworkCacheStoreCoverageTest extends TestCase
{
    use CreatesTemporaryDirectories;

    /** @return iterable<string, array{string, bool}> */
    public static function corruptEntries(): iterable
    {
        yield 'zero bytes' => ['', false];
        yield 'header only' => ["image/png\n", false];
        yield 'header only with miss' => ["image/png\n", true];
        yield 'missing separator' => ['corrupt bytes', false];
        yield 'zero bytes with miss' => ['', true];
        yield 'missing separator with miss' => ['corrupt bytes', true];
    }

    #[DataProvider('corruptEntries')]
    public function testCorruptCacheFallsBackToFreshMissOrUpstream(string $contents, bool $hasMiss): void
    {
        $dir = $this->createTemporaryDirectory('artwork-corrupt');
        $store = $this->store($dir);
        mkdir($dir . '/cache/artwork', 0775, true);
        file_put_contents($dir . '/cache/artwork/key.cache', $contents);
        if ($hasMiss) {
            $store->storeMiss('key');
        }
        self::assertSame($hasMiss ? true : null, $store->read('key')?->isMiss());
    }

    public function testBlockedCacheDirectoryStopsBothKindsOfWrites(): void
    {
        $dir = $this->createTemporaryDirectory('artwork-blocked');
        file_put_contents($dir . '/cache', 'blocker');
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::exactly(2))->method('debug')->with('Cannot create artwork cache dir: ' . PathNormalizer::forDisplay($dir . '/cache/artwork'), 'ArtworkCacheStore');
        $store = $this->store($dir, $logger);
        $store->storeImage('key', new CoverImage('data', 'image/png'));
        $store->storeMiss('key');
        self::assertSame(['blocker', null], [file_get_contents($dir . '/cache'), $store->read('key')]);
    }

    public function testDatabaseDirectoryFallbackStoresAndSweepsTheSameLocation(): void
    {
        $dir = $this->createTemporaryDirectory('artwork-sweep');
        $config = self::createStub(Config::class);
        $config->method('getDataDir')->willReturn('');
        $config->method('getDbDir')->willReturn($dir . '/');
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('debug')->with('Swept 2 expired artwork cache file(s).', 'ArtworkCacheStore');
        $store = new ArtworkCacheStore($config, $logger);
        $store->storeImage('stale', new CoverImage('old', 'image/png'));
        $store->storeMiss('stale');
        $store->storeImage('fresh', new CoverImage('new', 'image/png'));
        $store->storeMiss('fresh');
        $base = $dir . '/cache/artwork/';
        touch($base . 'stale.cache', time() - SettingsRegistry::MEDIA_ARTWORK_KEEP_SECONDS - 10);
        touch($base . 'stale.miss', time() - SettingsRegistry::MEDIA_ARTWORK_MISS_CACHE_TTL_SECONDS - 10);
        file_put_contents($base . 'foreign.txt', 'keep');
        touch($base . 'foreign.txt', 1);
        mkdir($base . 'directory.cache');
        clearstatcache();
        self::assertSame([2, null, 'new', true, 'keep', true, 0], [$store->sweepExpired(), $store->read('stale'), $store->read('fresh')?->image?->body, file_exists($base . 'fresh.miss'), file_get_contents($base . 'foreign.txt'), is_dir($base . 'directory.cache'), $store->sweepExpired()]);
    }

    public function testAbsentDirectoryHasNothingToSweep(): void
    {
        $store = $this->store($this->createTemporaryDirectory('artwork-absent'));
        self::assertSame(0, $store->sweepExpired());
    }

    private function store(string $dir, ?LoggerInterface $logger = null): ArtworkCacheStore
    {
        $config = self::createStub(Config::class);
        $config->method('getDataDir')->willReturn($dir);
        return new ArtworkCacheStore($config, $logger ?? self::createStub(LoggerInterface::class));
    }
}
