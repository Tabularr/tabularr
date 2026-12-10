<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Services;

use App\Connections\Servarr\Services\ServarrContextProcessor;
use App\Connections\Servarr\Services\ServarrPathContexts;
use App\Core\Files\UnreachableRootGuard;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\MonotonicClock;
use App\Core\Utils\ResultHandler;
use App\Library\Files\MediaFileRepository;
use App\Library\Files\MediaFileScopeRepository;
use App\Library\Files\UntrackedFileCounter;
use App\Library\Identity\MediaIdentityRepository;
use App\Library\Paths\TitlePathResolver;
use App\MediaManager\MediaManagerFileRenamers;
use App\MediaManager\MediaManagerUpdateOptionsResolver;
use App\MediaServer\Notify\AskConnectionsOptionsResolver;
use App\MediaServer\Notify\MediaServerNotifyOptionsResolver;
use App\Web\Http\Request;
use App\Web\Services\MediaTableService;
use App\Web\Services\SelectionHash;
use App\Web\Services\SelectionTrashDialog;
use App\Web\Services\SelectionTrashResolver;
use PHPUnit\Framework\TestCase;

/**
 * Which modes the Delete dialog offers for a selection, and the one it opens on.
 *
 * The library holds Show with files 1 to 3, Film with file 4 and an unfiled file 5 in a
 * folder no title owns. Title 9 is known and has no live file.
 *
 * @phpstan-import-type Description from SelectionTrashDialog
 */
final class SelectionTrashDialogTest extends TestCase
{
    private const array PATHS = [
        1 => '/media/Series/Show/E1.mkv',
        2 => '/media/Series/Show/E2.mkv',
        3 => '/media/Series/Show/Season 02/E3.mkv',
        4 => '/media/Movies/Film/Film.mkv',
        5 => '/media/Loose/clip.mkv',
        6 => '/media/Series/Show/E1.en.srt',
    ];

    private const array TITLE_OF = [1 => 7, 2 => 7, 3 => 7, 4 => 8];

    /** @var list<int> The files the table's filters show. */
    private array $shown = [1, 2, 3, 4, 5, 6];

    /** @var list<array{list<int>, list<string>}> The files and folders each question to the table's filters named. */
    private array $asked = [];

    private const array TITLES = [
        7 => ['title' => 'Show', 'title_path' => '/media/Series/Show'],
        8 => ['title' => '', 'title_path' => '/media/Movies/Film'],
        9 => ['title' => 'Gone', 'title_path' => '/media/Series/Gone'],
    ];

    public function testAFileSelectionOpensOnFilesAndCountsHowMuchOfEachTitleItTouches(): void
    {
        $description = $this->describe([1, 4]);

        self::assertSame('files', $description['mode']);
        self::assertSame(
            [
                ['id' => 8, 'name' => 'Film', 'path' => '/media/Movies/Film', 'fileCount' => 1, 'selectedCount' => 1],
                ['id' => 7, 'name' => 'Show', 'path' => '/media/Series/Show', 'fileCount' => 3, 'selectedCount' => 1],
            ],
            array_map(static fn(array $row): array => array_diff_key($row, ['groups' => true]), $description['titles']['titles']),
        );
        self::assertSame([1, 2, 3, 4], $description['titles']['fileIds']);
        self::assertSame(SelectionHash::ofIds([1, 2, 3, 4]), $description['titles']['hash']);
        self::assertSame(0, $description['titles']['outside']);
        self::assertSame(['/media/Movies/Film', '/media/Series/Show'], $description['folders']['folders']);
    }

    /**
     * The open asks the table's filters once about every file it lists: the selected file, the
     * files of its folder for Folders mode, and the other files of its title for Titles mode.
     * Each question read the filter again, three times for each open, which took about 1.9
     * seconds a question on a large library with Also Show on.
     */
    public function testTheOpenAsksTheFiltersOnceAboutEveryFileItLists(): void
    {
        $this->shown = [1, 3];

        $description = $this->describe([1]);

        self::assertCount(1, $this->asked, 'The filters were asked more than once: ' . json_encode($this->asked));
        self::assertSame([[1, 2, 3], ['/media/Series/Show']], $this->asked[0]);
        self::assertSame(1, $description['files']['resolution']['shown']['count']);
        self::assertSame(['/media/Series/Show'], $description['folders']['folders']);
        self::assertSame(2, $description['folders']['resolution']['hidden']['count'] ?? null, 'E2 and its subtitle are hidden.');
        $titleFiles = array_merge([], ...array_column($description['titles']['titles'][0]['groups'], 'files'));
        self::assertSame(['E1.mkv' => false, 'E2.mkv' => true, 'E3.mkv' => false], array_column($titleFiles, 'hidden', 'name'));
    }

    public function testAFileNoTitleHoldsIsCountedOutsideAndKeepsFoldersOff(): void
    {
        $description = $this->describe([1, 5]);

        self::assertSame(1, $description['titles']['outside']);
        self::assertSame('A selected item sits above a title folder, so a folder would hold other titles.', $description['folders']['reason']);
        self::assertNull($description['folders']['resolution']);
    }

    public function testAFolderSelectionOpensOnFoldersWithItsOutermostFolders(): void
    {
        $description = $this->describe([], ['/media/Series/Show/Season 02', '/media/Series/Show']);

        self::assertSame('folders', $description['mode']);
        self::assertSame(['/media/Series/Show'], $description['folders']['folders']);
        self::assertSame(4, $description['folders']['resolution']['all']['count'] ?? null);
        self::assertSame('', $description['folders']['hiddenNote']);
    }

    /**
     * A folder the filters show part of opens on Files, which is the files the table shows and
     * never a hidden one, and Folders is every file the folder holds, which says what it hides.
     */
    public function testAFolderTheFiltersShowPartOfOpensOnFilesWithOnlyTheFilesTheTableShows(): void
    {
        $this->shown = [1, 2, 4, 5];
        $description = $this->describe([], ['/media/Series/Show']);

        self::assertSame('files', $description['mode']);
        self::assertSame([1, 2], $description['files']['resolution']['shown']['ids']);
        self::assertSame(2, SelectionTrashDialog::fileCounts($description)['files']);
        self::assertSame(['/media/Series/Show'], $description['folders']['folders']);
        self::assertSame(4, $description['folders']['resolution']['all']['count'] ?? null);
        self::assertSame('The folder also holds 2 files the filters hide, 1 of them a video and 1 a subtitle.', $description['folders']['hiddenNote']);
        self::assertSame(
            [['folder' => '/media/Series/Show', 'files' => [['name' => 'E1.mkv', 'hidden' => false], ['name' => 'E2.mkv', 'hidden' => false]]]],
            $description['files']['listing']['groups'],
        );
        self::assertSame([
            ['folder' => '/media/Series/Show', 'files' => [
                ['name' => 'E1.en.srt', 'hidden' => true],
                ['name' => 'E1.mkv', 'hidden' => false],
                ['name' => 'E2.mkv', 'hidden' => false],
            ]],
            ['folder' => '/media/Series/Show/Season 02', 'files' => [['name' => 'E3.mkv', 'hidden' => true]]],
        ], $description['folders']['listing']['groups']);
    }

    /** Files the table shows of a folder that also holds hidden files reach Folders as that folder. */
    public function testFilesOfAPartlyShownFolderOpenOnFilesAndFoldersTakesTheirFolder(): void
    {
        $this->shown = [1, 2, 4, 5];
        $description = $this->describe([1, 2]);

        self::assertSame('files', $description['mode']);
        self::assertSame([1, 2], $description['files']['resolution']['shown']['ids']);
        self::assertSame(['/media/Series/Show'], $description['folders']['folders']);
        self::assertSame(4, $description['folders']['resolution']['all']['count'] ?? null);
    }

    /** A selection whose every file the filters hide has nothing for Files to act on. */
    public function testFilesSaysWhyWhenTheFiltersHideEveryFile(): void
    {
        $this->shown = [4];
        $description = $this->describe([], ['/media/Series/Show']);

        self::assertSame('The filters hide every file in this selection.', $description['files']['reason']);
        self::assertSame('folders', $description['mode']);
    }

    /** A folder whose files resolve to nothing opens on Folders, which says so in its own words. */
    public function testAFolderWithNoFileInTheLibraryOpensOnFoldersAndSaysWhy(): void
    {
        $description = $this->describe([], ['/media/Series/Show/Extras']);

        self::assertSame('folders', $description['mode']);
        self::assertSame(0, $description['folders']['resolution']['all']['count'] ?? null);
        self::assertSame('No file in this folder is in the library.', $description['folders']['reason']);
        self::assertSame('No file in this selection is in the library.', $description['files']['reason']);
        self::assertSame('No file in these folders is in the library.', $this->describe([], ['/media/Series/Show/Extras', '/media/Series/Show/Extras 2'])['folders']['reason']);
    }

    public function testATitleSelectionOpensOnTitlesAndStandsForItsLiveFiles(): void
    {
        $description = $this->describe([], [], [7]);

        self::assertSame('titles', $description['mode']);
        self::assertSame(3, $description['files']['resolution']['all']['count']);
        self::assertSame(3, $description['titles']['titles'][0]['selectedCount']);
    }

    /**
     * Titles names every file its button trashes under the title that holds it, grouped by
     * folder like the other modes, and marks the files the table's filters hide.
     */
    public function testTitlesListsEachTitlesFilesByFolderWithTheHiddenOnesMarked(): void
    {
        $this->shown = [1, 4, 5];
        $description = $this->describe([1, 4], mode: 'titles');

        self::assertSame(['Film', 'Show'], array_column($description['titles']['titles'], 'name'));
        self::assertSame(
            [['folder' => '/media/Movies/Film', 'files' => [['name' => 'Film.mkv', 'hidden' => false]]]],
            $description['titles']['titles'][0]['groups'],
        );
        self::assertSame([
            ['folder' => '/media/Series/Show', 'files' => [['name' => 'E1.mkv', 'hidden' => false], ['name' => 'E2.mkv', 'hidden' => true]]],
            ['folder' => '/media/Series/Show/Season 02', 'files' => [['name' => 'E3.mkv', 'hidden' => true]]],
        ], $description['titles']['titles'][1]['groups']);
        self::assertSame(0, $description['titles']['more']);
    }

    /** A title selection resolves its files once and lists them the same way. */
    public function testATitleSelectionListsItsFilesByFolder(): void
    {
        $this->shown = [2];
        $description = $this->describe([], [], [7]);

        self::assertSame(['E1.mkv', 'E2.mkv'], array_column($description['titles']['titles'][0]['groups'][0]['files'], 'name'));
        self::assertSame([true, false], array_column($description['titles']['titles'][0]['groups'][0]['files'], 'hidden'));
        self::assertSame('E3.mkv', $description['titles']['titles'][0]['groups'][1]['files'][0]['name']);
    }

    public function testATitleWithNoLiveFileIsLeftOutAndTitlesSaysWhy(): void
    {
        $description = $this->describe([5], [], [9]);

        self::assertSame([], $description['titles']['titles']);
        self::assertSame('No file in this selection belongs to a title.', $description['titles']['reason']);
        self::assertSame('files', $description['mode']);
    }

    public function testTheAskedForModeWinsWhenItCanRunAndFallsBackWhenItCannot(): void
    {
        self::assertSame('titles', $this->describe([1], mode: 'Titles ')['mode']);
        self::assertSame('folders', $this->describe([1], mode: 'folders')['mode']);
        self::assertSame('files', $this->describe([5], mode: 'titles')['mode']);
        self::assertSame('files', $this->describe([1], mode: 'everything')['mode']);
    }

    public function testTheModeSwitchNamesWhatEachModeCovers(): void
    {
        $switch = SelectionTrashDialog::modeSwitch($this->describe([1, 4]));

        self::assertSame('files', $switch['mode']);
        self::assertSame(['files', 'folders', 'titles'], array_column($switch['options'], 'value'));
        self::assertSame(['2 files', '2 folders', '2 titles'], array_column($switch['options'], 'sourceLabel'));
        self::assertSame([true, true, true], array_column($switch['options'], 'enabled'));

        $single = SelectionTrashDialog::modeSwitch($this->describe([2]));
        self::assertSame(['1 file', 'Show', 'Show'], array_column($single['options'], 'sourceLabel'));
    }

    public function testTheModeSwitchCarriesARefusedModesReason(): void
    {
        $switch = SelectionTrashDialog::modeSwitch($this->describe([5]));

        self::assertSame([true, false, false], array_column($switch['options'], 'enabled'));
        self::assertSame('No file in this selection belongs to a title.', $switch['options'][2]['reason']);
    }

    public function testNormalizeModeKnowsOnlyTheThreeModes(): void
    {
        self::assertSame('folders', SelectionTrashDialog::normalizeMode(' FOLDERS '));
        self::assertSame('', SelectionTrashDialog::normalizeMode('trash'));
    }

    /**
     * @param list<int> $files
     * @param list<string> $folders
     * @param list<int> $titles
     * @return Description
     */
    private function describe(array $files, array $folders = [], array $titles = [], string $mode = ''): array
    {
        $result = $this->dialog()->describe(new Request('GET', '/partials/ctx-dialog/trash'), $files, $folders, $titles, $mode, false);
        self::assertTrue($result->isSuccess(), $result->getMessage());
        return $result->getValue();
    }

    private function dialog(): SelectionTrashDialog
    {
        $browser = $this->createStub(MediaTableService::class);
        $browser->method('fetchSelectionIds')->willReturnCallback(function (Request $request, array $fileIds, array $folders): Result {
            $this->asked[] = [Cast::toPositiveIntList($fileIds), array_values(array_map(Cast::toString(...), $folders))];
            return Result::successWithArray($this->shown);
        });
        $scope = $this->createStub(MediaFileScopeRepository::class);
        $scope->method('streamLiveFilesByIds')->willReturnCallback(static function (array $ids, callable $onFile): bool {
            foreach ($ids as $id) {
                if (is_int($id) && isset(self::PATHS[$id])) {
                    $onFile($id, self::PATHS[$id]);
                }
            }
            return true;
        });
        $scope->method('streamLiveFilesByFolderPaths')->willReturnCallback(static function (array $folders, callable $onFile): bool {
            foreach (self::PATHS as $id => $path) {
                foreach ($folders as $folder) {
                    if (is_string($folder) && str_starts_with($path, $folder . '/')) {
                        $onFile($id, $path);
                        break;
                    }
                }
            }
            return true;
        });

        $files = $this->createStub(MediaFileRepository::class);
        $files->method('collectTitleIdsForFiles')->willReturnCallback(static function (array $ids): Result {
            $titleIds = [];
            foreach ($ids as $id) {
                if (is_int($id) && isset(self::TITLE_OF[$id])) {
                    $titleIds[self::TITLE_OF[$id]] = true;
                }
            }
            return Result::successWithArray(array_keys($titleIds));
        });
        $files->method('findLiveFileIdsByTitleIds')->willReturnCallback(static fn(array $titleIds): Result => Result::successWithArray(array_keys(array_filter(
            self::TITLE_OF,
            static fn(int $titleId): bool => in_array($titleId, $titleIds, true),
        ))));
        $identity = $this->createStub(MediaIdentityRepository::class);
        $identity->method('findTitleNamesByIds')->willReturnCallback(static fn(array $ids): Result => Result::successWithArray(
            array_filter(self::TITLES, static fn(int $id): bool => in_array($id, $ids, true), ARRAY_FILTER_USE_KEY),
        ));
        $titlePaths = $this->createStub(TitlePathResolver::class);
        $titlePaths->method('isTitleOrBelowPath')->willReturnCallback(static fn(string $path): bool => str_starts_with($path, '/media/Series/Show') || str_starts_with($path, '/media/Movies/Film'));
        $titlePaths->method('getTitlePath')->willReturnArgument(0);
        $mediaServers = $this->createStub(MediaServerNotifyOptionsResolver::class);
        $mediaServers->method('resolve')->willReturn(['names' => [], 'reason' => 'No media server.']);

        $resultHandler = $this->createStub(ResultHandler::class);
        $counter = new UntrackedFileCounter(
            $scope,
            $this->createStub(UnreachableRootGuard::class),
            $this->createStub(MonotonicClock::class),
            $this->createStub(\App\Config\Registry\LibraryRegistry::class),
        );

        $managers = new MediaManagerUpdateOptionsResolver(
            new ServarrPathContexts($this->createStub(ServarrContextProcessor::class)),
            $titlePaths,
            new MediaManagerFileRenamers([]),
        );

        return new SelectionTrashDialog(
            new SelectionTrashResolver($browser, $scope, $counter, $resultHandler),
            $files,
            $identity,
            $titlePaths,
            $managers,
            new AskConnectionsOptionsResolver($managers, $mediaServers),
        );
    }
}
