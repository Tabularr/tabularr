<?php

declare(strict_types=1);

namespace Tests\Unit\ImageCache;

use App\Config\Config;
use App\Core\Logging\LoggerInterface;
use App\ImageCache\ArtworkCacheStore;
use App\ImageCache\CoverImage;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use Tests\Support\ImageCache\ArtworkWriteFaults;
use Tests\Support\Temp\CreatesTemporaryDirectories;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class ArtworkCacheStoreWriteCoverageTest extends TestCase
{
    use CreatesTemporaryDirectories;

    protected function setUp(): void
    {
        require_once __DIR__ . '/../../Support/ImageCache/ArtworkWriteFaults.php';
    }

    protected function tearDown(): void
    {
        ArtworkWriteFaults::$fullDisk = false;
        ArtworkWriteFaults::$partialBytes = null;
        ArtworkWriteFaults::$failRename = false;
        ArtworkWriteFaults::$duringWrite = null;
        ArtworkWriteFaults::$beforeWrite = null;
        ArtworkWriteFaults::$flags = [];
    }

    public function testFullDiskLeavesAnUncachedKeyAvailableForRetry(): void
    {
        $store = $this->store($this->createTemporaryDirectory('artwork-full'));
        ArtworkWriteFaults::$fullDisk = true;
        $store->storeImage('key', new CoverImage('data', 'image/png'));
        $store->storeMiss('key');
        self::assertSame([[LOCK_EX, LOCK_EX], null], [ArtworkWriteFaults::$flags, $store->read('key')]);
    }

    public function testTwoWritersForOneKeyRequestLocksAndLeaveACompleteImage(): void
    {
        $dir = $this->createTemporaryDirectory('artwork-writers');
        $first = $this->store($dir);
        $second = $this->store($dir);
        ArtworkWriteFaults::$beforeWrite = static function () use ($second): void {
            $second->storeImage('key', new CoverImage("second\nbody", 'image/jpeg'));
        };
        $first->storeImage('key', new CoverImage("first\nbody", 'image/png'));
        $image = $second->read('key')?->image;
        self::assertSame([[LOCK_EX, LOCK_EX], 'image/png', "first\nbody"], [ArtworkWriteFaults::$flags, $image?->contentType, $image?->body]);
    }

    public function testFailedImageWritePreservesExistingMiss(): void
    {
        $dir = $this->createTemporaryDirectory('artwork-miss');
        $store = $this->store($dir);
        $store->storeMiss('key');
        ArtworkWriteFaults::$fullDisk = true;
        $store->storeImage('key', new CoverImage('data', 'image/png'));

        self::assertTrue($store->read('key')?->isMiss());
        $entries = glob($dir . '/cache/artwork/*');
        self::assertIsArray($entries);
        self::assertSame(['key.miss'], array_map('basename', $entries));
    }

    public function testShortWritePreservesThePreviousImageAndMiss(): void
    {
        $dir = $this->createTemporaryDirectory('artwork-short');
        $store = $this->store($dir);
        $store->storeImage('key', new CoverImage('previous', 'image/jpeg'));
        $store->storeMiss('key');
        ArtworkWriteFaults::$partialBytes = 11;
        $store->storeImage('key', new CoverImage('replacement', 'image/png'));

        self::assertSame('previous', $store->read('key')?->image?->body);
        $entries = glob($dir . '/cache/artwork/*');
        self::assertIsArray($entries);
        self::assertSame(['key.cache', 'key.miss'], array_map('basename', $entries));
    }

    public function testFailedRenamePreservesThePreviousImageAndMiss(): void
    {
        $dir = $this->createTemporaryDirectory('artwork-rename');
        $store = $this->store($dir);
        $store->storeImage('key', new CoverImage('previous', 'image/jpeg'));
        $store->storeMiss('key');
        ArtworkWriteFaults::$failRename = true;
        $store->storeImage('key', new CoverImage('replacement', 'image/png'));

        self::assertSame('previous', $store->read('key')?->image?->body);
        $entries = glob($dir . '/cache/artwork/*');
        self::assertIsArray($entries);
        self::assertSame(['key.cache', 'key.miss'], array_map('basename', $entries));
    }

    public function testReaderSeesPreviousImageUntilTheWriteIsComplete(): void
    {
        $dir = $this->createTemporaryDirectory('artwork-reader');
        $store = $this->store($dir);
        $store->storeImage('key', new CoverImage('previous', 'image/jpeg'));
        $observed = null;
        ArtworkWriteFaults::$duringWrite = static function () use ($store, &$observed): void {
            $observed = $store->read('key')?->image?->body;
        };
        $store->storeImage('key', new CoverImage('replacement', 'image/png'));

        self::assertSame('previous', $observed);
        self::assertSame('replacement', $store->read('key')?->image?->body);
        $entries = glob($dir . '/cache/artwork/*');
        self::assertIsArray($entries);
        self::assertSame(['key.cache'], array_map('basename', $entries));
    }

    private function store(string $dir): ArtworkCacheStore
    {
        $config = self::createStub(Config::class);
        $config->method('getDataDir')->willReturn($dir);
        return new ArtworkCacheStore($config, self::createStub(LoggerInterface::class));
    }
}
