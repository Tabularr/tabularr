<?php

declare(strict_types=1);

namespace Tests\Integration\Library\Scanner;

use Tests\Support\Library\EpisodeLibraryTest;

/**
 * A live file that a library scan's walk does not list is not gone when it is still on the disk, as a
 * file that a move put outside every library is, so a new file of its episode that the same scan
 * finds starts a line of its own rather than continuing the line of a file that stays.
 */
final class ScanKeepsTheLineOfAFileItDidNotWalkTest extends EpisodeLibraryTest
{
    public function testANewCopyBesideAFileOutsideTheLibrariesStartsALineOfItsOwn(): void
    {
        $season = $this->season();
        $this->write($season . '/Goedam - S01E01 - 720p.mkv', str_repeat('a', 4000));
        $this->scan();
        $line = $this->item('Goedam - S01E01 - 720p.mkv');
        $outside = $this->root . '/Elsewhere/Goedam (2020)/Season 01';
        mkdir($outside, 0777, true);
        self::assertTrue(rename($season . '/Goedam - S01E01 - 720p.mkv', $outside . '/Goedam - S01E01 - 720p.mkv'));
        clearstatcache();
        $this->db()->exec("UPDATE media_files SET file_path = '" . $outside . "/Goedam - S01E01 - 720p.mkv' WHERE id = " . $this->fileId('Goedam - S01E01 - 720p.mkv'));

        $this->write($season . '/Goedam - S01E01 - 1080p.mkv', str_repeat('c', 5000));
        $this->scan();

        self::assertSame($line, $this->item('Goedam - S01E01 - 720p.mkv'), 'The file outside the libraries stays live on its line.');
        self::assertNotSame($line, $this->item('Goedam - S01E01 - 1080p.mkv'), 'The new copy starts a line of its own.');
        self::assertSame(0, $this->number('SELECT COUNT(*) FROM (SELECT media_item_id FROM media_files WHERE deleted_at IS NULL AND media_item_id IS NOT NULL GROUP BY media_item_id HAVING COUNT(*) > 1)'), 'No line holds two live files.');
    }
}
