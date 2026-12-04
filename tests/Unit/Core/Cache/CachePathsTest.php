<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Cache;

use App\Core\Cache\CachePaths;
use PHPUnit\Framework\TestCase;

/** Pins cache path construction independently of the stores that use it. */
final class CachePathsTest extends TestCase
{
    public function testEmptyDirectoriesDisableEveryPath(): void
    {
        self::assertSame('', CachePaths::directory('', '', 'artwork'));
        self::assertSame('', CachePaths::directory('/\\', '/\\', 'icons'));
        self::assertSame('', CachePaths::file('', 'key.cache'));
        self::assertSame('', CachePaths::file('', '*.cache'));
        self::assertSame('', CachePaths::temporaryFile('', '01234567'));
    }

    public function testDataDirectoryTakesPriorityOverTheDatabaseFallback(): void
    {
        self::assertSame('data/cache/artwork', CachePaths::directory('data/\\', 'database', 'artwork'));
        self::assertSame('database/cache/icons', CachePaths::directory('', 'database/\\', 'icons'));
        self::assertSame('data/cache/artwork/key.cache', CachePaths::file('data/cache/artwork', 'key.cache'));
        self::assertSame('data/key.cache.0123.tmp', CachePaths::temporaryFile('data/key.cache', '0123'));
    }

    public function testFileNamesCannotIntroduceAnotherDirectory(): void
    {
        self::assertSame('', CachePaths::file('data/cache', '../outside.cache'));
        self::assertSame('', CachePaths::file('data/cache', '..\\outside.cache'));
        self::assertSame('', CachePaths::file('data/cache', ''));
    }
}
