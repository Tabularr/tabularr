<?php

declare(strict_types=1);

namespace Tests\Integration\Library\Scanner;

use App\Library\Scanner\FileSearch;
use Tests\Support\Library\EpisodeLibraryTest;

use function DI\autowire;
use function DI\get;

/**
 * A live file that a library scan's walk does not list is not gone when it is still on the disk, as a
 * file that a move put outside every library is, so a new file of its episode that the same scan
 * finds starts a line of its own rather than continuing the line of a file that stays. A file beneath a
 * folder the walk could not open is kept live by the scan without asking the disk, which answers that
 * such a file does not exist, so its line is not given away either.
 */
final class ScanKeepsTheLineOfAFileItDidNotWalkTest extends EpisodeLibraryTest
{
    protected function tearDown(): void
    {
        UnopenedFolderSearch::$unopened = '';
        parent::tearDown();
    }

    /** @return array<string, object> */
    protected function definitions(): array
    {
        return [
            FileSearch::class => autowire(UnopenedFolderSearch::class)
                ->constructorParameter('walkRecord', get(\App\Library\Scanner\ScanWalkRecord::class))
                ->constructorParameter('clock', get(\App\Core\Utils\MonotonicClock::class))
                ->constructorParameter('silenceCheck', get(\App\Library\Scanner\WalkSilenceCheck::class)),
        ];
    }

    public function testANewCopyBesideAFileInAFolderTheWalkCouldNotOpenStartsALineOfItsOwn(): void
    {
        $season = $this->season();
        $old = $this->write($season . '/Goedam - S01E01 - 720p.mkv', str_repeat('a', 4000));
        $this->scan();
        $line = $this->item('Goedam - S01E01 - 720p.mkv');
        // A folder the walk cannot open answers that its files do not exist, as a folder without the
        // permission to read it does on Linux, so the file is taken away and the walk is told it could
        // not open the folder.
        self::assertTrue(unlink($old));
        clearstatcache();
        UnopenedFolderSearch::$unopened = $season;

        $this->write($this->series . '/Goedam (2020)/Goedam - S01E01 - 1080p.mkv', str_repeat('c', 5000));
        $this->scan();

        self::assertSame($line, $this->item('Goedam - S01E01 - 720p.mkv'), 'The file beneath the folder the walk could not open stays live on its line.');
        self::assertNotSame($line, $this->item('Goedam - S01E01 - 1080p.mkv'), 'The new copy starts a line of its own.');
    }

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

/** A walk that cannot open one folder: it lists none of its files and names it among the folders it could not open. */
class UnopenedFolderSearch extends FileSearch
{
    public static string $unopened = '';

    /** @return list<string> */
    #[\Override]
    public function getFiles(): array
    {
        return self::$unopened === '' ? parent::getFiles() : array_values(array_filter(parent::getFiles(), static fn(string $path): bool => !str_starts_with($path, self::$unopened . '/')));
    }

    /** @return list<string> */
    #[\Override]
    public function getUnreadableDirectories(): array
    {
        return self::$unopened === '' ? parent::getUnreadableDirectories() : [...parent::getUnreadableDirectories(), self::$unopened];
    }
}
