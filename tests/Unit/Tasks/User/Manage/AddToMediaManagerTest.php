<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\User\Manage;

use App\Config\Cli\RunOptions;
use App\Config\Config;
use App\Config\Model\MediaKind;
use App\Config\Model\SonarrSeriesType;
use App\Core\Cache\VersionedCache;
use App\Core\Database\MainDatabase;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Library\History\LibraryHistoryRepository;
use App\Library\Identity\MediaIdentityRepository;
use App\Library\TitleNames\TitleNameRepository;
use App\MediaManager\MediaManagerTitleAdder;
use App\MediaManager\MediaManagerTitleAdders;
use App\MediaManager\Models\MediaManagerAddDestination;
use App\MediaManager\Models\MediaManagerTitleAddition;
use App\MediaManager\Repositories\MediaManagerSatelliteRepository;
use App\MediaManager\Repositories\MediaManagerTitleRepository;
use App\Tasks\Batch\Contracts\BatchProgressListener;
use App\Tasks\Batch\Results\ItemResolution;
use App\Tasks\Batch\Results\MetadataChangeKind;
use App\Tasks\Batch\Results\ProcessOutcome;
use App\Tasks\Contracts\Task;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Execution\TaskRunOptions;
use App\Tasks\User\Manage\AddToMediaManager;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Tests\Support\Tasks\TaskKeys;

/**
 * Add Titles Back to Media Manager reads the chosen files' titles from the history, removed files
 * included, and adds each title once through the media manager that last held it.
 */
final class AddToMediaManagerTest extends TestCase
{
    private SqliteConnection $db;
    private MainDatabase $main;
    private int $library;

    /** @var list<MediaManagerTitleAddition> */
    private array $added = [];

    /** @var list<int> */
    private array $destinationsRead = [];

    /** @var Result<int>|null The answer the fake adder gives, success by default. */
    private ?Result $answer = null;

    protected function setUp(): void
    {
        $this->db = new SqliteConnection(':memory:');
        $this->main = self::createStub(MainDatabase::class);
        $this->main->method('getDb')->willReturn($this->db);
        $logger = self::createStub(LoggerInterface::class);
        (new CurrentSchema($this->main, new SchemaDdlOperations($this->main, $logger)))->create();
        $this->db->exec("INSERT INTO libraries (name, kind) VALUES ('Library', 'library')");
        $this->library = $this->db->lastInsertRowID();
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    /** A removed library's files are outside every root, and the results view launches on them. */
    public function testALaunchMayNameTheFilesOfARemovedLibrary(): void
    {
        $task = new \ReflectionClass(AddToMediaManager::class)->getAttributes(Task::class)[0]->newInstance();

        self::assertTrue($task->acceptsOutsideLibraryPaths);
    }

    public function testEachTitleIsAddedOnceAsItWasHeldAndItsFilesShareTheOutcome(): void
    {
        $show = $this->title('series', 'Show', '/tv/Show', tvdbId: 81189);
        $this->file($show, '/tv/Show/Season 01/S01E01.mkv', '2026-11-01 00:00:00');
        $this->file($show, '/tv/Show/Season 01/S01E02.mkv', '2026-11-01 00:00:00');
        $this->heldBy($show, 'sonarr', 'HD-1080p', true, genres: '["Animation","Anime"]');
        $task = $this->task(['/tv/Show']);

        $paths = $this->provide($task);
        self::assertSame(['/tv/Show/Season 01/S01E01.mkv', '/tv/Show/Season 01/S01E02.mkv'], $paths);
        $first = $task->settledOutcome($paths[0]);
        $second = $task->settledOutcome($paths[1]);

        self::assertCount(1, $this->added, 'The title is added on its first file only.');
        self::assertSame($first, $second);
        self::assertNotNull($first);
        self::assertTrue($first->hasMetadataChanges());
        self::assertSame(MetadataChangeKind::MediaManagerTitleAdded, $first->metadataChanges[0]->kind);
        $addition = $this->added[0];
        self::assertSame(MediaKind::Series, $addition->kind);
        self::assertSame('/tv/Show', $addition->folder);
        self::assertSame('HD-1080p', $addition->qualityProfile);
        self::assertSame(81189, $addition->tvdbId);
        self::assertTrue($addition->monitored);
        self::assertFalse($addition->search, 'Search is off by default.');
        self::assertSame(SonarrSeriesType::Anime, $addition->seriesType, 'A series whose type was never read goes by its Anime genre.');
        self::assertTrue($addition->seasonFolders);
        self::assertSame(['media_manager' => 'Fake Main'], $task->settledFile($paths[0])?->values);
        self::assertSame([1], $this->destinationsRead);
    }

    /** The type Sonarr gave the series decides, so one with an Anime genre that was Standard comes back as Standard. */
    #[TestWith(['standard', SonarrSeriesType::Standard])]
    #[TestWith(['daily', SonarrSeriesType::Daily])]
    #[TestWith(['anime', SonarrSeriesType::Anime])]
    #[TestWith(['', SonarrSeriesType::Anime])]
    public function testASeriesComesBackWithTheTypeItHad(string $held, SonarrSeriesType $added): void
    {
        $show = $this->title('series', 'Show', '/tv/Show', tvdbId: 81189);
        $this->file($show, '/tv/Show/Season 01/S01E01.mkv', '2026-11-01 00:00:00');
        $this->heldBy($show, 'sonarr', 'HD-1080p', true, genres: '["Anime"]', seriesType: $held);
        $task = $this->task(['/tv/Show']);

        $task->settledOutcome($this->provide($task)[0]);

        self::assertSame($added, $this->added[0]->seriesType);
    }

    /**
     * A sync that finds a title gone from its manager leaves no row that says the title is managed,
     * and the title still comes back with what it was held with, its ID included when only the
     * manager gave it.
     */
    public function testATitleItsManagerLetGoComesBackAsItWasHeld(): void
    {
        $this->connection(1, 'sonarr');
        $show = $this->title('series', 'Show', '/tv/Show');
        $this->file($show, '/tv/Show/Season 01/S01E01.mkv', '2026-11-01 00:00:00');
        $this->heldBy($show, 'sonarr', 'HD-1080p', false, seriesType: 'daily');
        $movie = $this->title('movie', 'Movie', '/tv/Movie');
        $this->file($movie, '/tv/Movie/Movie.mkv', '2026-11-01 00:00:00');
        $this->heldBy($movie, 'radarr', 'Any', true);
        $album = $this->title('album', 'Kid A', '/tv/Radiohead/Kid A');
        $this->file($album, '/tv/Radiohead/Kid A/01.flac', '2026-11-01 00:00:00');
        $this->heldBy($album, 'lidarr', 'Lossless', true, artistId: 'artist-1', releaseGroup: 'rg-2', artistName: 'Radiohead');
        $this->db->exec('UPDATE mediamanager_titles SET tvdb_id = media_title_id + 100, tmdb_id = media_title_id + 200');

        foreach ([$show, $movie, $album] as $title) {
            self::assertTrue($this->titles()->release($title, 1)->getValue());
            self::assertFalse($this->titles()->release($title, 1)->getValue(), 'A second sync finds nothing to release and keeps the record.');
        }
        self::assertSame(0, $this->db->querySingle('SELECT COUNT(*) FROM mediamanager_titles'));

        $task = $this->task(['/tv']);
        foreach ($this->provide($task) as $path) {
            self::assertTrue($task->settledOutcome($path)?->hasMetadataChanges(), $path);
        }

        $added = array_column(array_map(static fn(MediaManagerTitleAddition $addition): array => [$addition->kind->value, [
            $addition->qualityProfile, $addition->monitored, $addition->seriesType, $addition->kind === MediaKind::Series ? $addition->tvdbId : $addition->tmdbId,
            $addition->musicbrainzArtistId, $addition->albumsToMonitor,
        ]], $this->added), 1, 0);
        self::assertSame(['HD-1080p', false, SonarrSeriesType::Daily, $show + 100, null, []], $added[MediaKind::Series->value]);
        self::assertSame(['Any', true, null, $movie + 200, null, []], $added[MediaKind::Movie->value]);
        self::assertSame(['Lossless', true, null, null, 'artist-1', ['rg-2']], $added[MediaKind::Music->value]);
    }

    /** A title held again goes by what the manager holds now, and one whose library is bound to another manager by that one. */
    public function testWhatATitleWasHeldWithEndsWhereAnotherHoldingBegins(): void
    {
        $this->connection(1, 'sonarr');
        $this->connection(2, 'sonarr');
        $show = $this->title('series', 'Show', '/tv/Show', tvdbId: 5);
        $this->file($show, '/tv/Show/E01.mkv', '2026-11-01 00:00:00');
        $this->heldBy($show, 'sonarr', 'HD-1080p', true, seriesType: 'daily');
        self::assertTrue($this->titles()->release($show, 1)->getValue());

        $this->db->exec("INSERT INTO library_paths (library_id, path, media_manager_connection_id) VALUES ({$this->library}, '/tv', 2)");
        $task = $this->task(['/tv']);
        self::assertStringContainsString('by hand', $this->summary($task->settledOutcome($this->provide($task)[0])));

        $this->db->exec('UPDATE library_paths SET media_manager_connection_id = 1');
        $task = $this->task(['/tv']);
        $task->settledOutcome($this->provide($task)[0]);
        self::assertSame('HD-1080p', $this->added[0]->qualityProfile);

        self::assertTrue($this->titles()->upsertTitle($show, 1, ['remote_id' => 60, 'quality_profile' => 'Any', 'monitored' => true, 'series_type' => 'anime'], '2026-12-15 00:00:00')->isSuccess());
        self::assertSame(0, $this->db->querySingle('SELECT COUNT(*) FROM mediamanager_released_titles'));
    }

    private function titles(): MediaManagerTitleRepository
    {
        $logger = self::createStub(LoggerInterface::class);

        return new MediaManagerTitleRepository($this->main, $logger, new SqliteRunnerFactory(), new TitleNameRepository($this->main, $logger, new SqliteRunnerFactory()));
    }

    private function connection(int $id, string $type): void
    {
        $this->db->exec("INSERT INTO connections (id, config_key, name, type, api_key) VALUES ({$id}, '{$type}-{$id}', 'Connection {$id}', '{$type}', 'key')");
    }

    public function testAMovieWithItsFilesInItsFolderAndSearchOnIsAddedThatWay(): void
    {
        $movie = $this->title('movie', 'Movie', '/movies/Movie (1999)', tmdbId: 603);
        $this->file($movie, '/movies/Movie (1999)/Movie.mkv', '2026-11-01 00:00:00');
        $this->heldBy($movie, 'radarr', 'Any', false);
        $task = $this->task(['/movies'], search: true);

        $task->settledOutcome($this->provide($task)[0]);

        self::assertSame(603, $this->added[0]->tmdbId);
        self::assertFalse($this->added[0]->monitored);
        self::assertTrue($this->added[0]->search);
        self::assertFalse($this->added[0]->seasonFolders);
    }

    public function testAlbumsOfOneArtistAreOneAddMonitoringTheAlbumsThatWereMonitored(): void
    {
        $artist = 'a74b1b7f-71a5-4011-9441-d0b5e4122711';
        $one = $this->title('album', 'OK Computer', '/music/Radiohead/OK Computer (1997)', artistId: $artist, releaseGroup: 'rg-1');
        $two = $this->title('album', 'Kid A', '/music/Radiohead/Kid A (2000)', artistId: $artist, releaseGroup: 'rg-2');
        $this->file($one, '/music/Radiohead/OK Computer (1997)/01.flac', '2026-11-01 00:00:00');
        $this->file($two, '/music/Radiohead/Kid A (2000)/01.flac', '2026-11-01 00:00:00');
        $this->heldBy($one, 'lidarr', 'Lossless', true, artistId: $artist, releaseGroup: 'RG-1', artistName: 'Radiohead');
        $this->heldBy($two, 'lidarr', 'Lossless', false, artistId: $artist, releaseGroup: 'rg-2', artistName: 'Radiohead');
        $task = $this->task(['/music']);

        foreach ($this->provide($task) as $path) {
            $task->settledOutcome($path);
        }

        self::assertCount(1, $this->added);
        self::assertSame('Radiohead', $this->added[0]->title);
        self::assertSame('/music/Radiohead', $this->added[0]->folder, 'Music adds the artist folder.');
        self::assertSame(['rg-1'], $this->added[0]->albumsToMonitor);
    }

    public function testARemovedFileStillNamesItsTitleAndSettlesUnderItsOwnId(): void
    {
        $show = $this->title('series', 'Gone', '/tv/Gone', tvdbId: 5);
        $fileId = $this->file($show, '/tv/Gone/S01E01.mkv', '2026-11-01 00:00:00', '2026-11-05 00:00:00');
        $this->heldBy($show, 'sonarr', 'Any', true);
        $task = $this->task([], ['/tv/Gone/S01E01.mkv']);

        $paths = $this->provide($task);

        self::assertSame(['/tv/Gone/S01E01.mkv'], $paths);
        $task->settledOutcome($paths[0]);
        self::assertSame($fileId, $task->settledFile($paths[0])?->mediaFileId);
        self::assertCount(1, $this->added);
    }

    public function testTitlesTheTaskCannotAddAreSkippedWithTheirReason(): void
    {
        $never = $this->title('series', 'Never', '/tv/Never', tvdbId: 1);
        $this->file($never, '/tv/Never/E01.mkv', '2026-11-01 00:00:00');
        $noId = $this->title('series', 'No Id', '/tv/No Id');
        $this->file($noId, '/tv/No Id/E01.mkv', '2026-11-01 00:00:00');
        $this->heldBy($noId, 'sonarr', 'Any', true);
        $plex = $this->title('movie', 'Plex', '/tv/Plex', tmdbId: 3);
        $this->file($plex, '/tv/Plex/Plex.mkv', '2026-11-01 00:00:00');
        $this->heldBy($plex, 'tdarr', 'Any', true);
        $task = $this->task(['/tv']);
        $this->provide($task);

        self::assertSame('Tabularr does not know the quality profile of this title, so it has to be added in Sonarr by hand', $this->summary($task->settledOutcome('/tv/Never/E01.mkv')));
        self::assertSame('The title has no TVDB id', $this->summary($task->settledOutcome('/tv/No Id/E01.mkv')));
        self::assertSame('Tdarr cannot add titles', $this->summary($task->settledOutcome('/tv/Plex/Plex.mkv')));
        self::assertSame([], $this->added);
    }

    public function testATitleHeldAlreadyIsSkippedAndAFailureFailsTheTitlesFiles(): void
    {
        $show = $this->title('series', 'Show', '/tv/Show', tvdbId: 1);
        $this->file($show, '/tv/Show/E01.mkv', '2026-11-01 00:00:00');
        $this->heldBy($show, 'sonarr', 'Any', true);
        $this->answer = Result::noOp('Fake Main holds Show already.');
        $task = $this->task(['/tv']);
        $this->provide($task);
        self::assertSame('Fake Main holds this title already', $this->summary($task->settledOutcome('/tv/Show/E01.mkv')));

        $this->answer = Result::runtimeFailure('Fake Main has no quality profile named Any.');
        $task = $this->task(['/tv']);
        $this->provide($task);
        $outcome = $task->settledOutcome('/tv/Show/E01.mkv');
        self::assertNotNull($outcome);
        self::assertSame(ItemResolution::Failed, $outcome->resolution);
    }

    /** Lidarr adds whole artists, so an album is skipped for its artist, whether or not Lidarr has the album. */
    public function testAnAlbumIsSkippedBecauseItsArtistIsHeldAlready(): void
    {
        $album = $this->title('album', 'Kid A', '/music/Radiohead/Kid A (2000)', artistId: 'artist-1', releaseGroup: 'rg-2');
        $this->file($album, '/music/Radiohead/Kid A (2000)/01.flac', '2026-11-01 00:00:00');
        $this->heldBy($album, 'lidarr', 'Lossless', true, artistId: 'artist-1', releaseGroup: 'rg-2', artistName: 'Radiohead');
        $this->answer = Result::noOp('Fake Main holds Radiohead already.');
        $task = $this->task(['/music']);
        $this->provide($task);

        self::assertSame('Fake Main holds this artist already', $this->summary($task->settledOutcome('/music/Radiohead/Kid A (2000)/01.flac')));
    }

    public function testADryRunAddsNothingAndReportsWhatWouldChange(): void
    {
        $show = $this->title('series', 'Show', '/tv/Show', tvdbId: 1);
        $this->file($show, '/tv/Show/E01.mkv', '2026-11-01 00:00:00');
        $this->heldBy($show, 'sonarr', 'Any', true);
        $task = $this->task(['/tv'], dryRun: true);
        $this->provide($task);

        $outcome = $task->settledOutcome('/tv/Show/E01.mkv');

        self::assertNotNull($outcome);
        self::assertTrue($outcome->wouldChange);
        self::assertFalse($outcome->hasMetadataChanges());
    }

    /** Skip Unmonitored Titles adds the titles the media manager monitored, and says why it skips the others. */
    public function testOnlyMonitoredTitlesSkipsATitleHeldUnmonitored(): void
    {
        $watched = $this->title('series', 'Watched', '/tv/Watched', tvdbId: 11);
        $this->file($watched, '/tv/Watched/E01.mkv', '2026-11-01 00:00:00');
        $this->heldBy($watched, 'sonarr', 'Any', true);
        $dropped = $this->title('series', 'Dropped', '/tv/Dropped', tvdbId: 12);
        $this->file($dropped, '/tv/Dropped/E01.mkv', '2026-11-01 00:00:00');
        $this->heldBy($dropped, 'sonarr', 'Any', false);
        $task = $this->task(['/tv'], more: [AddToMediaManager::OPTION_SKIP_UNMONITORED => true]);
        $this->provide($task);

        self::assertSame('The title was not monitored when its media manager last held it', $this->summary($task->settledOutcome('/tv/Dropped/E01.mkv')));
        self::assertTrue($task->settledOutcome('/tv/Watched/E01.mkv')?->hasMetadataChanges());
        self::assertSame([11], array_map(static fn(MediaManagerTitleAddition $addition): ?int => $addition->tvdbId, $this->added));
    }

    /** Skip Titles Without Files leaves out a title whose every file was removed from the library. */
    public function testOnlyTitlesStillOnDiskSkipsATitleWhoseFilesWereAllRemoved(): void
    {
        $here = $this->title('series', 'Here', '/tv/Here', tvdbId: 21);
        $this->file($here, '/tv/Here/E01.mkv', '2026-11-01 00:00:00', '2026-11-05 00:00:00');
        $this->file($here, '/tv/Here/E02.mkv', '2026-11-01 00:00:00');
        $this->heldBy($here, 'sonarr', 'Any', true);
        $gone = $this->title('series', 'Gone', '/tv/Gone', tvdbId: 22);
        $this->file($gone, '/tv/Gone/E01.mkv', '2026-11-01 00:00:00', '2026-11-05 00:00:00');
        $this->heldBy($gone, 'sonarr', 'Any', true);
        $task = $this->task(['/tv'], more: [AddToMediaManager::OPTION_SKIP_WITHOUT_FILES => true]);
        $this->provide($task);

        self::assertSame('No file of this title is in the library now', $this->summary($task->settledOutcome('/tv/Gone/E01.mkv')));
        self::assertTrue($task->settledOutcome('/tv/Here/E01.mkv')?->hasMetadataChanges(), 'a removed file of a title still on disk shares its title\'s outcome');
        self::assertSame([21], array_map(static fn(MediaManagerTitleAddition $addition): ?int => $addition->tvdbId, $this->added));
    }

    /** The filters start off, so a run adds every title back as before. */
    public function testTheFiltersStartOffAndARunMayAskForADryRun(): void
    {
        $definition = (new TaskRegistry())->get(TaskKeys::of(AddToMediaManager::class));
        self::assertNotNull($definition);
        self::assertFalse($definition->getDefaultOptions()[AddToMediaManager::OPTION_SKIP_UNMONITORED]);
        self::assertFalse($definition->getDefaultOptions()[AddToMediaManager::OPTION_SKIP_WITHOUT_FILES]);
        self::assertContains('dry_run', array_column($definition->getMasterOptionsSchema(), 'key'), 'Run Options offers Dry Run, so a person can list what the run would add');
    }

    private function summary(?ProcessOutcome $outcome): string
    {
        self::assertNotNull($outcome);
        self::assertSame(ItemResolution::Skipped, $outcome->resolution);

        return (string) $outcome->report?->summary;
    }

    /**
     * @param list<string> $directories
     * @param list<string> $files
     * @param array<string, mixed> $more The run's other options.
     */
    private function task(array $directories, array $files = [], bool $search = false, bool $dryRun = false, array $more = []): AddToMediaManager
    {
        $runOptions = self::createStub(RunOptions::class);
        $runOptions->method('getDirectories')->willReturn($directories);
        $runOptions->method('getFiles')->willReturn($files);
        $runOptions->method('isRunAll')->willReturn(false);
        $runOptions->method('isDryRun')->willReturn($dryRun);
        $config = self::createStub(Config::class);
        $config->method('runOptions')->willReturn($runOptions);
        $options = new TaskRunOptions();
        $options->initialize([AddToMediaManager::OPTION_SEARCH => $search] + $more);
        $logger = self::createStub(LoggerInterface::class);
        $resultHandler = new ResultHandler($logger);
        $adder = $this->adder();

        return new AddToMediaManager(
            $config,
            $logger,
            $resultHandler,
            new LibraryHistoryRepository($this->main, new SqliteRunnerFactory(), $logger, $resultHandler),
            new MediaManagerSatelliteRepository(
                $this->main,
                $logger,
                new SqliteRunnerFactory(),
                self::createStub(VersionedCache::class),
                new MediaIdentityRepository($this->main, $logger, new SqliteRunnerFactory()),
                $resultHandler,
            ),
            new MediaManagerTitleAdders(['sonarr' => $adder, 'radarr' => $adder, 'lidarr' => $adder]),
            $options,
        );
    }

    private function adder(): MediaManagerTitleAdder
    {
        $test = $this;
        $destination = new class implements MediaManagerAddDestination {
            public function type(): string
            {
                return 'sonarr';
            }

            public function connectionName(): string
            {
                return 'Fake Main';
            }
        };

        return new class ($test, $destination) implements MediaManagerTitleAdder {
            public function __construct(private readonly AddToMediaManagerTest $test, private readonly MediaManagerAddDestination $destination) {}

            public function types(): array
            {
                return ['sonarr', 'radarr', 'lidarr'];
            }

            public function destination(int $connectionId): Result
            {
                $this->test->readDestination($connectionId);

                return Result::successWithObject($this->destination);
            }

            public function add(MediaManagerAddDestination $destination, MediaManagerTitleAddition $addition, bool $dryRun): Result
            {
                return $this->test->addTitle($addition, $dryRun);
            }
        };
    }

    /** The fake adder's record of a destination read. */
    public function readDestination(int $connectionId): void
    {
        $this->destinationsRead[] = $connectionId;
    }

    /**
     * The fake adder's add, which records what it was asked unless the run is dry.
     *
     * @return Result<int>
     */
    public function addTitle(MediaManagerTitleAddition $addition, bool $dryRun): Result
    {
        if (!$dryRun && ($this->answer === null || $this->answer->isSuccess())) {
            $this->added[] = $addition;
        }

        return $this->answer ?? Result::successWithInt($dryRun ? 0 : 9, 'Fake Main added ' . $addition->title . '.');
    }

    /** @return list<string> */
    private function provide(AddToMediaManager $task): array
    {
        return array_values($task->provideFiles(self::createStub(BatchProgressListener::class), null));
    }

    private function title(string $kind, string $name, string $path, ?int $tvdbId = null, ?int $tmdbId = null, ?string $artistId = null, ?string $releaseGroup = null): int
    {
        $stmt = $this->db->prepare(
            "INSERT INTO media_titles (title, title_path, kind, tvdb_id, tmdb_id, musicbrainz_artist_id, musicbrainz_release_group_id, created_at, updated_at)
             VALUES (:title, :path, :kind, :tvdb, :tmdb, :artist, :rg, '2026-08-13', '2026-08-13')",
        );
        self::assertNotFalse($stmt);
        $stmt->bindValue(':title', $name, SQLITE3_TEXT);
        $stmt->bindValue(':path', $path, SQLITE3_TEXT);
        $stmt->bindValue(':kind', $kind, SQLITE3_TEXT);
        $stmt->bindValue(':tvdb', $tvdbId, $tvdbId === null ? SQLITE3_NULL : SQLITE3_INTEGER);
        $stmt->bindValue(':tmdb', $tmdbId, $tmdbId === null ? SQLITE3_NULL : SQLITE3_INTEGER);
        $stmt->bindValue(':artist', $artistId, $artistId === null ? SQLITE3_NULL : SQLITE3_TEXT);
        $stmt->bindValue(':rg', $releaseGroup, $releaseGroup === null ? SQLITE3_NULL : SQLITE3_TEXT);
        self::assertNotFalse($stmt->execute());

        return $this->db->lastInsertRowID();
    }

    private function file(int $titleId, string $path, string $createdAt, ?string $deletedAt = null): int
    {
        $this->db->exec("INSERT INTO media_items (media_title_id, kind, created_at, updated_at) VALUES ($titleId, 'dedicated', '2026-08-13', '2026-08-13')");
        $itemId = $this->db->lastInsertRowID();
        $stmt = $this->db->prepare(
            'INSERT INTO media_files (media_item_id, library_id, file_path, filename, file_extension, file_size, file_mtime, created_at, deleted_at, deleted_reason)
             VALUES (:item, :library, :path, :filename, :extension, 10, 1790000000, :created_at, :deleted_at, :reason)',
        );
        self::assertNotFalse($stmt);
        $stmt->bindValue(':item', $itemId, SQLITE3_INTEGER);
        $stmt->bindValue(':library', $this->library, SQLITE3_INTEGER);
        $stmt->bindValue(':path', $path, SQLITE3_TEXT);
        $stmt->bindValue(':filename', basename($path), SQLITE3_TEXT);
        $stmt->bindValue(':extension', pathinfo($path, PATHINFO_EXTENSION), SQLITE3_TEXT);
        $stmt->bindValue(':created_at', $createdAt, SQLITE3_TEXT);
        $stmt->bindValue(':deleted_at', $deletedAt, $deletedAt === null ? SQLITE3_NULL : SQLITE3_TEXT);
        $stmt->bindValue(':reason', $deletedAt === null ? null : 'missing', $deletedAt === null ? SQLITE3_NULL : SQLITE3_TEXT);
        self::assertNotFalse($stmt->execute());

        return $this->db->lastInsertRowID();
    }

    private function heldBy(int $titleId, string $service, string $profile, bool $monitored, string $genres = '[]', ?string $artistId = null, ?string $releaseGroup = null, string $artistName = '', ?string $seriesType = null): void
    {
        $stmt = $this->db->prepare(
            "INSERT INTO mediamanager_titles (media_title_id, connection_id, service, remote_id, quality_profile, monitored, genres_json,
                 musicbrainz_artist_id, musicbrainz_release_group_id, artist_title, series_type, created_at, updated_at)
             VALUES (:title, 1, :service, '1', :profile, :monitored, :genres, :artist, :rg, :artist_name, :series_type, '2026-08-13', '2026-08-13')",
        );
        self::assertNotFalse($stmt);
        $stmt->bindValue(':title', $titleId, SQLITE3_INTEGER);
        $stmt->bindValue(':service', $service, SQLITE3_TEXT);
        $stmt->bindValue(':profile', $profile, SQLITE3_TEXT);
        $stmt->bindValue(':monitored', $monitored ? 1 : 0, SQLITE3_INTEGER);
        $stmt->bindValue(':genres', $genres, SQLITE3_TEXT);
        $stmt->bindValue(':artist', $artistId, $artistId === null ? SQLITE3_NULL : SQLITE3_TEXT);
        $stmt->bindValue(':rg', $releaseGroup, $releaseGroup === null ? SQLITE3_NULL : SQLITE3_TEXT);
        $stmt->bindValue(':artist_name', $artistName, SQLITE3_TEXT);
        $stmt->bindValue(':series_type', $seriesType, $seriesType === null ? SQLITE3_NULL : SQLITE3_TEXT);
        self::assertNotFalse($stmt->execute());
    }
}
