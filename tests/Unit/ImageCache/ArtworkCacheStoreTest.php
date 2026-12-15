<?php

declare(strict_types=1);

namespace Tests\Unit\ImageCache;

use App\Config\Config;
use App\Config\SettingsRegistry;
use App\Core\Logging\LoggerInterface;
use App\ImageCache\ArtworkCacheStore;
use App\ImageCache\CoverImage;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The store's whole reason to exist is the third answer: "we already asked and there
 * is none". A null entry (never asked) and a miss entry (asked, nothing there) drive
 * different behavior, and collapsing them is what made every page load repeat a
 * 25-request upstream walk per artwork-less title.
 */
final class ArtworkCacheStoreTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $dataDir;
    private Config&Stub $config;
    private ArtworkCacheStore $store;

    protected function setUp(): void
    {
        $this->dataDir = $this->createTemporaryDirectory('artstore');

        $this->config = self::createStub(Config::class);
        $this->config->method('getDataDir')->willReturn($this->dataDir);
        $this->config->method('getDbDir')->willReturn($this->dataDir);

        $this->store = new ArtworkCacheStore($this->config, self::createStub(LoggerInterface::class));
    }

    /**
     * Two trims that run at once, such as the Clean Up Tabularr Data sweep and a web worker's write, list the
     * same images. The images one deletes count as gone for the other, so together they keep what
     * one trim alone keeps, the images looked at last.
     */
    public function testTwoTrimsAtOnceDeleteNoMoreThanOne(): void
    {
        $writer = new ArtworkCacheStore($this->config, self::createStub(LoggerInterface::class));
        foreach (range(1, 20) as $index) {
            $key = sprintf('image_%02d', $index);
            $writer->storeImage($key, new CoverImage(str_repeat('x', 1000), 'image/png'));
            touch($this->pathFor($key, 'cache'), time() - 86_400, time() - (100 - $index) * 60);
        }
        clearstatcache();
        $size = (int) filesize($this->pathFor('image_01', 'cache'));
        $limit = 15 * $size;

        $other = new ArtworkCacheStore($this->config, self::createStub(LoggerInterface::class));
        $first = new ArtworkCacheStore($this->config, self::createStub(LoggerInterface::class), null, static function () use ($other, $limit): void {
            $other->enforceLimit($limit);
        });
        $first->enforceLimit($limit);
        clearstatcache();

        $kept = array_values(array_filter(range(1, 20), fn(int $index): bool => is_file($this->pathFor(sprintf('image_%02d', $index), 'cache'))));
        self::assertSame(range(8, 20), $kept, 'One trim alone keeps the 13 images looked at last, at most 90 percent of the limit.');
    }

    /** Empty-path guard removals cannot turn disabled caching into a rooted path. */
    public function testPathsStayEmptyWhenLocalEmptyGuardsAreRemoved(): void
    {
        $source = file_get_contents(__DIR__ . '/../../../src/ImageCache/ArtworkCacheStore.php');
        self::assertIsString($source);
        $class = 'ArtworkCacheStoreWithoutEmptyGuards' . bin2hex(random_bytes(4));
        $source = str_replace(
            ['final class ArtworkCacheStore', "        if (\$baseDir === '') {\n            return '';\n        }\n", "\$dir === '' ? '' : "],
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
        self::assertNull($this->store->read('never_asked'));
    }

    public function testAStoredImageComesBackByteForByte(): void
    {
        // Binary with embedded newlines: the format puts the content-type on the first
        // line, so a body containing "\n" must not be mistaken for a header boundary.
        $body = "\x89PNG\r\n\x1a\n" . "row1\nrow2";
        $this->store->storeImage('k1', new CoverImage($body, 'image/png'));

        $entry = $this->store->read('k1');

        self::assertNotNull($entry);
        self::assertFalse($entry->isMiss());
        self::assertSame($body, $entry->image->body);
        self::assertSame('image/png', $entry->image->contentType);
    }

    public function testAStoredMissReadsBackAsAMissNotAsNothing(): void
    {
        $this->store->storeMiss('k2');

        $entry = $this->store->read('k2');

        self::assertNotNull($entry, 'A recorded miss must not read as "never asked".');
        self::assertTrue($entry->isMiss());
        self::assertNull($entry->image);
    }

    public function testAnExpiredImageEntryReadsAsNothing(): void
    {
        $this->store->storeImage('k3', new CoverImage('DATA', 'image/jpeg'));
        $this->touchEntry('k3', 'cache', SettingsRegistry::MEDIA_ARTWORK_ASK_AGAIN_SECONDS + 100);

        self::assertNull($this->store->read('k3'));
    }

    public function testAnExpiredMissReadsAsNothingSoUpstreamIsAskedAgain(): void
    {
        $this->store->storeMiss('k4');
        $this->touchEntry('k4', 'miss', SettingsRegistry::MEDIA_ARTWORK_MISS_CACHE_TTL_SECONDS + 100);

        self::assertNull($this->store->read('k4'));
    }

    /** The two TTLs are independent. A miss expires long before an image would. */
    public function testAMissExpiresWhileAnImageOfTheSameAgeWouldStillBeFresh(): void
    {
        $age = SettingsRegistry::MEDIA_ARTWORK_MISS_CACHE_TTL_SECONDS + 100;
        self::assertLessThan(SettingsRegistry::MEDIA_ARTWORK_ASK_AGAIN_SECONDS, $age);

        $this->store->storeImage('fresh', new CoverImage('DATA', 'image/jpeg'));
        $this->touchEntry('fresh', 'cache', $age);
        $this->store->storeMiss('stale');
        $this->touchEntry('stale', 'miss', $age);

        self::assertNotNull($this->store->read('fresh'));
        self::assertNull($this->store->read('stale'));
    }

    /**
     * The artwork appeared upstream, so the earlier miss is now wrong. read() would
     * prefer the image anyway, but leaving the marker behind means a stale file
     * loiters in the cache directory until its TTL sweeps it.
     */
    public function testStoringAnImageClearsAMissRecordedForTheSameKey(): void
    {
        $this->store->storeMiss('k5');
        self::assertFileExists($this->pathFor('k5', 'miss'));

        $this->store->storeImage('k5', new CoverImage('DATA', 'image/jpeg'));

        self::assertFileDoesNotExist($this->pathFor('k5', 'miss'));
        self::assertFalse($this->store->read('k5')?->isMiss());
    }

    /** Hits and misses live in separate files, so one never shadows the other's TTL. */
    public function testAnImageIsPreferredOverAMissRecordedForTheSameKey(): void
    {
        $this->store->storeImage('k6', new CoverImage('DATA', 'image/jpeg'));
        // Written directly: storeMiss() is the only other writer and storeImage() clears it.
        file_put_contents($this->pathFor('k6', 'miss'), '');

        self::assertFalse($this->store->read('k6')?->isMiss());
    }

    /**
     * A key is a filename. It must not escape the cache directory, and it must not exceed the
     * filesystem's name limit.
     */
    public function testAHostileKeyCannotEscapeTheCacheDirectory(): void
    {
        $this->store->storeImage('../../etc/passwd', new CoverImage('DATA', 'image/jpeg'));

        self::assertFileDoesNotExist($this->dataDir . '/etc/passwd');
        self::assertNotNull($this->store->read('../../etc/passwd'));
    }

    public function testAnOverlongKeyStillRoundTrips(): void
    {
        $long = str_repeat('cover_', 60);
        $other = $long . 'different';

        $this->store->storeImage($long, new CoverImage('FIRST', 'image/jpeg'));
        $this->store->storeImage($other, new CoverImage('SECOND', 'image/jpeg'));

        self::assertSame('FIRST', $this->store->read($long)?->image?->body);
        self::assertSame('SECOND', $this->store->read($other)?->image?->body, 'Truncation must not collide.');
    }

    /** No writable data location to caching is off, not an error. */
    public function testAStoreWithNoDataDirectoryDegradesToNoCaching(): void
    {
        $config = self::createStub(Config::class);
        $config->method('getDataDir')->willReturn('');
        $config->method('getDbDir')->willReturn('');
        $store = new ArtworkCacheStore($config, self::createStub(LoggerInterface::class));

        $store->storeMiss('k7');
        $store->storeImage('k7', new CoverImage('DATA', 'image/jpeg'));

        self::assertNull($store->read('k7'));
    }

    /**
     * A clock that jumped ahead leaves files dated in the future. Such a file is never served as
     * fresh and never outlives its lifetime, whatever the clock says now.
     */
    public function testAnImageDatedInTheFutureIsNeitherServedNorKept(): void
    {
        $this->store->storeImage('future', new CoverImage('DATA', 'image/jpeg'));
        $this->store->storeImage('provider_9_poster', new CoverImage('DATA', 'image/jpeg'));
        self::assertTrue(touch($this->pathFor('future', 'cache'), time() + 31_536_000));
        self::assertTrue(touch($this->pathFor('provider_9_poster', 'cache'), time() + 31_536_000));
        clearstatcache();

        self::assertNull($this->store->read('future'));
        self::assertNull($this->store->versionOf('provider_9_poster'));
        self::assertSame(1, $this->store->deleteKeysOlderThan('provider_', 86_400));
        $this->store->sweepExpired();
        clearstatcache();
        self::assertFileDoesNotExist($this->pathFor('future', 'cache'));
    }

    /** A Get Latest mark dated in the future would have every image of its title asked about at each look until then. */
    public function testAMarkDatedInTheFutureIsMadeAgainNow(): void
    {
        $this->store->markDue(['v3_1']);
        self::assertTrue(touch($this->pathFor('v3_1', 'due'), time() + 31_536_000));
        clearstatcache();

        $this->store->read('v3_1_poster', null, 'v3_1');
        clearstatcache();

        self::assertLessThanOrEqual(time(), (int) filemtime($this->pathFor('v3_1', 'due')));
    }

    /** A write a kill interrupted leaves its temporary file, which a sweep deletes once it is old. */
    public function testATemporaryFileOfAnInterruptedWriteIsSwept(): void
    {
        $this->store->storeMiss('anchor');
        $old = $this->pathFor('k1', 'cache') . '.0123456789abcdef.tmp';
        $young = $this->pathFor('k2', 'cache') . '.fedcba9876543210.tmp';
        file_put_contents($old, 'partial');
        file_put_contents($young, 'partial');
        self::assertTrue(touch($old, time() - 7_200));
        clearstatcache();

        $this->store->sweepExpired();
        clearstatcache();

        self::assertFileDoesNotExist($old);
        self::assertFileExists($young, 'A write under way keeps its file.');
    }

    /** A miss names what was asked, so a title matched to another item is asked again at once. */
    public function testAMissOfAnotherOriginIsNoAnswer(): void
    {
        $this->store->storeMiss('k8', 'a1b2');

        self::assertTrue($this->store->read('k8', static fn(): string => 'a1b2')?->isMiss());
        self::assertNull($this->store->read('k8', static fn(): string => 'c3d4'));
        self::assertTrue($this->store->read('k8')?->isMiss(), 'A caller with no origin takes any miss.');
        self::assertStringStartsWith('n', (string) $this->store->versionOf('k8', '', static fn(): string => 'a1b2'));
        self::assertNull($this->store->versionOf('k8', '', static fn(): string => 'c3d4'));
    }

    /** A miss past its time, and one never recorded, say nothing, also for a title nobody marked. */
    public function testAMissPastItsTimeIsNoMiss(): void
    {
        $this->store->storeMiss('k10', 'a1b2');
        $path = $this->pathFor('k10', 'miss');
        self::assertTrue($this->store->holdsMiss('k10', 'v3_10', 'a1b2'));

        self::assertTrue(touch($path, time() - SettingsRegistry::MEDIA_ARTWORK_MISS_CACHE_TTL_SECONDS - 10));
        clearstatcache();

        self::assertFalse($this->store->holdsMiss('k10', 'v3_10', 'a1b2'));
        self::assertNull($this->store->versionOf('k10', 'v3_10', static fn(): string => 'a1b2'));
        self::assertNull($this->store->versionOf('never'));
    }

    /** An image's address changes once the title is matched to another item, and its own date alone asks again. */
    public function testTheVersionFollowsTheOrigin(): void
    {
        $this->store->storeImage('k9', new CoverImage('DATA', 'image/jpeg'), 'aaaa.1111');
        self::assertTrue(touch($this->pathFor('k9', 'cache'), time() - 60));
        clearstatcache();

        self::assertSame((string) (time() - 60), $this->store->versionOf('k9', '', static fn(): string => 'aaaa.1111'));
        self::assertSame('', $this->store->versionOf('k9', '', static fn(): string => 'aaaa.2222'));
        self::assertNull($this->store->versionOf('k9', '', static fn(): string => 'bbbb.1111'));
    }

    private function pathFor(string $key, string $extension): string
    {
        $safe = preg_replace('/[^A-Za-z0-9._-]/', '_', $key) ?? '';
        if (strlen($safe) > 100) {
            $safe = substr($safe, 0, 60) . '_' . sha1($key);
        }

        return $this->dataDir . '/cache/artwork/' . $safe . '.' . $extension;
    }

    private function touchEntry(string $key, string $extension, int $ageSeconds): void
    {
        touch($this->pathFor($key, $extension), time() - $ageSeconds);
    }
}
