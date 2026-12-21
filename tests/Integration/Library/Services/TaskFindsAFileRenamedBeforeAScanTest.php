<?php

declare(strict_types=1);

namespace Tests\Integration\Library\Services;

use App\Library\Paths\TitlePathResolver;
use App\Library\Services\LiveFileRegistrar;
use Tests\Support\Library\EpisodeLibraryTest;

/**
 * A task handed a file that was renamed or moved after the last library scan asks, as a library scan
 * does, whether a file the library lists is gone and has the same size and bytes, and takes it as that
 * file. The file then keeps its line, its history, and its MediaInfo, and the library holds one live row
 * for it, where it would otherwise hold a second one until the next library scan.
 */
final class TaskFindsAFileRenamedBeforeAScanTest extends EpisodeLibraryTest
{
    public function testAFileRenamedBeforeAnyScanKeepsItsLineWhenATaskFindsIt(): void
    {
        $this->season();
        $this->write($this->season . '/Goedam - S01E01.mkv', 'the bytes of the first episode');
        $this->scan();
        $file = $this->fileId('Goedam - S01E01.mkv');
        $item = $this->item('Goedam - S01E01.mkv');
        self::assertTrue($this->db()->exec("INSERT INTO mediainfo_general_tracks (media_file_id, source_mtime, source_size, format) SELECT id, file_mtime, file_size, 'Matroska' FROM media_files WHERE id = {$file}"));
        $renamed = $this->move('Goedam - S01E01.mkv', 'Goedam - S01E01 - Pilot.mkv');

        $row = $this->registrar()->register($renamed, $this->titlePath($renamed));

        self::assertNotNull($row);
        self::assertSame(1, $this->number('SELECT COUNT(*) FROM media_files WHERE deleted_at IS NULL'), 'The library holds one live row for the file.');
        self::assertSame('renamed', $this->rows("SELECT deleted_reason FROM media_files WHERE id = {$file}")[0]['deleted_reason'] ?? null);
        self::assertSame($item, $this->item('Goedam - S01E01 - Pilot.mkv'), 'The file keeps its line.');
        self::assertSame(1, $this->number('SELECT COUNT(*) FROM mediainfo_general_tracks WHERE media_file_id = ' . $this->fileId('Goedam - S01E01 - Pilot.mkv')), 'The MediaInfo follows the file.');

        $this->scan();

        self::assertSame(1, $this->number('SELECT COUNT(*) FROM media_files WHERE deleted_at IS NULL'), 'The next library scan finds the file where the library has it.');
        self::assertSame($item, $this->item('Goedam - S01E01 - Pilot.mkv'));
    }

    /** A copy whose source is still at its path is another file, so it starts a line of its own. */
    public function testACopyBesideItsSourceIsANewFile(): void
    {
        $this->season();
        $this->write($this->season . '/Goedam - S01E01.mkv', 'the bytes of the first episode');
        $this->scan();
        $file = $this->fileId('Goedam - S01E01.mkv');
        $copy = $this->write($this->season . '/Goedam - S01E01 - Copy.mkv', 'the bytes of the first episode');

        self::assertNotNull($this->registrar()->register($copy, $this->titlePath($copy)));

        self::assertSame(2, $this->number('SELECT COUNT(*) FROM media_files WHERE deleted_at IS NULL'));
        self::assertSame(0, $this->number("SELECT COUNT(*) FROM media_files WHERE id = {$file} AND deleted_at IS NOT NULL"));
    }

    /** A file moved to another folder of its title is found the same way, and its row says it moved. */
    public function testAFileMovedBeforeAnyScanKeepsItsLine(): void
    {
        $this->season();
        $this->write($this->season . '/Goedam - S01E02.mkv', 'the bytes of the second episode');
        $this->scan();
        $file = $this->fileId('Goedam - S01E02.mkv');
        $item = $this->item('Goedam - S01E02.mkv');
        $moved = $this->series . '/Goedam (2020)/Extras/Goedam - S01E02.mkv';
        mkdir(dirname($moved));
        self::assertTrue(rename($this->season . '/Goedam - S01E02.mkv', $moved));
        clearstatcache();

        self::assertNotNull($this->registrar()->register($moved, $this->titlePath($moved)));

        self::assertSame(1, $this->number('SELECT COUNT(*) FROM media_files WHERE deleted_at IS NULL'));
        self::assertSame('moved', $this->rows("SELECT deleted_reason FROM media_files WHERE id = {$file}")[0]['deleted_reason'] ?? null);
        self::assertSame($item, $this->number('SELECT media_item_id FROM media_files WHERE deleted_at IS NULL'));
    }

    private function registrar(): LiveFileRegistrar
    {
        $registrar = $this->container()->get(LiveFileRegistrar::class);
        self::assertInstanceOf(LiveFileRegistrar::class, $registrar);

        return $registrar;
    }

    private function titlePath(string $path): string
    {
        $resolver = $this->container()->get(TitlePathResolver::class);
        self::assertInstanceOf(TitlePathResolver::class, $resolver);

        return $resolver->getTitlePath($path);
    }
}
