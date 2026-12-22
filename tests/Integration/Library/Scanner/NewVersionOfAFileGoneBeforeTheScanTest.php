<?php

declare(strict_types=1);

namespace Tests\Integration\Library\Scanner;

use App\Core\Utils\RowCast;
use App\Library\Identity\FilePlace;
use App\Library\Identity\MediaIdentityRepository;
use App\Library\Identity\PathsGoneFromTheDisk;
use Tests\Support\Library\EpisodeLibraryTest;

/**
 * A library scan that finds a new file of an episode whose live file was deleted from the disk before
 * the scan gives the new file that file's line, as an upgrade by Sonarr under a new name is, while the
 * count of live files of each line still says the old file is live: the scan found the old file gone
 * before it wrote the new one. A second copy of the episode that the same scan finds, while the first
 * copy stays, starts a line of its own, and so does a copy of an episode whose files all stay. The
 * record of the gone files lasts for the scan's walk alone, so a task after the scan asks the disk.
 */
final class NewVersionOfAFileGoneBeforeTheScanTest extends EpisodeLibraryTest
{
    public function testTheNewVersionContinuesTheLineOfTheFileDeletedBeforeTheScan(): void
    {
        $season = $this->season();
        $old = $this->write($season . '/Goedam - S01E01 - 720p.mkv', str_repeat('a', 4000));
        $this->write($season . '/Goedam - S01E02 - A.mkv', str_repeat('b', 4100));
        $this->scan();
        $line = $this->item('Goedam - S01E01 - 720p.mkv');
        $otherLine = $this->item('Goedam - S01E02 - A.mkv');

        self::assertTrue(unlink($old));
        $this->write($season . '/Goedam - S01E01 - 1080p.mkv', str_repeat('c', 5000));
        $this->write($season . '/Goedam - S01E02 - B.mkv', str_repeat('d', 5100));
        $this->scan();

        self::assertSame($line, $this->item('Goedam - S01E01 - 1080p.mkv'), 'The new version continues the line of the file deleted before the scan.');
        self::assertSame($otherLine, $this->item('Goedam - S01E02 - A.mkv'), 'The copy that stays keeps its line.');
        self::assertNotSame($otherLine, $this->item('Goedam - S01E02 - B.mkv'), 'A second copy beside a file that stays starts a line of its own.');
        self::assertSame(0, $this->number("SELECT COUNT(*) FROM media_files WHERE deleted_at IS NULL AND filename = 'Goedam - S01E01 - 720p.mkv'"), 'The file deleted before the scan is marked gone.');
    }

    public function testTheScanKeepsItsRecordOfGoneFilesForItsWalkAlone(): void
    {
        $this->write($this->season() . '/Goedam - S01E01 - 720p.mkv', str_repeat('a', 4000));
        $gone = $this->container()->get(PathsGoneFromTheDisk::class);
        self::assertInstanceOf(PathsGoneFromTheDisk::class, $gone);
        $before = $gone->generation();

        $this->scan();

        self::assertSame($before + 2, $gone->generation(), 'The scan began one record for its walk and ended it.');
        self::assertFalse($gone->isKept(), 'No record is kept after the scan.');
    }

    public function testATaskAfterTheScanGivesANewFileTheLineOfAFileGoneFromTheDisk(): void
    {
        $old = $this->write($this->season() . '/Goedam - S01E01 - 720p.mkv', str_repeat('a', 4000));
        $this->scan();
        $line = $this->item('Goedam - S01E01 - 720p.mkv');
        $title = $this->number('SELECT media_title_id FROM media_items WHERE id = ' . $line);
        $entries = array_map(static fn(array $row): int => RowCast::int($row['media_entry_id'] ?? null), $this->rows('SELECT media_entry_id FROM media_entry_items WHERE media_item_id = ' . $line . ' ORDER BY position'));
        if ($entries === []) {
            self::fail('The file has an episode.');
        }
        self::assertTrue(unlink($old));
        clearstatcache();

        $identity = $this->container()->get(MediaIdentityRepository::class);
        self::assertInstanceOf(MediaIdentityRepository::class, $identity);
        $given = $identity->lineOf(FilePlace::entries($title, $entries), '2026-12-21 10:00:00');

        self::assertTrue($given->isSuccess(), $given->getMessage());
        self::assertSame($line, $given->getValue(), 'Outside a scan the disk says the old file is gone, so the new file continues its line.');
    }
}
