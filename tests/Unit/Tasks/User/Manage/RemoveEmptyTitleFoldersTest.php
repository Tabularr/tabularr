<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\User\Manage;

use App\Config\Cli\RunOptions;
use App\Config\Config;
use App\Config\Model\LibraryPath;
use App\Config\Model\MountMap;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\MountMapResolver;
use App\Core\Utils\ResultHandler;
use App\Library\Paths\MediaTypeClassifier;
use App\Library\Paths\TitlePathResolver;
use App\MediaServer\Notify\LibraryChangeBroadcaster;
use App\Tasks\Batch\Progress\NullBatchProgressListener;
use App\Tasks\User\Manage\RemoveEmptyTitleFolders;
use PHPUnit\Framework\TestCase;
use Tests\Support\Config\FixedLibraryRegistry;
use Tests\Support\Tasks\TaskKeys;
use Tests\Support\Temp\CreatesTemporaryDirectories;

final class RemoveEmptyTitleFoldersTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $series;
    private string $movies;

    protected function setUp(): void
    {
        $root = str_replace('\\', '/', $this->createTemporaryDirectory(TaskKeys::of(RemoveEmptyTitleFolders::class)));
        $this->series = $root . '/tv';
        $this->movies = $root . '/movies';
        mkdir($this->series, 0777, true);
        mkdir($this->movies, 0777, true);
    }

    /** An empty title goes whole, a series that holds files loses only its empty seasons, and a folder with any other file stays. */
    public function testAnEmptyTitleGoesWholeAndAFilledSeriesLosesOnlyItsEmptySeasons(): void
    {
        $this->folder('/tv/Carnivale (2003)/Season 01');
        $this->file('/tv/Carnivale (2003)/Thumbs.db');
        $this->file('/tv/Carnivale (2003)/Season 01/.DS_Store');
        $this->file('/tv/Carnivale (2003)/Season 01/._Carnivale (2003) - S01E01.mkv');
        $this->file('/tv/Carnivale (2003)/@eaDir/poster.jpg@SynoEAStream');
        $this->file('/tv/Firefly (2002)/Season 01/Firefly (2002) - S01E01.mkv');
        $this->folder('/tv/Firefly (2002)/Season 02');
        $this->file('/tv/Deadwood (2004)/poster.jpg');
        $this->folder('/tv/Deadwood (2004)/Season 01');
        $this->aged();

        $task = $this->task([$this->series]);
        $listed = $task->provideFiles(new NullBatchProgressListener(), null);

        self::assertSame([
            $this->series . '/Carnivale (2003)',
            $this->series . '/Deadwood (2004)/Season 01',
            $this->series . '/Firefly (2002)/Season 02',
        ], $listed);
        foreach ($listed as $folder) {
            $settled = $task->settlePath($folder);
            self::assertTrue($settled?->changed, $folder . ' is removed.');
            self::assertSame([], array_column($settled->report->details ?? [], 'text'), 'The summary says the folder was empty.');
        }
        self::assertDirectoryDoesNotExist($this->series . '/Carnivale (2003)');
        self::assertDirectoryDoesNotExist($this->series . '/Firefly (2002)/Season 02');
        self::assertFileExists($this->series . '/Firefly (2002)/Season 01/Firefly (2002) - S01E01.mkv');
        self::assertFileExists($this->series . '/Deadwood (2004)/poster.jpg');
    }

    public function testADryRunRemovesNothing(): void
    {
        $this->folder('/tv/Carnivale (2003)/Season 01');
        $this->aged();
        $task = $this->task([$this->series], dryRun: true);

        $outcome = $task->settlePath($task->provideFiles(new NullBatchProgressListener(), null)[0]);

        self::assertTrue($outcome?->wouldChange);
        self::assertFalse($outcome->changed);
        self::assertDirectoryExists($this->series . '/Carnivale (2003)/Season 01');
    }

    public function testAFolderThatGotAFileSinceTheRunListedItStays(): void
    {
        $this->folder('/tv/Carnivale (2003)');
        $this->aged();
        $task = $this->task([$this->series]);
        $listed = $task->provideFiles(new NullBatchProgressListener(), null);
        $this->file('/tv/Carnivale (2003)/Carnivale (2003) - S01E01.mkv');

        $outcome = $task->settlePath($listed[0]);

        self::assertTrue($outcome?->isSkipped());
        self::assertSame('The folder holds a file now', $outcome->report?->summary);
        self::assertFileExists($this->series . '/Carnivale (2003)/Carnivale (2003) - S01E01.mkv');
    }

    /** A folder made a moment ago may be about to get a file, as Sonarr makes a season folder just before it moves an episode in. */
    public function testAFolderChangedInTheLastTwoMinutesStaysWhileSkipFilesInUseIsOn(): void
    {
        $this->folder('/tv/Carnivale (2003)/Season 02');

        $held = $this->task([$this->series]);
        $outcome = $held->settlePath($held->provideFiles(new NullBatchProgressListener(), null)[0]);
        self::assertTrue($outcome?->isSkipped());
        self::assertSame('The folder changed in the last two minutes', $outcome->report?->summary);
        self::assertDirectoryExists($this->series . '/Carnivale (2003)');

        $free = $this->task([$this->series], checkFileUse: false);
        self::assertTrue($free->settlePath($free->provideFiles(new NullBatchProgressListener(), null)[0])?->changed);
        self::assertDirectoryDoesNotExist($this->series . '/Carnivale (2003)');
    }

    /** A library's folder and a folder between it and its titles hold no title, so neither goes, empty or not. */
    public function testALibraryFolderAndAFolderAboveTheTitlesNeverGo(): void
    {
        $this->folder('/movies/HD');
        $this->folder('/movies/SD/Heat (1995)');
        $this->aged();

        $listed = $this->task([$this->movies, $this->series])->provideFiles(new NullBatchProgressListener(), null);

        self::assertSame([$this->movies . '/SD/Heat (1995)'], $listed);
    }

    /** Only a series has season folders, so a movie folder that holds its movie keeps a folder of that name. */
    public function testAMovieFolderKeepsAnEmptyFolderNamedLikeASeason(): void
    {
        $this->file('/movies/SD/Heat (1995)/Heat (1995).mkv');
        $this->folder('/movies/SD/Heat (1995)/Season 1');
        $this->aged();

        self::assertSame([], $this->task([$this->movies])->provideFiles(new NullBatchProgressListener(), null));
    }

    /** A trigger names a file, and the task looks at the season folder and the title folder it was in. */
    public function testAFileOfTheRunNamesItsSeasonFolderAndItsTitleFolder(): void
    {
        $this->file('/tv/Firefly (2002)/Season 01/Firefly (2002) - S01E01.mkv');
        $this->folder('/tv/Firefly (2002)/Season 02');
        $this->folder('/tv/Carnivale (2003)/Season 01');
        $this->aged();

        $listed = $this->task([], files: [
            $this->series . '/Firefly (2002)/Season 02/Firefly (2002) - S02E01.mkv',
            $this->series . '/Carnivale (2003)/Season 01/Carnivale (2003) - S01E01.mkv',
        ])->provideFiles(new NullBatchProgressListener(), null);

        self::assertSame([$this->series . '/Firefly (2002)/Season 02', $this->series . '/Carnivale (2003)'], $listed);
    }

    /** The media servers get a library scan of each removed folder's place, and no media manager is asked, because one would make the folder again. */
    public function testOnlyTheMediaServersAreAskedAfterTheRun(): void
    {
        $this->folder('/tv/Carnivale (2003)');
        $this->aged();
        $broadcaster = $this->createMock(LibraryChangeBroadcaster::class);
        $broadcaster->expects(self::once())->method('afterDelete')->with([$this->series . '/Carnivale (2003)'], false, true, []);
        $task = $this->task([$this->series], broadcaster: $broadcaster);

        $task->settlePath($task->provideFiles(new NullBatchProgressListener(), null)[0]);
        $task->afterRun();
    }

    public function testAPathTheRunDidNotListIsLeftToTheRun(): void
    {
        self::assertNull($this->task([$this->series])->settlePath($this->series . '/Elsewhere'));
    }

    /**
     * @param list<string> $directories
     * @param list<string> $files
     */
    private function task(array $directories, bool $dryRun = false, bool $checkFileUse = true, array $files = [], ?LibraryChangeBroadcaster $broadcaster = null): RemoveEmptyTitleFolders
    {
        $runOptions = self::createStub(RunOptions::class);
        $runOptions->method('isDryRun')->willReturn($dryRun);
        $runOptions->method('isCheckFileUse')->willReturn($checkFileUse);
        $runOptions->method('isRunAll')->willReturn(false);
        $runOptions->method('getDirectories')->willReturn($directories);
        $runOptions->method('getFiles')->willReturn($files);
        $runOptions->method('isAskConnectionsToRescan')->willReturn(true);
        $config = self::createStub(Config::class);
        $config->method('runOptions')->willReturn($runOptions);
        $config->method('getMountMap')->willReturn(new MountMap([]));
        $registry = FixedLibraryRegistry::withPaths([
            new LibraryPath($this->series, 'series', 1, null, false),
            new LibraryPath($this->movies, 'movie', 2, null, false),
        ]);
        $logger = self::createStub(LoggerInterface::class);

        return new RemoveEmptyTitleFolders(
            $config,
            $logger,
            self::createStub(ResultHandler::class),
            $registry,
            new TitlePathResolver($registry, new MountMapResolver($config, $logger)),
            new MediaTypeClassifier($registry),
            $broadcaster ?? self::createStub(LibraryChangeBroadcaster::class),
        );
    }

    private function folder(string $below): void
    {
        $path = dirname($this->series) . $below;
        if (!is_dir($path)) {
            mkdir($path, 0777, true);
        }
    }

    private function file(string $below): void
    {
        $this->folder(dirname($below));
        file_put_contents(dirname($this->series) . $below, 'x');
    }

    /** Gives every folder of the tree a modified time ten minutes back, as a folder nobody touched lately has. */
    private function aged(): void
    {
        $walk = function (string $folder) use (&$walk): void {
            foreach (scandir($folder) ?: [] as $entry) {
                if ($entry !== '.' && $entry !== '..' && is_dir($folder . '/' . $entry)) {
                    $walk($folder . '/' . $entry);
                }
            }
            touch($folder, time() - 600);
        };
        $walk(dirname($this->series));
    }
}
