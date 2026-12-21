<?php

declare(strict_types=1);

namespace Tests\Integration\Library\Scanner;

use Tests\Support\Library\EpisodeLibraryTest;

/**
 * A library scan that finds a new file of an episode whose live file was deleted from the disk before
 * the scan gives the new file that file's line, as an upgrade by Sonarr under a new name is, while the
 * count of live files of each line still says the old file is live: the scan found the old file gone
 * before it wrote the new one. A second copy of the episode that the same scan finds, while the first
 * copy stays, starts a line of its own, and so does a copy of an episode whose files all stay.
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
}
