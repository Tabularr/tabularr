<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\User\Manage;

use App\Config\Cli\RunOptions;
use App\Config\Config;
use App\Config\Model\LibraryPath;
use App\Config\Model\MountMap;
use App\Config\Model\NamingFormat;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\MountMapResolver;
use App\Core\Utils\ResultHandler;
use App\Library\Extensions\ExtensionGroupDefaults;
use App\Library\Factories\EpisodeParserFactory;
use App\Library\Factories\LibraryOptionsFactory;
use App\Library\Paths\MediaTypeClassifier;
use App\Library\Paths\TitlePathResolver;
use App\Library\Rename\NamingFormats;
use App\Library\Rename\SidecarFiles;
use App\Library\Rename\TemplateContextSource;
use App\Library\Scanner\SeriesEntryParser;
use App\Library\ValueObjects\LibraryScanOptions;
use App\MediaManager\FileRecords\RenamedFilePlace;
use App\MediaManager\MediaManagerPathContext;
use App\MediaManager\MediaManagerPathContexts;
use App\MediaManager\MediaManagerSeasonFolderSource;
use App\MediaManager\MediaManagerSeasonFolderSources;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\Tasks\Batch\Models\BatchContext;
use App\Tasks\Batch\Results\ProcessOutcome;
use App\Tasks\Contracts\Task;
use App\Tasks\Jobs\TaskJobLifecycleRepository;
use App\Tasks\Results\TaskResultRecorder;
use App\Tasks\Results\TaskResultRepository;
use App\Tasks\User\Manage\FollowingSidecars;
use App\Tasks\User\Manage\MoveEpisodesIntoSeasonFolders;
use App\Tasks\User\Rename\RenameMoveList;
use PHPUnit\Framework\TestCase;
use Tests\Support\Config\FixedLibraryRegistry;
use Tests\Support\Config\FixedLongNameConfig;
use Tests\Support\FileTransferFactory;
use Tests\Support\Library\OwedSidecarMovesFactory;
use Tests\Support\MediaManager\ChecksKeptFileRecords;
use Tests\Support\Tasks\GuardsTemporaryTransfers;
use Tests\Support\Tasks\TaskKeys;
use Tests\Support\Temp\CreatesTemporaryDirectories;

final class MoveEpisodesIntoSeasonFoldersTest extends TestCase
{
    use CreatesTemporaryDirectories;
    use GuardsTemporaryTransfers;
    use ChecksKeptFileRecords;
    /** @var list<array{string, string, array<array-key, mixed>}> The group, the list, and the item of each append to the run's lists. */
    private array $appended = [];

    private string $root;
    private string $series;

    protected function setUp(): void
    {
        $this->root = str_replace('\\', '/', $this->createTemporaryDirectory(TaskKeys::of(MoveEpisodesIntoSeasonFolders::class)));
        $this->series = $this->root . '/tv';
        mkdir($this->series, 0777, true);
        mkdir($this->root . '/movies', 0777, true);
    }

    /** A run counts the videos that sit in their series folder, and no episode already in a folder of its own or a movie. */
    public function testARunCountsOnlyTheEpisodesLooseInTheirSeriesFolder(): void
    {
        $found = [
            $this->series . '/Firefly (2002)/Firefly (2002) - S01E01.mkv',
            $this->series . '/Firefly (2002)/Season 01/Firefly (2002) - S01E02.mkv',
            $this->series . '/Firefly (2002)/Extras/Firefly (2002) - Gag Reel.mkv',
            $this->root . '/movies/Heat (1995)/Heat (1995).mkv',
        ];

        self::assertSame([$this->series . '/Firefly (2002)/Firefly (2002) - S01E01.mkv'], $this->task()->narrowFoundFiles($found));
    }

    /** A run that narrows two buffers of its found files takes the files one call over all of them takes. */
    public function testTwoBuffersTakeTheFilesOfOneCall(): void
    {
        $found = [
            $this->series . '/Firefly (2002)/Firefly (2002) - S01E01.mkv',
            $this->series . '/Firefly (2002)/Season 01/Firefly (2002) - S01E02.mkv',
            $this->series . '/Firefly (2002)/Firefly (2002) - S01E03.mkv',
            $this->root . '/movies/Heat (1995)/Heat (1995).mkv',
        ];
        $task = $this->task();
        $task->beginNarrowing();
        $buffers = [...$task->narrowBuffer(array_slice($found, 0, 2)), ...$task->narrowBuffer(array_slice($found, 2)), ...$task->filesAfterNarrowing()];

        self::assertSame($this->task()->narrowFoundFiles($found), $buffers);
    }

    /** A series no Sonarr manages, with no season folder yet, takes the Season Folder Format, and the subtitle goes along. */
    public function testALooseEpisodeMovesIntoAFolderOfTheFormatWithItsSubtitle(): void
    {
        $video = $this->file('/tv/Firefly (2002)/Firefly (2002) - S01E01 - Serenity.mkv');
        $this->file('/tv/Firefly (2002)/Firefly (2002) - S01E01 - Serenity.en.srt');

        $outcome = $this->runOn($video);

        self::assertTrue($outcome->changed);
        self::assertTrue($outcome->needsUpdate, 'The title\'s connections are asked to rescan it.');
        self::assertSame('Moved into Season 01', $outcome->report?->summary);
        self::assertFileExists($this->series . '/Firefly (2002)/Season 01/Firefly (2002) - S01E01 - Serenity.mkv');
        self::assertFileExists($this->series . '/Firefly (2002)/Season 01/Firefly (2002) - S01E01 - Serenity.en.srt');
        self::assertFileDoesNotExist($video);
    }

    /**
     * The run writes down each episode's move and its subtitle's, the subtitle's before the episode's in
     * the same write, and the season folder it made, so its Undo moves them back and removes only that
     * folder. A season folder that was there is not written down as made.
     */
    public function testTheRunWritesDownItsMovesAndTheFoldersItMadeForUndo(): void
    {
        $video = $this->file('/tv/Firefly (2002)/Firefly (2002) - S01E01.mkv');
        $this->file('/tv/Firefly (2002)/Firefly (2002) - S01E01.en.srt');
        $second = $this->file('/tv/Firefly (2002)/Firefly (2002) - S02E01.mkv');
        mkdir($this->series . '/Firefly (2002)/Season 02');
        $this->appended = [];

        $this->runOn($video);
        $this->runOn($second);

        $folder = $this->series . '/Firefly (2002)';
        self::assertSame([
            [RenameMoveList::ASKED_CONNECTIONS_KEY, ['asked' => false]],
            [RenameMoveList::LIST_KEY, ['old_path' => $folder . '/Firefly (2002) - S01E01.en.srt', 'new_path' => $folder . '/Season 01/Firefly (2002) - S01E01.en.srt', RenameMoveList::SIDECAR_OF_KEY => $folder . '/Season 01/Firefly (2002) - S01E01.mkv']],
            [RenameMoveList::LIST_KEY, ['old_path' => $video, 'new_path' => $folder . '/Season 01/Firefly (2002) - S01E01.mkv']],
            [RenameMoveList::MADE_FOLDERS_KEY, ['path' => $folder . '/Season 01']],
            [RenameMoveList::ASKED_CONNECTIONS_KEY, ['asked' => false]],
            [RenameMoveList::LIST_KEY, ['old_path' => $second, 'new_path' => $folder . '/Season 02/Firefly (2002) - S02E01.mkv']],
        ], array_map(static fn(array $append): array => [$append[1], $append[2]], $this->appended));
    }

    /** The folder the series has for the season keeps its spelling, even where Sonarr's format spells it otherwise, so no season is split. */
    public function testTheSeasonsOwnFolderIsUsedInItsSpelling(): void
    {
        $video = $this->file('/tv/Firefly (2002)/Firefly (2002) - S02E01.mkv');
        mkdir($this->series . '/Firefly (2002)/Season 2');

        $outcome = $this->runOn($video, sonarr: Result::successWithBool(true));

        self::assertSame('Moved into Season 2', $outcome->report?->summary);
        self::assertFileExists($this->series . '/Firefly (2002)/Season 2/Firefly (2002) - S02E01.mkv');
    }

    public function testASeriesNoSonarrManagesTakesTheSpellingOfItsOtherSeasonFolders(): void
    {
        $video = $this->file('/tv/Firefly (2002)/Firefly (2002) - S03E01.mkv');
        mkdir($this->series . '/Firefly (2002)/Season 1');

        self::assertSame('Moved into Season 3', $this->runOn($video)->report?->summary);
    }

    /** Sonarr would name the new folder by its own format, so a series it manages takes the format. */
    public function testASeriesSonarrManagesTakesTheFormatForANewSeason(): void
    {
        $video = $this->file('/tv/Firefly (2002)/Firefly (2002) - S03E01.mkv');
        mkdir($this->series . '/Firefly (2002)/Season 1');

        self::assertSame('Moved into Season 03', $this->runOn($video, sonarr: Result::successWithBool(true))->report?->summary);
    }

    public function testSeasonZeroGoesToSpecials(): void
    {
        $video = $this->file('/tv/Firefly (2002)/Firefly (2002) - S00E01.mkv');

        self::assertSame('Moved into Specials', $this->runOn($video)->report?->summary);
        self::assertFileExists($this->series . '/Firefly (2002)/Specials/Firefly (2002) - S00E01.mkv');
    }

    /**
     * A disc image, which Sonarr holds as an episode file, is one of the files the task takes by
     * default, and a loose one moves into its season folder with its sidecars as a video does.
     */
    public function testALooseDiscImageMovesIntoItsSeasonFolderWithItsSidecar(): void
    {
        $task = (new \ReflectionClass(MoveEpisodesIntoSeasonFolders::class))->getAttributes(Task::class)[0]->newInstance();
        $declared = $task->defaults['include_extensions'] ?? [];
        self::assertIsArray($declared);
        $extensions = [];
        foreach ($declared as $entry) {
            self::assertIsString($entry);
            array_push($extensions, ...(str_starts_with($entry, '@') ? ExtensionGroupDefaults::getBuiltInGroup(substr($entry, 1)) : [$entry]));
        }
        self::assertContains('iso', $extensions);
        self::assertContains('img', $extensions);
        self::assertContains('mkv', $extensions);

        foreach (['iso' => 'S01E01', 'img' => 'S01E02'] as $extension => $episode) {
            $image = $this->file('/tv/Firefly (2002)/Firefly (2002) - ' . $episode . '.' . $extension);
            $this->file('/tv/Firefly (2002)/Firefly (2002) - ' . $episode . '.en.srt');

            $outcome = $this->runOn($image, sonarr: Result::successWithBool(true));

            self::assertSame('Moved into Season 01', $outcome->report?->summary);
            self::assertFileExists($this->series . '/Firefly (2002)/Season 01/Firefly (2002) - ' . $episode . '.' . $extension);
            self::assertFileExists($this->series . '/Firefly (2002)/Season 01/Firefly (2002) - ' . $episode . '.en.srt');
            self::assertFileDoesNotExist($image);
        }
    }

    /** A name that gives no season reads by its number alone, which a season folder could change. */
    public function testAFileWhoseNameGivesNoSeasonStays(): void
    {
        $video = $this->file('/tv/One Piece (1999)/One Piece (1999) - 105.mkv');

        $outcome = $this->runOn($video);

        self::assertSame('The file name gives no season', $outcome->report?->summary);
        self::assertFileExists($video);
    }

    public function testASeriesSonarrKeepsInOneFolderStays(): void
    {
        $video = $this->file('/tv/Firefly (2002)/Firefly (2002) - S01E01.mkv');

        $outcome = $this->runOn($video, sonarr: Result::successWithBool(false));

        self::assertSame('Sonarr keeps this series without season folders', $outcome->report?->summary);
        self::assertFileExists($video);
    }

    public function testAnEpisodeStaysWhenSonarrDoesNotAnswer(): void
    {
        $video = $this->file('/tv/Firefly (2002)/Firefly (2002) - S01E01.mkv');

        $outcome = $this->runOn($video, sonarr: Result::dependencyFailure('Sonarr did not answer.'));

        self::assertFalse($outcome->changed);
        self::assertFileExists($video);
        self::assertDirectoryDoesNotExist($this->series . '/Firefly (2002)/Season 01');
    }

    public function testAFileOfTheSameNameInTheSeasonFolderIsNeverOverwritten(): void
    {
        $video = $this->file('/tv/Firefly (2002)/Firefly (2002) - S01E01.mkv');
        $this->file('/tv/Firefly (2002)/Season 01/Firefly (2002) - S01E01.mkv');

        $outcome = $this->runOn($video);

        self::assertSame('A file of the same name is already in the season folder', $outcome->report?->summary);
        self::assertFileExists($video);
    }

    public function testADryRunMovesNothing(): void
    {
        $video = $this->file('/tv/Firefly (2002)/Firefly (2002) - S01E01.mkv');

        $outcome = $this->runOn($video, dryRun: true);

        self::assertTrue($outcome->wouldChange);
        self::assertSame('Would move into Season 01', $outcome->report?->summary);
        self::assertFileExists($video);
        self::assertDirectoryDoesNotExist($this->series . '/Firefly (2002)/Season 01');
    }

    /** @param Result<bool>|null $sonarr What Sonarr answers about the series, or null where no Sonarr manages it. */
    private function runOn(string $path, bool $dryRun = false, ?Result $sonarr = null): ProcessOutcome
    {
        $file = new TaskRunFile($path);
        $file->setDbIdentityResolver(static fn(): array => ['media_file_id' => 7, 'media_entry_ids' => [], 'library_id' => null, 'title_path' => null]);
        $batch = new BatchContext([$file]);
        $results = self::createStub(TaskResultRepository::class);
        $results->method('appendToGroupList')->willReturnCallback(/** @param array<string, mixed> $item */ function (int $jobId, string $group, string $list, array $item): Result {
            $this->appended[] = [$group, $list, $item];

            return Result::success();
        });
        $batch->setResultRecorder(new TaskResultRecorder($results, self::createStub(TaskJobLifecycleRepository::class), self::createStub(LoggerInterface::class), 7));
        $this->task($dryRun, $sonarr)->processBatch($batch);
        $outcome = $batch->getOutcome($file);
        self::assertNotNull($outcome);

        return $outcome;
    }

    /** @param Result<bool>|null $sonarr */
    private function task(bool $dryRun = false, ?Result $sonarr = null): MoveEpisodesIntoSeasonFolders
    {
        $runOptions = self::createStub(RunOptions::class);
        $runOptions->method('isDryRun')->willReturn($dryRun);
        $runOptions->method('getDirectories')->willReturn([]);
        $config = self::createStub(Config::class);
        $config->method('runOptions')->willReturn($runOptions);
        $config->method('getMountMap')->willReturn(new MountMap([]));
        $config->method('settingString')->willReturnCallback(static fn(string $key): string => $key === NamingFormat::SeasonFolder->key() ? 'Season {season:00}' : '');
        $registry = FixedLibraryRegistry::withPaths([
            new LibraryPath($this->series, 'series', 1, null, false),
            new LibraryPath($this->root . '/movies', 'movie', 1, null, false),
        ]);
        $logger = FileTransferFactory::silentLogger();
        $resultHandler = new ResultHandler($logger);
        $titles = new TitlePathResolver($registry, new MountMapResolver($config, self::createStub(LoggerInterface::class)));
        $options = self::createStub(LibraryOptionsFactory::class);
        $options->method('create')->willReturn(new LibraryScanOptions('/S(?P<season>\d{1,4})E(?P<start>\d{1,4})-E(?P<end>\d{1,4})/i'));
        $parser = new SeriesEntryParser(new EpisodeParserFactory($logger), $options, $registry, $titles, $logger);
        $transfer = $this->guardedTransfer($this->root, FileTransferFactory::sameDevice());
        $policy = FixedLongNameConfig::policy();
        $sidecars = new FollowingSidecars(new SidecarFiles($transfer, $resultHandler, $policy, OwedSidecarMovesFactory::repository()), $transfer, $resultHandler, $policy);
        $contexts = self::createStub(MediaManagerPathContexts::class);
        $contexts->method('contextFor')->willReturn($sonarr === null ? null : new MediaManagerPathContext('sonarr', 'Sonarr', true));
        $source = self::createStub(MediaManagerSeasonFolderSource::class);
        $source->method('usesSeasonFolders')->willReturn($sonarr ?? Result::noOp('Not held'));

        return new MoveEpisodesIntoSeasonFolders(
            $config,
            $logger,
            $resultHandler,
            $transfer,
            $titles,
            new MediaTypeClassifier($registry),
            $parser,
            $sidecars,
            $contexts,
            new MediaManagerSeasonFolderSources(['sonarr' => $source]),
            new NamingFormats($config),
            self::createStub(TemplateContextSource::class),
            $policy,
            $this->fileRecords(),
        );
    }

    private function file(string $below): string
    {
        $path = $this->root . $below;
        if (!is_dir(dirname($path))) {
            mkdir(dirname($path), 0777, true);
        }
        file_put_contents($path, 'x');

        return $path;
    }

    public function testWhatSonarrRecordsForAnEpisodeIsKeptBeforeItMoves(): void
    {
        $video = $this->file('/tv/Firefly (2002)/Firefly (2002) - S01E01.mkv');

        $this->assertRecordsAreKeptBeforeTheRename(
            [$video => $this->series . '/Firefly (2002)/Season 01/Firefly (2002) - S01E01.mkv'],
            RenamedFilePlace::Held,
            fn() => $this->task()->processItem(new TaskRunFile($video)),
        );
    }
}
