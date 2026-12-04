<?php

declare(strict_types=1);

namespace Tests\Unit\MediaServer\Sync;

use App\MediaServer\Support\MediaServerSyncStats;
use App\MediaServer\Sync\MediaServerScanFill;
use PHPUnit\Framework\TestCase;

/**
 * A first fill reads as read only when the connection's pass read a server library over one of
 * the library's folders, and every case the scan cannot judge reads as read, so it closes as
 * before.
 */
final class MediaServerScanFillTest extends TestCase
{
    /**
     * @param array<string, list<string>>|null $readFolders
     * @param array<int, array<int, true>> $filledBefore
     */
    private static function fill(?array $readFolders, array $filledBefore = []): MediaServerScanFill
    {
        return new MediaServerScanFill(
            $filledBefore,
            served: [5 => ['key' => 'jf', 'type' => 'jellyfin', 'libraries' => [1 => 'TV', 2 => 'Anime']]],
            libraryRoots: [1 => ['/media/tv'], 2 => ['/media/anime']],
            readFolders: $readFolders,
        );
    }

    public function testAFirstFillWhosePassReadNoLibraryOverItsFoldersReadNothing(): void
    {
        $fill = self::fill(['jf' => ['/media/tv/Show A', '/elsewhere/anime']]);

        self::assertFalse($fill->readNothingOf(1, 5), 'a title folder inside the library counts as a read');
        self::assertTrue($fill->readNothingOf(2, 5), 'a folder elsewhere reads nothing of the library');
    }

    public function testAServerLibraryAboveTheLibraryCountsAsARead(): void
    {
        self::assertFalse(self::fill(['jf' => ['/media']])->readNothingOf(2, 5));
        self::assertFalse(self::fill(['jf' => [MediaServerSyncStats::EVERY_FOLDER]])->readNothingOf(2, 5));
    }

    public function testEveryCaseTheScanCannotJudgeReadsAsRead(): void
    {
        self::assertFalse(self::fill(null)->readNothingOf(2, 5), 'before the reads');
        self::assertFalse(self::fill([])->readNothingOf(2, 5), 'a connection whose pass this process did not see');
        self::assertFalse(self::fill(['jf' => []], [5 => [2 => true]])->readNothingOf(2, 5), 'a library filled before');
        self::assertFalse(self::fill(['jf' => []])->readNothingOf(3, 5), 'a library whose paths are not known');
        self::assertFalse(self::fill(['jf' => []])->readNothingOf(2, 9), 'a connection that serves nothing');
        self::assertTrue(self::fill(['jf' => []])->readNothingOf(2, 5), 'a pass that read no library at all');
    }
}
