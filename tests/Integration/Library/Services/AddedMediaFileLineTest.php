<?php

declare(strict_types=1);

namespace Tests\Integration\Library\Services;

use App\Config\Model\LibraryPath;
use App\Config\Registry\LibraryRegistry;
use App\Core\Utils\RowCast;
use App\Library\Identity\MediaItemKind;
use App\Library\Services\LiveFileRegistrar;
use App\Library\Services\ProcessedFileLineageService;
use App\MediaInfo\Services\MediaInfoService;
use Tests\Support\Config\FixedLibraryRegistry;
use Tests\Support\Web\ControllerDatabaseTest;

/**
 * A video or audio file a task adds beside its source, as the audio track Extract Audio writes beside
 * its video, is a physical file of its own, so it starts a line of its own that holds what the source's line
 * holds, and the source's History keeps listing the source's versions alone. A file a task writes
 * at the path of a live file continues that file's line. See docs/MEDIA_IDENTITY.md "A line per
 * file".
 */
final class AddedMediaFileLineTest extends ControllerDatabaseTest
{
    #[\Override]
    protected function definitionOverrides(): array
    {
        return [
            LibraryRegistry::class  => FixedLibraryRegistry::withPaths([
                new LibraryPath($this->root . '/Shows', 'series', 3, null, false),
                new LibraryPath($this->root . '/Movies', 'movie', 2, null, false),
            ]),
            MediaInfoService::class => self::createStub(MediaInfoService::class),
        ];
    }

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->insert('libraries', ['id' => 3, 'name' => 'Shows']);
        $this->insert('library_paths', ['library_id' => 3, 'path' => $this->root . '/Shows']);
        $this->insert('libraries', ['id' => 2, 'name' => 'Movies']);
        $this->insert('library_paths', ['library_id' => 2, 'path' => $this->root . '/Movies']);
    }

    public function testAConvertedCopyOfAMultiEpisodeFileStartsALineOfItsOwnOnTheSameEpisodes(): void
    {
        $show = $this->root . '/Shows/Show';
        $source = $this->register($show, 'Season 01/Show - S01E02-E03.mkv');
        $added = $this->add($source, $show . '/Season 01/Show - S01E02-E03.mp4');

        $sourceLine = $this->lineOf($source);
        $addedLine = $this->lineOf($added);
        self::assertNotSame($sourceLine, $addedLine, 'The added copy has a line of its own.');
        self::assertSame($this->links($sourceLine), $this->links($addedLine), 'It holds the same episodes at the same positions.');
        self::assertCount(2, $this->links($addedLine));
        self::assertSame($this->item($sourceLine), $this->item($addedLine), 'It has the same title, part, and kind.');
        self::assertSame(1, $this->liveFilesOn($sourceLine), 'The source\'s line holds the source alone.');
    }

    public function testAConvertedCopyOfAFilmStartsALineOfTheFilm(): void
    {
        $folder = $this->root . '/Movies/Film (2001)';
        $source = $this->register($folder, 'Film (2001).mkv');
        $added = $this->add($source, $folder . '/Film (2001).mp4');

        $addedLine = $this->lineOf($added);
        self::assertNotSame($this->lineOf($source), $addedLine);
        self::assertSame([], $this->links($addedLine));
        self::assertSame($this->item($this->lineOf($source)), $this->item($addedLine));
    }

    public function testAConvertedCopyOfAnExtraStartsALineOfTheSameExtra(): void
    {
        $folder = $this->root . '/Movies/Film (2002)';
        $this->register($folder, 'Film (2002).mkv');
        $source = $this->register($folder, 'Trailers/Teaser.mkv');
        $added = $this->add($source, $folder . '/Trailers/Teaser.mp4');

        $sourceLine = $this->lineOf($source);
        $addedLine = $this->lineOf($added);
        self::assertNotSame($sourceLine, $addedLine);
        self::assertSame(MediaItemKind::EXTRA, $this->item($addedLine)['kind']);
        self::assertSame(
            RowCast::int($this->db->querySingle('SELECT media_title_extra_id FROM media_items WHERE id = ' . $sourceLine)),
            RowCast::int($this->db->querySingle('SELECT media_title_extra_id FROM media_items WHERE id = ' . $addedLine)),
            'Both lines are copies of one extra.',
        );
    }

    public function testAFileWrittenAtTheSamePathAgainContinuesTheLineOfTheFileItReplaces(): void
    {
        $show = $this->root . '/Shows/Show';
        $source = $this->register($show, 'Season 01/Show - S01E05.mkv');
        $first = $this->add($source, $show . '/Season 01/Show - S01E05.mp4');
        $second = $this->add($source, $show . '/Season 01/Show - S01E05.mp4', 'converted again');

        self::assertSame($this->lineOf($first), $this->lineOf($second), 'The second output is the next version of the first.');
        self::assertNotSame($this->lineOf($source), $this->lineOf($second));
    }

    private function register(string $titlePath, string $relativePath): int
    {
        $path = $titlePath . '/' . $relativePath;
        if (!is_dir(dirname($path))) {
            mkdir(dirname($path), 0777, true);
        }
        file_put_contents($path, 'video ' . $relativePath);
        $row = $this->service(LiveFileRegistrar::class)->register($path, $titlePath);
        $id = RowCast::int($row['media_file_id'] ?? null);
        self::assertGreaterThan(0, $id);

        return $id;
    }

    private function add(int $source, string $path, string $bytes = 'converted'): int
    {
        file_put_contents($path, $bytes);
        $added = $this->service(ProcessedFileLineageService::class)->recordAddedFile($source, $path);
        self::assertTrue($added->isSuccess(), $added->getMessage());
        $id = RowCast::int($added->getValue()['new_media_file_id'] ?? null);
        self::assertGreaterThan(0, $id);

        return $id;
    }

    private function lineOf(int $fileId): int
    {
        return RowCast::int($this->db->querySingle('SELECT media_item_id FROM media_files WHERE id = ' . $fileId));
    }

    /** @return list<array{int, int}> */
    private function links(int $line): array
    {
        $links = [];
        $result = $this->db->query('SELECT media_entry_id, position FROM media_entry_items WHERE media_item_id = ' . $line . ' ORDER BY position');
        self::assertNotFalse($result);
        while (($row = $result->fetchArray(SQLITE3_ASSOC)) !== false) {
            $links[] = [RowCast::int($row['media_entry_id']), RowCast::int($row['position'])];
        }

        return $links;
    }

    /** @return array{title: int, part: int, kind: string} */
    private function item(int $line): array
    {
        $row = $this->db->querySingle('SELECT media_title_id, part_number, kind FROM media_items WHERE id = ' . $line, true);
        self::assertIsArray($row);

        return ['title' => RowCast::int($row['media_title_id']), 'part' => RowCast::int($row['part_number']), 'kind' => RowCast::string($row['kind'])];
    }

    private function liveFilesOn(int $line): int
    {
        return RowCast::int($this->db->querySingle('SELECT COUNT(*) FROM media_files WHERE deleted_at IS NULL AND media_item_id = ' . $line));
    }
}
