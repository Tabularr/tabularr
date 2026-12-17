<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Files;

use App\Core\Files\FolderTimes;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * A folder renamed whole keeps its modified time, and Plex's library scan reads the subtitle files
 * beside the videos again only in a folder whose time changed, so the folder and every folder inside
 * it take the time of now, and no file changes.
 */
final class FolderTimesTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $root;

    protected function setUp(): void
    {
        $this->root = $this->createTemporaryDirectory('folder-times');
        mkdir($this->root . '/Show (2020)/Season 01/Subs', 0777, true);
        file_put_contents($this->root . '/Show (2020)/Season 01/Show (2020) - S01E01.mkv', 'video');
        file_put_contents($this->root . '/Show (2020)/Season 01/Show (2020) - S01E01.en.srt', 'subtitle');
        foreach (['/Show (2020)', '/Show (2020)/Season 01', '/Show (2020)/Season 01/Subs', '/Show (2020)/Season 01/Show (2020) - S01E01.mkv', '/Show (2020)/Season 01/Show (2020) - S01E01.en.srt'] as $path) {
            touch($this->root . $path, 1_000_000_000);
        }
        clearstatcache();
    }

    public function testTheFolderAndEveryFolderInsideItTakeTheTimeOfNowAndNoFileChanges(): void
    {
        $before = time();
        $set = (new FolderTimes())->setToNow($this->root . '/Show (2020)');

        self::assertTrue($set->isSuccess(), $set->getMessage());
        self::assertSame(3, $set->getValue());
        clearstatcache();
        foreach (['/Show (2020)', '/Show (2020)/Season 01', '/Show (2020)/Season 01/Subs'] as $folder) {
            self::assertGreaterThanOrEqual($before, filemtime($this->root . $folder), $folder);
        }
        self::assertSame(1_000_000_000, filemtime($this->root . '/Show (2020)/Season 01/Show (2020) - S01E01.mkv'));
        self::assertSame(1_000_000_000, filemtime($this->root . '/Show (2020)/Season 01/Show (2020) - S01E01.en.srt'));
    }

    public function testAFolderThatIsNotThereIsAFailureAndNothingIsMade(): void
    {
        $set = (new FolderTimes())->setToNow($this->root . '/Gone (2021)');

        self::assertTrue($set->isFileNotFoundFailure());
        self::assertDirectoryDoesNotExist($this->root . '/Gone (2021)');
    }
}
