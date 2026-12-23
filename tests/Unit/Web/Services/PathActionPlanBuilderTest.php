<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Services;

use App\Config\Config;
use App\Config\Model\LibraryPath;
use App\Config\Model\MountMap;
use App\Core\Database\MainDatabase;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\ReaderMessage;
use App\Core\Utils\MountMapResolver;
use App\Library\Files\MediaFileScopeRepository;
use App\Library\Paths\TitlePathResolver;
use App\Web\Services\PathActionPlanBuilder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\AssertsResults;
use Tests\Support\Config\FixedLibraryRegistry;

/** Plans paths through the real SQLite repositories and configured library resolver. */
final class PathActionPlanBuilderTest extends TestCase
{
    use AssertsResults;

    private SqliteConnection $db;
    private PathActionPlanBuilder $builder;

    protected function setUp(): void
    {
        $this->db = new SqliteConnection(':memory:');
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($this->db);
        $logger = self::createStub(LoggerInterface::class);
        $factory = new SqliteRunnerFactory();
        (new CurrentSchema($main, new SchemaDdlOperations($main, $logger)))->create();
        $this->db->exec("INSERT INTO media_files
            (id, file_path, filename, file_extension, file_size, file_mtime, created_at, deleted_at) VALUES
            (1, '/library/Amélie 作品/Season 01/épisode.mkv', 'épisode.mkv', 'mkv', 1, 0, '2026-10-01', NULL),
            (2, '/library/Amélie 作品/gone.mkv', 'gone.mkv', 'mkv', 1, 0, '2026-10-01', '2026-10-02'),
            (3, '/outside/Other Title/film.mkv', 'film.mkv', 'mkv', 1, 0, '2026-10-01', NULL)");
        $config = self::createStub(Config::class);
        $config->method('getMountMap')->willReturn(new MountMap([]));
        $this->builder = new PathActionPlanBuilder(
            new MediaFileScopeRepository($main, $logger, $factory),
            new TitlePathResolver(
                FixedLibraryRegistry::withPaths([new LibraryPath('/library', 'movie', 1, null, false)]),
                new MountMapResolver($config, $logger),
            ),
            \Tests\Support\Files\ProbeGuardFactory::probesEverything(),
        );
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    /**
     * The mode switch's options, each as the array it is.
     *
     * @param array<string, mixed> $modeData
     * @return list<array<mixed>>
     */
    private static function options(array $modeData): array
    {
        return array_values(array_map(static fn(mixed $option): array => (array) $option, (array) ($modeData['options'] ?? [])));
    }

    /**
     * @param list<int> $fileIds
     * @param list<string> $folderPaths
     * @param list<int>|null $shownIds The files the table's filters show, or null when they hide none.
     * @return array{
     *     operationModeData: array<string, mixed>,
     *     affectedByMode: array<string, array{
     *         affectedFiles: list<array{id: int, filename: string, dir: string}>,
     *         affectedFolders: list<array{path: string, name: string, fileCount: int, files: list<string>, hidden: list<string>}>,
     *         listing?: array{groups: list<array{folder: string, files: list<array{name: string, hidden: bool}>}>, more: int}
     *     }>,
     *     selectedFileEntries: list<array{media_file_id: int, path: string}>,
     *     folderRoots: list<string>
     * }
     */
    private function describe(array $fileIds, array $folderPaths, string $prefillPath, string $mode, ?array $shownIds = null): array
    {
        return self::assertSucceeded($this->builder->describeSelection($fileIds, $folderPaths, $prefillPath, $mode, $shownIds));
    }

    /**
     * @param list<int> $fileIds
     * @param list<string> $folderRoots
     * @return list<array{media_file_id: int, path: string, new_path: string}>
     */
    private function entries(array $fileIds, array $folderRoots, string $destination, string $mode): array
    {
        return self::assertSucceeded($this->builder->buildOperationEntries($fileIds, $folderRoots, $destination, $mode));
    }

    /**
     * A folder read that fails is not an empty folder. The dialog says the database did not
     * answer and offers nothing, where it once said the library holds no file there.
     */
    public function testAFailedFolderReadSaysTheDatabaseDidNotAnswer(): void
    {
        $this->db->exec('ALTER TABLE media_files RENAME TO unavailable_files');
        $folder = '/library/Amélie 作品/Season 01';

        foreach ([
            'describe' => $this->builder->describeSelection([], [$folder], '', 'folders'),
            'count' => $this->builder->liveFileCountUnder([$folder]),
            'folders' => $this->builder->buildOperationEntries([], [$folder], '/destination', 'folders'),
            'files' => $this->builder->buildOperationEntries([], [$folder], '/destination', 'files'),
            'rename' => $this->builder->expandFolderToEntries($folder, '/library/Amélie 作品/Season 1'),
        ] as $read => $result) {
            self::assertTrue($result->isFailure(), $read);
            self::assertSame(PathActionPlanBuilder::DATABASE_SILENT, ReaderMessage::of($result), $read);
        }
    }

    /**
     * A selection of files, which a folder row opens Move and Copy on while a filter narrows the
     * table, says the database did not answer too, rather than that the library holds none of them.
     */
    public function testAFailedFileReadSaysTheDatabaseDidNotAnswer(): void
    {
        $this->db->exec('ALTER TABLE media_files RENAME TO unavailable_files');

        foreach ([
            'describe' => $this->builder->describeSelection([1, 3], [], '', 'files'),
            'entries' => $this->builder->buildOperationEntries([1, 3], [], '/destination', 'files'),
            'plan' => $this->builder->buildPlanEntries([1, 3]),
        ] as $read => $result) {
            self::assertTrue($result->isFailure(), $read);
            self::assertSame(PathActionPlanBuilder::DATABASE_SILENT, ReaderMessage::of($result), $read);
        }
    }

    /**
     * Move and Copy open on the first mode that can run, as Delete does: a folder with no file
     * of its own opens on Titles when its title holds files, whatever mode was asked for.
     */
    public function testTheDialogOpensOnTheFirstModeThatCanRun(): void
    {
        foreach (['', 'folders', 'files', 'selected'] as $asked) {
            $modes = $this->describe([], ['/library/Amélie 作品/Extras'], '', $asked)['operationModeData'];
            self::assertSame('titles', $modes['mode'], $asked);
            self::assertTrue($modes['movingTitle'], $asked);
        }
        // A mode that can run is kept as asked.
        self::assertSame('files', $this->describe([], ['/library/Amélie 作品/Season 01'], '', 'files')['operationModeData']['mode']);
        self::assertSame('folders', $this->describe([], ['/library/Amélie 作品/Season 01'], '', '')['operationModeData']['mode']);
        // With none that can run, the dialog stays on the mode the selection reads as and says why.
        self::assertSame('folders', $this->describe([], ['/library/Nothing Here'], '', 'titles')['operationModeData']['mode']);
    }

    /** Every supported spelling resolves independently of case and surrounding whitespace. */
    public function testOperationModeAliases(): void
    {
        foreach (['file' => 'files', 'files' => 'files', 'folder' => 'folders', 'folders' => 'folders', 'title' => 'titles', 'titles' => 'titles', 'selected' => 'selected', 'other' => ''] as $input => $expected) {
            self::assertSame($expected, $this->builder->normalizeOperationMode(' ' . strtoupper($input) . ' '));
        }
    }

    public function testZeroFolderSurvivesBlankAndDuplicateRemoval(): void
    {
        $result = $this->builder->resolveOperationMode([], ['', '0', '0/', '0/child', '0'], 'folders');

        self::assertSame('folders', $result['mode']);
        self::assertSame(['0'], $result['folderPaths']);
        self::assertSame('', $result['error']);
    }

    /** Folder roots discard blanks, duplicates, and descendants before title promotion. */
    public function testNestedFoldersPromoteToTheirUniqueTitle(): void
    {
        $root = '/library/Amélie 作品';
        self::assertSame([
            'mode' => 'titles', 'folderPaths' => [$root], 'fallbackMode' => 'folders', 'error' => '',
        ], $this->builder->resolveOperationMode([], [$root . '/Season 01', '', $root, $root . '/'], 'titles'));
        self::assertSame([
            'mode' => 'files', 'folderPaths' => ['/outside/Other Title', $root], 'fallbackMode' => 'files', 'error' => '',
        ], $this->builder->resolveOperationMode([1], ['/outside/Other Title', $root . '/Season 01', $root], 'selected'));
    }

    /** Loose files cannot become titles, and absent containers cannot become folders or titles. */
    public function testContainerModeRefusals(): void
    {
        $result = $this->builder->resolveOperationMode([1], [], 'titles');
        self::assertSame('files', $result['mode']);
        self::assertSame('Titles works on a selection of folders alone.', $result['error']);
        foreach (['folders', 'titles'] as $mode) {
            self::assertNotSame('', $this->builder->resolveOperationMode([], [], $mode)['error']);
        }
        self::assertSame(['mode' => 'files', 'folderPaths' => [], 'fallbackMode' => 'files', 'error' => ''], $this->builder->resolveOperationMode([], [], 'unknown'));
    }

    /**
     * Folders takes the folders the selected files are in, as the Delete dialog does, and only
     * at a title folder or below, because a folder above a title would take other titles too.
     */
    public function testFoldersTakesTheFoldersTheSelectedFilesAreIn(): void
    {
        self::assertSame(
            ['mode' => 'folders', 'folderPaths' => ['/library/Amélie 作品/Season 01'], 'fallbackMode' => 'files', 'error' => ''],
            $this->builder->resolveOperationMode([1], [], 'folders'),
        );
        $outside = $this->builder->resolveOperationMode([3], [], 'folders');
        self::assertSame('files', $outside['mode']);
        self::assertSame('A selected item sits above a title folder, so a folder would hold other titles.', $outside['error']);

        $modes = $this->describe([1], [], '', '')['operationModeData'];
        self::assertSame('files', $modes['mode']);
        self::assertSame([true, true, false], array_column(self::options($modes), 'enabled'));
        self::assertSame('/library/Amélie 作品/Season 01', self::options($modes)[1]['sourceDisplay']);
        self::assertSame([1, 1, 0], array_column(self::options($modes), 'fileCount'));
        self::assertSame(['/library/Amélie 作品/Season 01'], $modes['folderPaths']);
        self::assertSame(
            ['/destination/Season 01/épisode.mkv'],
            array_column($this->entries([1], ['/library/Amélie 作品/Season 01'], '/destination', 'folders'), 'new_path'),
        );
    }

    /**
     * While the table's filters hide files of the folders, Folders says how many and of what
     * kind, and its fold marks each one.
     */
    public function testFoldersSaysWhichFilesTheFiltersHide(): void
    {
        $this->db->exec("INSERT INTO media_files (id, file_path, filename, file_extension, file_size, file_mtime, created_at) VALUES
            (4, '/library/Amélie 作品/Season 01/épisode.en.srt', 'épisode.en.srt', 'srt', 1, 0, '2026-10-01')");

        $description = $this->describe([1], [], '', '', [1]);
        $folders = self::options($description['operationModeData'])[1];
        self::assertSame(2, $folders['fileCount']);
        self::assertSame('The folder also holds 1 file the filters hide, a subtitle.', $folders['note']);
        self::assertSame(['épisode.en.srt'], $description['affectedByMode']['folders']['affectedFolders'][0]['hidden']);
        self::assertSame('', self::options($this->describe([1], [], '', '')['operationModeData'])[1]['note']);
    }

    /** Flattening combines selected and contained files once in stable path order. */
    public function testMixedFilePlansKeepAllLiveFilesAndDropMissingIds(): void
    {
        $entries = $this->entries([3, 1, 2, 404], ['/library/Amélie 作品'], '/destination/', 'files');
        self::assertSame([3, 1], array_column($entries, 'media_file_id'));
        self::assertSame([
            '/destination/film.mkv',
            '/destination/épisode.mkv',
        ], array_column($entries, 'new_path'));
        self::assertSame([3, 1], array_column(self::assertSucceeded($this->builder->buildPlanEntries([3, 1, 2, 404])), 'media_file_id'));
        self::assertSame([], $this->entries([], [], '/destination', 'files'));
        self::assertSame([1, 3], array_column($this->entries([], ['/outside/Other Title', '/library/Amélie 作品'], '/destination', 'folders'), 'media_file_id'));
    }

    /**
     * The fold names the first thousand files of a selection, from one folder too, and Folders
     * names a thousand across all its folders in path order, so a folder past them names fewer.
     */
    public function testTheFoldNamesAThousandFilesAcrossTheFolders(): void
    {
        $statement = $this->db->prepare('INSERT INTO media_files (id, file_path, filename, file_extension, file_size, file_mtime, created_at) VALUES (:id, :path, :name, \'mkv\', 1, 0, \'2026-10-01\')');
        self::assertNotFalse($statement);
        foreach (range(10, 1209) as $id) {
            $path = $id < 1205 ? sprintf('/library/Many/episode%04d.mkv', $id) : sprintf('/library/Few/film%d.mkv', $id);
            $statement->bindValue(':id', $id, SQLITE3_INTEGER);
            $statement->bindValue(':path', $path, SQLITE3_TEXT);
            $statement->bindValue(':name', basename($path), SQLITE3_TEXT);
            $result = $statement->execute();
            self::assertNotFalse($result);
            $result->finalize();
        }
        $statement->close();

        $listing = $this->describe([], ['/library/Many'], '', 'files')['affectedByMode']['files']['listing'] ?? null;
        self::assertNotNull($listing);
        self::assertCount(1000, $listing['groups'][0]['files']);
        self::assertSame(195, $listing['more']);

        $folders = $this->describe([], ['/library/Many', '/library/Few'], '', 'folders')['affectedByMode']['folders']['affectedFolders'];
        self::assertSame(['/library/Few', '/library/Many'], array_column($folders, 'path'));
        self::assertSame([5, 1195], array_column($folders, 'fileCount'));
        self::assertSame([5, 995], array_map(static fn(array $folder): int => count($folder['files']), $folders));
    }

    /** Folder operations reject equal and descendant destinations without rejecting sibling prefixes. */
    public function testDestinationContainment(): void
    {
        foreach (['/library/Amélie 作品', '/library/Amélie 作品/Season 01'] as $destination) {
            self::assertStringContainsString('Amélie 作品 cannot be placed inside itself', $this->builder->destinationInsideItselfMessage(['/library/Amélie 作品'], $destination, 'folders'));
            self::assertSame('', $this->builder->destinationInsideItselfMessage(['/library/Amélie 作品'], $destination, 'files'));
        }
        self::assertSame('', $this->builder->destinationInsideItselfMessage([], '/destination', 'folders'));
        self::assertSame('', $this->builder->destinationInsideItselfMessage(['/library/Amélie 作品'], '/library/Amélie 作品2', 'titles'));
    }

    /** Duplicate target paths take precedence and summarize only three examples. */
    public function testCollisionSummariesAndSameLocations(): void
    {
        $entries = [];
        foreach (range(1, 4) as $id) {
            foreach (['a', 'b'] as $source) {
                $entries[] = ['media_file_id' => $id, 'path' => '/source/' . $source . $id, 'new_path' => '/target/file' . $id . '.mkv'];
            }
        }
        self::assertSame("Cannot continue: multiple selected files would use the same destination path:\nfile1.mkv\nfile2.mkv\nfile3.mkv\nand 1 more.", $this->builder->destinationCollisionMessage($entries));
        $same = [['media_file_id' => 1, 'path' => '/source/a.mkv', 'new_path' => '/source/a.mkv']];
        self::assertSame("Cannot continue: selected files are already in that destination:\na.mkv", $this->builder->destinationCollisionMessage($same));
        self::assertSame('', $this->builder->destinationCollisionMessage([]));
        self::assertSame('', $this->builder->destinationCollisionMessage([
            ['media_file_id' => 1, 'path' => '/source/a.mkv', 'new_path' => '/target/a.mkv'],
            ['media_file_id' => 1, 'path' => '/source/a.mkv', 'new_path' => '/target/a.mkv'],
        ]));
    }

    /** The modal shares counts across modes and omits overlapping explicit file selections. */
    public function testMixedSelectionDescription(): void
    {
        $description = $this->describe([1, 3], ['/library/Amélie 作品'], '/chosen/', 'folders');
        $modes = $description['operationModeData'];
        self::assertIsArray($modes['options']);
        self::assertIsArray($modes['options'][0]);
        self::assertSame('files', $modes['mode']);
        self::assertFalse($modes['movingTitle']);
        self::assertSame([], $modes['titlePaths']);
        self::assertSame([2, 2, 0], array_column($modes['options'], 'resultCount'));
        self::assertSame([true, false, false], array_column(self::options($modes), 'enabled'));
        self::assertSame('2 files from 1 folder', $modes['options'][0]['sourceLabel']);
        self::assertSame('/chosen', $modes['options'][0]['destination']);
        self::assertSame('', $modes['options'][0]['resultSuffix']);
        self::assertSame([
            'affectedFiles' => [
                ['id' => 3, 'filename' => 'film.mkv', 'dir' => '/outside/Other Title'],
                ['id' => 0, 'filename' => 'épisode.mkv', 'dir' => '/library/Amélie 作品'],
            ], 'affectedFileTotal' => 2, 'affectedFolders' => [],
            // The fold groups the files by the folder each is in.
            'listing' => ['groups' => [
                ['folder' => '/library/Amélie 作品/Season 01', 'files' => [['name' => 'épisode.mkv', 'hidden' => false]]],
                ['folder' => '/outside/Other Title', 'files' => [['name' => 'film.mkv', 'hidden' => false]]],
            ], 'more' => 0],
        ], $description['affectedByMode']['files']);
    }

    /** A selected season promotes to its title while keeping the exact single-file preview. */
    public function testTitleAndEmptySelectionDescriptions(): void
    {
        $description = $this->describe([], ['/library/Amélie 作品/Season 01'], '', 'titles');
        $modes = $description['operationModeData'];
        self::assertIsArray($modes['options']);
        self::assertIsArray($modes['options'][0]);
        self::assertSame('titles', $modes['mode']);
        self::assertTrue($modes['movingTitle']);
        self::assertSame(['/library/Amélie 作品'], $modes['titlePaths']);
        self::assertSame([1, 1, 1], array_column($modes['options'], 'resultCount'));
        self::assertSame('1 file from 1 folder', $modes['options'][0]['sourceLabel']);
        self::assertSame('/library/Amélie 作品/Season 01/épisode.mkv', $modes['options'][0]['sourceDisplay']);
        self::assertSame('épisode.mkv', $modes['options'][0]['resultSuffix']);
        self::assertSame(['/library/Amélie 作品/Season 01', '/library/Amélie 作品', '/library'], array_column($modes['options'], 'destination'));
        self::assertSame([
            ['path' => '/library/Amélie 作品', 'name' => 'Amélie 作品', 'fileCount' => 1, 'files' => ['épisode.mkv'], 'hidden' => []],
        ], $description['affectedByMode']['titles']['affectedFolders']);
        self::assertTrue($this->describe([], ['/library/Amélie 作品'], '', 'folders')['operationModeData']['movingTitle']);
        $empty = $this->describe([], [], '', 'titles');
        self::assertIsArray($empty['operationModeData']['options']);
        self::assertSame('files', $empty['operationModeData']['mode']);
        self::assertSame([false, false, false], array_column($empty['operationModeData']['options'], 'enabled'));
        self::assertSame([0, 0, 0], array_column($empty['operationModeData']['options'], 'resultCount'));
        $file = $this->describe([3], [], '', 'selected');
        self::assertIsArray($file['operationModeData']['options']);
        self::assertIsArray($file['operationModeData']['options'][0]);
        self::assertSame('/outside/Other Title/film.mkv', $file['operationModeData']['options'][0]['sourceDisplay']);
    }

    /** A mode whose folders hold no file of the library is off with its reason, as the post would refuse it. */
    public function testAModeThatCoversNoFileIsOffWithItsReason(): void
    {
        $extras = $this->describe([], ['/library/Amélie 作品/Extras'], '', '')['operationModeData'];
        self::assertIsArray($extras['options']);
        self::assertSame('titles', $extras['mode']);
        self::assertSame([false, false, true], array_column($extras['options'], 'enabled'));
        self::assertSame(
            ['The library holds no file of this selection.', 'The library holds no file in this folder.', ''],
            array_column($extras['options'], 'reason'),
        );

        $nothing = $this->describe([], ['/library/Nothing Here', '/library/Nothing Else'], '', 'titles')['operationModeData'];
        self::assertIsArray($nothing['options']);
        self::assertSame([false, false, false], array_column($nothing['options'], 'enabled'));
        self::assertSame(
            ['The library holds no file of this selection.', 'The library holds no file in these folders.', 'The library holds no file in these titles.'],
            array_column($nothing['options'], 'reason'),
        );
    }

    /** The flat preview caps at 200 names while counts and common parents remain exact. */
    public function testLargeSelectionDescriptionCapsOnlyThePreview(): void
    {
        $statement = $this->db->prepare('INSERT INTO media_files (id, file_path, filename, file_extension, file_size, file_mtime, created_at) VALUES (:id, :path, :name, \'mkv\', 1, 0, \'2026-10-01\')');
        self::assertNotFalse($statement);
        foreach (range(10, 210) as $id) {
            $name = 'episode' . $id . '.mkv';
            $statement->bindValue(':id', $id, SQLITE3_INTEGER);
            $statement->bindValue(':path', '/library/Many/' . $name, SQLITE3_TEXT);
            $statement->bindValue(':name', $name, SQLITE3_TEXT);
            $result = $statement->execute();
            self::assertNotFalse($result);
            $result->finalize();
        }
        $statement->close();
        $description = $this->describe([3], ['/library/Many'], '', 'files');
        self::assertIsArray($description['operationModeData']['options']);
        self::assertIsArray($description['operationModeData']['options'][0]);
        self::assertSame(202, $description['operationModeData']['options'][0]['resultCount']);
        self::assertSame('', $description['operationModeData']['options'][0]['destination']);
        self::assertSame([202, 0, 0], array_column($description['affectedByMode'], 'affectedFileTotal'));
        self::assertCount(200, $description['affectedByMode']['files']['affectedFiles']);
        self::assertCount(201, $this->describe([], ['/library/Many'], '', 'folders')['affectedByMode']['folders']['affectedFolders'][0]['files']);
        // File 3 sits in a folder no title holds, so Folders cannot run and reads no count.
        self::assertFalse(self::options($description['operationModeData'])[1]['enabled']);
        $standalone = $this->describe(range(10, 210), [], '', 'files');
        self::assertCount(200, $standalone['affectedByMode']['files']['affectedFiles']);
        self::assertSame([201, 0, 0], array_column($standalone['affectedByMode'], 'affectedFileTotal'));
        self::assertIsArray($standalone['operationModeData']['options']);
        self::assertIsArray($standalone['operationModeData']['options'][0]);
        self::assertSame('/library/Many', $standalone['operationModeData']['options'][0]['destination']);
    }

    /** Folder plans preserve the relative subtree and omit soft-deleted files. */
    #[DataProvider('folderSpellings')]
    public function testFolderPlansPreserveSpacesUnicodeAndBothSeparators(string $folder): void
    {
        $resolved = $this->builder->resolveOperationMode([], [$folder], 'folders');
        self::assertSame([
            'mode' => 'folders', 'folderPaths' => ['/library/Amélie 作品'],
            'fallbackMode' => 'folders', 'error' => '',
        ], $resolved);
        self::assertSame([[
            'media_file_id' => 1, 'path' => '/library/Amélie 作品/Season 01/épisode.mkv',
            'new_path' => '/destination space/新/Amélie 作品/Season 01/épisode.mkv',
        ]], $this->entries([], $resolved['folderPaths'], '/destination space/新/', 'folders'));
    }

    /** @return array<string, array{string}> */
    public static function folderSpellings(): array
    {
        // On Linux and macOS a backslash is part of a name.
        return [
            'forward' => ['/library/Amélie 作品/'],
            ...(DIRECTORY_SEPARATOR === '\\' ? [
                'backward' => ['\\library\\Amélie 作品\\'],
                'mixed' => ['\\library/Amélie 作品\\'],
            ] : []),
        ];
    }

    /** Paths outside every library can form file plans but cannot become title plans. */
    public function testAnOutsidePathCannotBePromotedToATitle(): void
    {
        self::assertSame([
            'mode' => 'folders', 'folderPaths' => ['/outside/Other Title'], 'fallbackMode' => 'folders',
            'error' => 'A selected folder is in no title.',
        ], $this->builder->resolveOperationMode([], ['/outside/Other Title'], 'titles'));
        self::assertSame([[
            'media_file_id' => 3, 'path' => '/outside/Other Title/film.mkv',
            'new_path' => '/destination/film.mkv',
        ]], $this->entries([3], [], '/destination', 'files'));
    }
}
