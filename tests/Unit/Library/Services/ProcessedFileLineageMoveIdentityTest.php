<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Services;

use App\Config\Model\MediaKind;
use App\Config\Registry\LibraryRegistry;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\RowCast;
use App\Library\Cleanup\RegenerableFileDataCleaner;
use App\Library\Factories\EpisodeParserFactory;
use App\Library\Factories\LibraryOptionsFactory;
use App\Library\Files\MediaFileLifecycleRepository;
use App\Library\Files\MediaFileRepository;
use App\Library\Identity\FilmPartStacks;
use App\Library\Identity\MediaIdentityRepository;
use App\Library\Identity\MediaItemIdentityResolver;
use App\Library\Identity\PartsReadAgain;
use App\Library\Paths\MediaTypeClassifier;
use App\Library\Paths\TitlePathResolver;
use App\Library\Scanner\EdgeHashReader;
use App\Library\Scanner\FilmFileRoleParser;
use App\Library\Scanner\MediaKindEntryParsers;
use App\Library\Scanner\MediaPartParser;
use App\Library\Scanner\SeriesEntryParser;
use App\Library\Scanner\TitleMetadataParser;
use App\Library\Services\LiveFileRegistrar;
use App\Library\Services\ProcessedFileLineageService;
use App\Library\ValueObjects\TitleMetadata;
use Tests\Support\Library\BuildsTitleMakingFileRules;
use Tests\Support\LibraryMutationDatabaseTest;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * A task's move links the new row to the title whose folder the file now sits in, as a scan of
 * the same move does, and keeps the item when the title stays the same or is not known yet.
 *
 * The fixture is the hand-test case: a movie file moved from one movie folder into another
 * movie's folder kept the first movie's item until a scan relinked it.
 */
final class ProcessedFileLineageMoveIdentityTest extends LibraryMutationDatabaseTest
{
    use BuildsTitleMakingFileRules;

    use CreatesTemporaryDirectories;

    private string $library;
    private string $beta;
    private string $obrien;

    protected function setUp(): void
    {
        parent::setUp();
        $this->library = PathNormalizer::normalize($this->createTemporaryDirectory('move-identity'));
        $this->beta = $this->library . '/Beta Scratch (2002)';
        $this->obrien = $this->library . "/O'Brien & Sons #1 (2004)";
        self::assertTrue(mkdir($this->beta));
        self::assertTrue(mkdir($this->obrien));
        $this->seedMovie(1, $this->beta);
        $this->seedMovie(2, $this->obrien);
        $this->seedFile(100, 10, $this->beta . '/in-1.avi');
        $this->seedFile(200, 20, $this->obrien . '/feature.mkv');
    }

    /**
     * The file's line goes to the title the file is in now, with every version of the file. The title it
     * moves into holds a film file already, and that file keeps its own line. A file that left its title
     * used to start a new line there, which parted it from its history.
     */
    public function testAMoveIntoAnotherTitleTakesTheLineAlong(): void
    {
        $destination = $this->moveOnDisk($this->beta . '/in-1.avi', $this->obrien . '/in-1.avi');

        self::assertSame(10, $this->itemAfterMovingFile100To($destination), 'The moved file keeps its line.');
        self::assertSame([['media_title_id' => 2, 'kind' => 'media']], $this->rows('SELECT media_title_id, kind FROM media_items WHERE id = 10'));
        self::assertSame(
            [['id' => 100, 'media_item_id' => 10, 'deleted_reason' => 'moved']],
            $this->rows('SELECT id, media_item_id, deleted_reason FROM media_files WHERE id = 100'),
            'The source row stays on the line as its history.',
        );
        self::assertSame([['id' => 1], ['id' => 2]], $this->rows('SELECT id FROM media_titles ORDER BY id'), 'The title it left stays.');
        self::assertSame([['id' => 10], ['id' => 20]], $this->rows('SELECT id FROM media_items ORDER BY id'));
    }

    public function testAMoveInsideTheTitleKeepsTheItem(): void
    {
        self::assertTrue(mkdir($this->beta . '/Other'));
        $destination = $this->moveOnDisk($this->beta . '/in-1.avi', $this->beta . '/Other/in-1 renamed.avi');

        self::assertSame(10, $this->itemAfterMovingFile100To($destination));
    }

    /**
     * A folder no title owns yet is where a title folder rename lands each file before the run
     * re-points the title, so the file keeps its item and no title is minted.
     */
    public function testAMoveIntoAFolderNoTitleOwnsKeepsTheItemAndMintsNoTitle(): void
    {
        self::assertTrue(mkdir($this->library . '/Beta (2002)'));
        $destination = $this->moveOnDisk($this->beta . '/in-1.avi', $this->library . '/Beta (2002)/in-1.avi');

        self::assertSame(10, $this->itemAfterMovingFile100To($destination));
        self::assertSame([['id' => 1], ['id' => 2]], $this->rows('SELECT id FROM media_titles ORDER BY id'));
    }

    /**
     * A film kept loose in the library is its own title, so a task that renames it to a name no
     * title holds takes the title along: the title points at the new file and keeps its links and
     * choices, as a renamed title folder keeps its title.
     */
    public function testARenamedLooseFilmTakesItsTitleAlong(): void
    {
        $this->seedMovie(3, $this->library . '/Heat.1995.1080p.mkv');
        $this->seedFile(300, 30, $this->library . '/Heat.1995.1080p.mkv');
        $destination = $this->moveOnDisk($this->library . '/Heat.1995.1080p.mkv', $this->library . '/Heat (1995).mkv');

        self::assertSame(30, $this->itemAfterMoving(300, $destination));
        self::assertSame(
            [['id' => 1], ['id' => 2], ['id' => 3]],
            $this->rows('SELECT id FROM media_titles ORDER BY id'),
            'No title is minted for the new name.',
        );
        self::assertSame([['title_path' => $destination]], $this->rows('SELECT title_path FROM media_titles WHERE id = 3'));
    }

    /** A loose film moved into a folder of its own keeps its item, and the title waits for the scan, as any move into a new folder does. */
    public function testALooseFilmMovedIntoANewFolderKeepsItsTitlePath(): void
    {
        $this->seedMovie(3, $this->library . '/Heat.1995.1080p.mkv');
        $this->seedFile(300, 30, $this->library . '/Heat.1995.1080p.mkv');
        self::assertTrue(mkdir($this->library . '/Heat (1995)'));
        $destination = $this->moveOnDisk($this->library . '/Heat.1995.1080p.mkv', $this->library . '/Heat (1995)/Heat (1995).mkv');

        self::assertSame(30, $this->itemAfterMoving(300, $destination));
        self::assertSame([['title_path' => $this->library . '/Heat.1995.1080p.mkv']], $this->rows('SELECT title_path FROM media_titles WHERE id = 3'));
    }

    /** A file in a title folder renamed to sit loose in the library leaves its folder's title as it was. */
    public function testAFileMovedOutOfItsTitleFolderMovesNoTitle(): void
    {
        $destination = $this->moveOnDisk($this->beta . '/in-1.avi', $this->library . '/in-1.avi');

        self::assertSame(10, $this->itemAfterMoving(100, $destination));
        self::assertSame([['title_path' => $this->beta]], $this->rows('SELECT title_path FROM media_titles WHERE id = 1'));
    }

    private function lineage(): ProcessedFileLineageService
    {
        $files = new MediaFileRepository($this->main, $this->logger, $this->factory);
        $lifecycle = new MediaFileLifecycleRepository($this->main, $this->logger, $this->factory, $this->transaction, $files);
        $identity = new MediaIdentityRepository($this->main, $this->logger, $this->factory);
        $classifier = self::createStub(MediaTypeClassifier::class);
        $classifier->method('getMediaKind')->willReturn(MediaKind::Movie);
        $roles = new FilmFileRoleParser();
        $resolver = new MediaItemIdentityResolver(
            $identity,
            $classifier,
            new MediaKindEntryParsers(new SeriesEntryParser(
                self::createStub(EpisodeParserFactory::class),
                self::createStub(LibraryOptionsFactory::class),
                self::createStub(LibraryRegistry::class),
                self::createStub(TitlePathResolver::class),
                $this->logger,
            )),
            $roles,
            new FilmPartStacks($identity, $roles, new MediaPartParser(), new PartsReadAgain($identity, new MediaPartParser(), $this->logger), $this->logger),
            new \App\Library\Identity\EntryPartStacks($identity, new MediaPartParser(), new \App\Library\Identity\PartsReadAgain($identity, new MediaPartParser(), $this->logger), $this->logger),
            $this->logger,
        );
        $titleParser = self::createStub(TitleMetadataParser::class);
        $titleParser->method('parse')->willReturnCallback(
            static fn(string $titlePath): TitleMetadata => new TitleMetadata($titlePath, basename($titlePath), null, null, null),
        );
        $edgeHashes = self::createStub(EdgeHashReader::class);
        $results = new ResultHandler($this->logger);
        $registrar = new LiveFileRegistrar(
            $files,
            $lifecycle,
            $resolver,
            $titleParser,
            $edgeHashes,
            $this->transaction,
            $this->logger,
            $results,
            self::titleMakingFileRule(),
            self::idleUntitledFileAdopter(),
        );
        // Each movie folder sits directly below the library root, so a file's title is its folder,
        // and a file directly in the root is a title of its own.
        $library = $this->library;
        $titlePaths = self::createStub(TitlePathResolver::class);
        $titlePaths->method('getTitlePath')->willReturnCallback(static fn(string $path): string => dirname($path) === $library ? $path : dirname($path));
        $cleaner = self::createStub(RegenerableFileDataCleaner::class);
        $cleaner->method('purgeByMediaFileIds')->willReturn(Result::successWithArray([], '', LogLevel::Debug));

        return new ProcessedFileLineageService($lifecycle, $this->logger, $cleaner, $results, $edgeHashes, $registrar, $titlePaths, new \Tests\Support\MediaInfo\RecordingMediaInfoHistory(), self::createStub(\App\Library\Identity\MediaIdentityRepository::class));
    }

    private function seedMovie(int $id, string $titlePath): void
    {
        $this->exec(sprintf(
            "INSERT INTO media_titles (id, title_path, kind, created_at, updated_at) VALUES (%d, '%s', 'movie', '2026-01-01 00:00:00', '2026-01-01 00:00:00')",
            $id,
            \SQLite3::escapeString($titlePath),
        ));
        $this->exec(sprintf(
            "INSERT INTO media_items (id, media_title_id, part_number, kind, created_at, updated_at) VALUES (%d, %d, 1, 'media', '2026-01-01 00:00:00', '2026-01-01 00:00:00')",
            $id * 10,
            $id,
        ));
    }

    private function seedFile(int $id, int $itemId, string $path): void
    {
        self::assertNotFalse(file_put_contents($path, 'video'));
        $this->exec(sprintf(
            "INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at)
             VALUES (%d, %d, '%s', '%s', '%s', 5, 1, '2026-01-01 00:00:00')",
            $id,
            $itemId,
            \SQLite3::escapeString($path),
            \SQLite3::escapeString(basename($path)),
            pathinfo($path, PATHINFO_EXTENSION),
        ));
    }

    private function moveOnDisk(string $from, string $to): string
    {
        self::assertTrue(rename($from, $to));

        return $to;
    }

    /** Records the move of file 100 to $destination and returns the new row's item. */
    private function itemAfterMovingFile100To(string $destination): int
    {
        return $this->itemAfterMoving(100, $destination);
    }

    /** Records the move of one file to $destination and returns the new row's item. */
    private function itemAfterMoving(int $fileId, string $destination): int
    {
        $ids = self::assertSucceeded($this->lineage()->recordFileMoved($fileId, $destination, false));

        return RowCast::int($this->db->querySingle('SELECT media_item_id FROM media_files WHERE id = ' . RowCast::int($ids['new_media_file_id'] ?? null)));
    }
}
