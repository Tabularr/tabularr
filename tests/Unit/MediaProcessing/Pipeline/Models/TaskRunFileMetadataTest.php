<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Pipeline\Models;

use App\Core\Exceptions\FileNotFoundException;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/** Pins cached disk facts and independent processing group identities. */
final class TaskRunFileMetadataTest extends TestCase
{
    use CreatesTemporaryDirectories;

    public function testFileSizeIsCachedAfterTheFirstRead(): void
    {
        $path = $this->createTemporaryFile('pipeline-size', 'movie.mkv');
        file_put_contents($path, '1234567');
        $item = new TaskRunFile($path);
        self::assertSame(7, $item->getFileSize());

        file_put_contents($path, 'changed length');
        clearstatcache(true, $path);

        self::assertSame(7, $item->getFileSize());
    }

    public function testModificationTimeIsCachedAfterTheFirstRead(): void
    {
        $path = $this->createTemporaryFile('pipeline-mtime', 'movie.mkv');
        self::assertTrue(touch($path, 1_700_000_123));
        clearstatcache(true, $path);
        $item = new TaskRunFile($path);
        self::assertSame(1_700_000_123, $item->getModifiedTime());

        self::assertTrue(touch($path, 1_700_000_321));
        clearstatcache(true, $path);

        self::assertSame(1_700_000_123, $item->getModifiedTime());
    }

    public function testMissingFileHasNoModificationTime(): void
    {
        $item = new TaskRunFile($this->createTemporaryDirectory('pipeline-missing') . '/missing.mkv');
        $this->expectException(FileNotFoundException::class);

        $item->getModifiedTime();
    }

    /** @return iterable<string, array{string,string}> */
    public static function processingGroups(): iterable
    {
        foreach (['Single', 'Season', 'Title', 'Directory', 'All'] as $group) {
            yield $group => ['set' . $group . 'GroupId', 'get' . $group . 'GroupId'];
        }
    }

    #[DataProvider('processingGroups')]
    public function testGroupIdsRemainIndependentAndCanBeCleared(string $setter, string $getter): void
    {
        $item = new TaskRunFile('/media/movie.mkv');
        self::assertNull($item->{$getter}());
        $item->{$setter}(71);
        self::assertSame(71, $item->{$getter}());
        foreach (self::processingGroups() as [, $otherGetter]) {
            if ($otherGetter !== $getter) {
                self::assertNull($item->{$otherGetter}());
            }
        }

        $item->{$setter}(null);

        self::assertNull($item->{$getter}());
    }
}
