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
use Tests\Support\ImageCache\ArtworkWriteFaults;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/** Incomplete icon writes preserve complete entries and remove temporary files. */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class IconCacheStoreWriteTest extends TestCase
{
    use CreatesTemporaryDirectories;

    /** @return iterable<string, array{int|null}> */
    public static function incompleteWrites(): iterable
    {
        yield 'failed write' => [null];
        yield 'zero bytes' => [0];
        yield 'short header' => [4];
        yield 'short body' => [11];
        yield 'one byte short' => [20];
    }

    #[DataProvider('incompleteWrites')]
    public function testIncompleteWritePreservesThePreviousIconAndMiss(?int $bytes): void
    {
        require_once __DIR__ . '/../../Support/ImageCache/ArtworkWriteFaults.php';
        $root = $this->createTemporaryDirectory('icon-write');
        $config = self::createStub(Config::class);
        $config->method('getDataDir')->willReturn($root);
        $store = new IconCacheStore($config, self::createStub(LoggerInterface::class));
        $store->storeBody('key', 'previous', 'image/png');
        $store->storeMiss('key');
        ArtworkWriteFaults::$fullDisk = $bytes === null;
        ArtworkWriteFaults::$partialBytes = $bytes;
        try {
            $store->storeBody('key', 'replacement', 'image/png');
            self::assertSame('previous', $store->read('key', 60, 30)?->body);
            self::assertSame(['key.cache', 'key.miss'], array_map('basename', glob($root . '/cache/icons/*') ?: []));
        } finally {
            ArtworkWriteFaults::$fullDisk = false;
            ArtworkWriteFaults::$partialBytes = null;
        }
    }
}
