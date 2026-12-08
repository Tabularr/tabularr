<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Services;

use App\Config\SettingsRegistry;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Library\Libraries\TitleFolderEvidence;
use App\Library\Libraries\TitleFolderFinding;
use App\Library\Libraries\TitleFolderSignal;
use App\Library\Libraries\TopLevelFolderRepository;
use App\Web\Services\TitleFolderList;
use App\Web\Services\TitleFolderListPage;
use App\Web\Services\TitleFolderRow;
use PHPUnit\Framework\TestCase;
use Tests\Support\Files\InstrumentedRootGuard;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The folders the title folder exceptions list shows: the union of the disk, the index and
 * the exceptions, with a stat only for a name the index has never seen, and the suggestions
 * the indexed media gives.
 */
final class TitleFolderListTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $root = '';

    private InstrumentedRootGuard $guard;

    /** @var array{folders: list<string>, files: list<string>} */
    private array $indexed = ['folders' => [], 'files' => []];

    /** @var Result<list<string>>|null the media folders the index answers with, null for none */
    private ?Result $mediaDirectories = null;

    /** @var array<string, TitleFolderFinding> the folders a signal places, by on-disk key */
    private array $findings = [];

    protected function setUp(): void
    {
        $this->root = str_replace('\\', '/', $this->createTemporaryDirectory('title-folder-list'));
        $this->guard = new InstrumentedRootGuard();
    }

    /** The Changed view holds the exceptions alone, and a folder gone from disk says so. */
    public function testTheChangedViewListsTheExceptionsAlone(): void
    {
        mkdir($this->root . '/Kids');
        mkdir($this->root . '/Show');
        $this->indexed = ['folders' => ['Kids', 'Show'], 'files' => []];

        $page = $this->page(['Kids' => 1, 'Collections' => 2], TitleFolderList::VIEW_CHANGED);

        self::assertEquals([
            new TitleFolderRow('Collections', 2, false),
            new TitleFolderRow('Kids', 1, true),
        ], $page->rows);
    }

    /**
     * The All view joins the three sources, one row per folder. A system folder and a loose
     * file are left out, and a folder only the disk knows is found by its stat.
     */
    public function testTheAllViewIsTheUnionOfDiskIndexAndExceptions(): void
    {
        foreach (['Kids', 'Show', 'New Show', '@eaDir'] as $folder) {
            mkdir($this->root . '/' . $folder);
        }
        touch($this->root . '/loose.mkv');
        touch($this->root . '/unindexed.txt');
        $this->indexed = ['folders' => ['Kids', 'Show', 'Gone Show'], 'files' => ['loose.mkv']];

        $page = $this->page(['Kids' => 1, 'Missing' => 0], TitleFolderList::VIEW_ALL);

        self::assertEquals([
            new TitleFolderRow('Gone Show', null, false),
            new TitleFolderRow('Kids', 1, true),
            new TitleFolderRow('Missing', 0, false),
            new TitleFolderRow('New Show', null, true),
            new TitleFolderRow('Show', null, true),
        ], $page->rows);
    }

    /**
     * Only a name the index has never seen is stat'ed, because a stat per entry over SMB cost
     * 9 s for a folder of 4,169 entries. The root and its listing are the other probes.
     */
    public function testANameTheIndexKnowsIsNeverStatted(): void
    {
        foreach (['A', 'B', 'C', 'New'] as $folder) {
            mkdir($this->root . '/' . $folder);
        }
        touch($this->root . '/loose.mkv');
        $this->indexed = ['folders' => ['A', 'B', 'C'], 'files' => ['loose.mkv']];

        $this->page([], TitleFolderList::VIEW_ALL);

        self::assertSame(3, $this->guard->probes, 'the root, its listing and New');
    }

    /**
     * A path never scanned stats only up to the limit, and past it a name with a known file
     * extension is taken for a file and any other name for a folder.
     */
    public function testAnUnscannedPathStatsUpToTheLimit(): void
    {
        $limit = SettingsRegistry::TITLE_FOLDER_EXCEPTIONS_STAT_LIMIT;
        for ($i = 1; $i <= $limit; $i++) {
            mkdir(sprintf('%s/A %03d', $this->root, $i));
        }
        mkdir($this->root . '/Z Folder');
        touch($this->root . '/Z loose.mkv');

        $page = $this->page([], TitleFolderList::VIEW_ALL, 'Z');

        self::assertSame($limit + 2, $this->guard->probes, 'the root, its listing and the first names up to the limit');
        self::assertEquals([new TitleFolderRow('Z Folder', null, true)], $page->rows);
    }

    /** A share that is not answering is not listed, and every row reads as not checked. */
    public function testAnUnreachableShareLeavesEveryRowUnchecked(): void
    {
        mkdir($this->root . '/Unindexed');
        $this->indexed = ['folders' => ['Show'], 'files' => []];
        $this->guard->stopAnsweringFor($this->root);
        $this->guard->directoryExists($this->root);

        $page = $this->page(['Kids' => 1], TitleFolderList::VIEW_ALL);

        self::assertEquals([
            new TitleFolderRow('Kids', 1, null),
            new TitleFolderRow('Show', null, null),
        ], $page->rows);
    }

    /** The search folds case, and the rows sort as names, so Show 2 comes before Show 10. */
    public function testTheSearchFiltersAndTheRowsSortNaturally(): void
    {
        $this->indexed = ['folders' => ['Show 10', 'show 2', 'Other'], 'files' => []];

        $page = $this->page([], TitleFolderList::VIEW_ALL, 'SHOW');

        self::assertSame(['show 2', 'Show 10'], array_map(static fn(TitleFolderRow $row): string => $row->folder, $page->rows));
    }

    /**
     * The Changed view lists a suggested folder beside the exceptions. A suggested folder holds
     * indexed media, so it is not checked on disk, and every row carries its suggestion.
     */
    public function testTheChangedViewAddsTheSuggestedFolders(): void
    {
        mkdir($this->root . '/Collections');
        $this->mediaDirectories = Result::successWithArray([
            'Show/Season 1',
            'Kids/Kid One/Season 1',
            'Kids/Kid Two/Season 1',
            'Collections/Star Wars/A New Hope (1977)',
            'Collections/Star Wars/Empire (1980)',
            'Collections/Alien/Alien (1979)',
            'Collections/Alien/Aliens (1986)',
        ]);

        $page = $this->page(['Collections' => 1], TitleFolderList::VIEW_CHANGED);

        self::assertEquals([
            new TitleFolderRow('Collections', 1, true, 2),
            new TitleFolderRow('Kids', null, null, 1),
        ], $page->rows);
    }

    /** The All view carries each row's suggestion, and a folder with none carries null. */
    public function testTheAllViewCarriesTheSuggestions(): void
    {
        mkdir($this->root . '/Kids');
        mkdir($this->root . '/Show');
        $this->indexed = ['folders' => ['Kids', 'Show'], 'files' => []];
        $this->mediaDirectories = Result::successWithArray(['Show/Season 1', 'Kids/Kid One', 'Kids/Kid Two']);

        $page = $this->page([], TitleFolderList::VIEW_ALL);

        self::assertEquals([
            new TitleFolderRow('Kids', null, true, 1),
            new TitleFolderRow('Show', null, true),
        ], $page->rows);
    }

    /** The suggestion follows the Title Folders setting the dialog holds, unsaved. */
    public function testASuggestionEqualToThePathSettingIsNoSuggestion(): void
    {
        $this->mediaDirectories = Result::successWithArray(['Kids/Kid One', 'Kids/Kid Two', 'Show/Season 1']);

        $page = $this->page([], TitleFolderList::VIEW_CHANGED, titleDepth: 2);

        self::assertEquals([new TitleFolderRow('Show', null, null, 0)], $page->rows);
    }

    /**
     * A signal suggests its folder with the reason, and wins over the folder's media for the
     * same folder. A signal equal to the Title Folders value suggests nothing, even where the
     * media would.
     */
    public function testASignalSuggestsWithItsReasonAndWinsOverTheMedia(): void
    {
        $this->mediaDirectories = Result::successWithArray(['Kids/Kid One/Season 1', 'Kids/Kid Two/Season 1', 'Movies/A', 'Movies/B']);
        // Keyed as the evidence keys them, which folds case only on Windows and macOS.
        $this->findings = [
            \App\Core\Utils\PathNormalizer::onDiskKey('Kids') => new TitleFolderFinding($this->root, 'Kids', 2, TitleFolderSignal::RootFolder, 'Sonarr', 'series'),
            \App\Core\Utils\PathNormalizer::onDiskKey('Shows') => new TitleFolderFinding($this->root, 'Shows', 1, TitleFolderSignal::FolderIds, 'A {tvdb-1}'),
            \App\Core\Utils\PathNormalizer::onDiskKey('Movies') => new TitleFolderFinding($this->root, 'Movies', 0, TitleFolderSignal::RootFolder, 'Radarr', 'movies'),
        ];

        $page = $this->page([], TitleFolderList::VIEW_CHANGED);

        self::assertEquals([
            new TitleFolderRow('Kids', null, null, 2, 'Sonarr keeps series in it.'),
            new TitleFolderRow('Shows', null, null, 1, 'Its subfolders carry IDs, such as A {tvdb-1}.'),
        ], $page->rows);
    }

    /** A failed read of the media folders suggests nothing and still lists the exceptions. */
    public function testAFailedSuggestionReadStillListsTheExceptions(): void
    {
        $this->mediaDirectories = Result::databaseFailure('locked');

        $page = $this->page(['Kids' => 1], TitleFolderList::VIEW_CHANGED);

        self::assertEquals([new TitleFolderRow('Kids', 1, false)], $page->rows);
    }

    /** The search applies to the All view, and the Changed view lists every exception. */
    public function testTheChangedViewIgnoresTheSearch(): void
    {
        $page = $this->page(['Kids' => 1], TitleFolderList::VIEW_CHANGED, 'nothing matches');

        self::assertCount(1, $page->rows);
    }

    /** A page past the last is the last page. */
    public function testPagesAreCutAtThePageSize(): void
    {
        $perPage = SettingsRegistry::TITLE_FOLDER_EXCEPTIONS_PAGE_SIZE;
        $folders = [];
        for ($i = 1; $i <= $perPage + 3; $i++) {
            $folders[] = sprintf('Show %03d', $i);
        }
        $this->indexed = ['folders' => $folders, 'files' => []];

        $page = $this->page([], TitleFolderList::VIEW_ALL, '', 9);

        self::assertSame([2, $perPage + 3, 2], [$page->page, $page->total, $page->totalPages()]);
        self::assertSame(['Show 051', 'Show 052', 'Show 053'], array_map(static fn(TitleFolderRow $row): string => $row->folder, $page->rows));
    }

    public function testABlankPathIsRefused(): void
    {
        self::assertTrue($this->service()->page('', 1, [], TitleFolderList::VIEW_ALL, '', 1)->isFailure());
    }

    /**
     * @param array<string, int> $exceptions
     */
    private function page(array $exceptions, string $view, string $search = '', int $page = 1, int $titleDepth = 1): TitleFolderListPage
    {
        $result = $this->service()->page($this->root, $titleDepth, $exceptions, $view, $search, $page);
        self::assertTrue($result->isSuccess(), $result->getMessage());

        return $result->getValue();
    }

    private function service(): TitleFolderList
    {
        $repository = self::createStub(TopLevelFolderRepository::class);
        $repository->method('namesUnder')->willReturnCallback(fn(): Result => Result::successWithArray($this->indexed));
        $repository->method('mediaDirectoriesUnder')->willReturnCallback(fn(): Result => $this->mediaDirectories ?? Result::successWithArray([]));

        $evidence = self::createStub(TitleFolderEvidence::class);
        $evidence->method('forPath')->willReturnCallback(fn(): array => $this->findings);

        return new TitleFolderList($repository, $evidence, $this->guard, self::createStub(ResultHandler::class));
    }
}
