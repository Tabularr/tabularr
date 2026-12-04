<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Access;

use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Library\Access\LibraryPathGuard;
use App\Library\Libraries\LibraryRepository;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The folders a launch runs on when a person chose every folder of one parent, such as with
 * Select All in the folder picker of the Run Task dialog. A run on the parent finds the same
 * files much faster than a run on thousands of its folders, so the parent takes their place, but
 * only when the parent holds nothing else at all, because a run on the parent would also take
 * whatever else it holds.
 */
final class LibraryPathGuardWholeFoldersTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $library;

    protected function setUp(): void
    {
        $this->library = $this->createTemporaryDirectory('whole_folders') . '/whole_folders/Series';
        foreach (['Alpha/Season 01', 'Alpha/Season 02', 'Beta/Season 01', 'Beta/Season 02', 'Gamma'] as $folder) {
            mkdir($this->library . '/' . $folder, 0777, true);
        }
    }

    private function guard(?string $root = null): LibraryPathGuard
    {
        $repository = self::createStub(LibraryRepository::class);
        $repository->method('listPathStrings')->willReturn(Result::successWithArray([$root ?? $this->library]));

        return new LibraryPathGuard($repository, self::createStub(LoggerInterface::class), self::createStub(ResultHandler::class));
    }

    /**
     * @param list<string> $folders
     * @return list<string>
     */
    private function under(array $folders): array
    {
        return array_map(fn(string $folder): string => $this->library . '/' . $folder, $folders);
    }

    public function testEveryFolderOfAParentBecomesTheParent(): void
    {
        self::assertSame(
            $this->under(['Alpha', 'Beta/Season 01']),
            $this->guard()->wholeParentFolders($this->under(['Alpha/Season 01', 'Alpha/Season 02', 'Beta/Season 01']), intoRoots: true),
        );
    }

    /** Every show of a library becomes the library's folder, through the shows' own folders. */
    public function testTheParentsBecomeTheirParentInTurn(): void
    {
        self::assertSame(
            [$this->library],
            $this->guard()->wholeParentFolders($this->under(['Alpha/Season 01', 'Alpha/Season 02', 'Beta', 'Gamma']), intoRoots: true),
        );
    }

    /**
     * A folder that is the only one its parent holds stays itself, because a run on the parent
     * finds the same files no faster and a scan of the parent would read more than was asked,
     * such as the library's folder when it holds one show.
     */
    public function testALoneFolderStaysItself(): void
    {
        mkdir($this->library . '/Gamma/Specials');
        $chosen = $this->under(['Gamma/Specials']);

        self::assertSame($chosen, $this->guard()->wholeParentFolders($chosen, intoRoots: true));
    }

    /** A lone folder stops the climb, so two seasons of a library's one show become the show. */
    public function testALoneFolderStopsTheClimb(): void
    {
        $library = $this->createTemporaryDirectory('lone_show') . '/lone_show/Series';
        mkdir($library . '/Alpha/Season 01', 0777, true);
        mkdir($library . '/Alpha/Season 02', 0777, true);

        self::assertSame(
            [$library . '/Alpha'],
            $this->guard($library)->wholeParentFolders([$library . '/Alpha/Season 01', $library . '/Alpha/Season 02'], intoRoots: true),
        );
    }

    public function testAFolderLeftOutKeepsTheFoldersAsChosen(): void
    {
        $chosen = $this->under(['Alpha', 'Beta']);

        self::assertSame($chosen, $this->guard()->wholeParentFolders($chosen, intoRoots: true));
    }

    /** A file of the parent's own, a hidden one included, would join a run on the parent. */
    public function testAFileOfTheParentsOwnKeepsTheFoldersAsChosen(): void
    {
        touch($this->library . '/Alpha/.DS_Store');
        $chosen = $this->under(['Alpha/Season 01', 'Alpha/Season 02']);

        self::assertSame($chosen, $this->guard()->wholeParentFolders($chosen, intoRoots: true));
    }

    /** The picker hides a dot folder, which a run on the parent could still walk. */
    public function testAHiddenFolderOfTheParentKeepsTheFoldersAsChosen(): void
    {
        mkdir($this->library . '/Alpha/.hack SIGN');
        $chosen = $this->under(['Alpha/Season 01', 'Alpha/Season 02']);

        self::assertSame($chosen, $this->guard()->wholeParentFolders($chosen, intoRoots: true));
    }

    /**
     * Tabularr's own trash and output folders and a NAS's own folders are in the parent of most
     * libraries a task has run on, and no run reads one, so a run on the parent still finds only
     * the files of the chosen folders.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('foldersNoRunReads')]
    public function testAFolderNoRunReadsDoesNotKeepTheParentFromStandingIn(string $folder): void
    {
        mkdir($this->library . '/' . $folder);

        self::assertSame(
            [$this->library],
            $this->guard()->wholeParentFolders($this->under(['Alpha', 'Beta', 'Gamma']), intoRoots: true),
        );
    }

    /** @return iterable<string, array{string}> */
    public static function foldersNoRunReads(): iterable
    {
        yield 'the trash of the library' => ['.trash'];
        yield 'the output folder of a task' => ['.tmp'];
        yield 'the recycle bin of a NAS' => ['#recycle'];
        yield 'the thumbnails of a NAS' => ['@eaDir'];
    }

    /** A trash folder chosen with every other folder goes into the parent with them, as it did before. */
    public function testAChosenTrashFolderGoesIntoTheParentWithTheOthers(): void
    {
        mkdir($this->library . '/.trash');

        self::assertSame(
            [$this->library],
            $this->guard()->wholeParentFolders($this->under(['Alpha', 'Beta', 'Gamma', '.trash']), intoRoots: true),
        );
    }

    /** A task that takes files out of the library is refused a library's folder, so it never gets one this way. */
    public function testALibrarysFolderIsTakenOnlyWhereTheLaunchAllowsIt(): void
    {
        $shows = $this->under(['Alpha', 'Beta', 'Gamma']);

        self::assertSame($shows, $this->guard()->wholeParentFolders($shows, intoRoots: false));
        self::assertSame([$this->library], $this->guard()->wholeParentFolders($shows, intoRoots: true));
    }

    /** Folders that are libraries of their own never become the folder above them, which no library holds. */
    public function testNoFolderAboveALibraryIsTaken(): void
    {
        $chosen = [$this->library];

        self::assertSame($chosen, $this->guard()->wholeParentFolders($chosen, intoRoots: true));
    }

    public function testAFolderThatCannotBeListedKeepsTheFoldersAsChosen(): void
    {
        $chosen = [$this->library . '/Gone/Season 01'];

        self::assertSame($chosen, $this->guard()->wholeParentFolders($chosen, intoRoots: true));
    }

    public function testTheOrderOfTheOtherFoldersIsKept(): void
    {
        self::assertSame(
            $this->under(['Gamma', 'Alpha', 'Beta/Season 01']),
            $this->guard()->wholeParentFolders($this->under(['Gamma', 'Alpha/Season 02', 'Beta/Season 01', 'Alpha/Season 01']), intoRoots: true),
        );
    }

    public function testAFolderChosenTwiceOrWithATrailingSlashCountsOnce(): void
    {
        self::assertSame(
            $this->under(['Alpha']),
            $this->guard()->wholeParentFolders([...$this->under(['Alpha/Season 01', 'Alpha/Season 02']), $this->library . '/Alpha/Season 01/'], intoRoots: true),
        );
    }
}
