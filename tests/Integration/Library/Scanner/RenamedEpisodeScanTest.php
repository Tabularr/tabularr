<?php

declare(strict_types=1);

namespace Tests\Integration\Library\Scanner;

use App\Config\AppDataRoot;
use App\Config\Config;
use App\Config\Model\LibraryPath;
use App\Config\Registry\LibraryRegistry;
use App\Connections\Registry\ConnectionRegistry;
use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\MigrationLock;
use App\Core\Database\Migration\MigrationState;
use App\Core\Database\Migration\SchemaMigrator;
use App\Core\Database\RuntimeDatabase;
use App\Core\Database\Schema\CacheSchema;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteConnectionFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\RowCast;
use App\Core\Utils\SystemMonotonicClock;
use App\Kernel\Definitions;
use App\Library\Identity\RenumberedItems;
use App\Library\Scanner\LibraryScanner;
use App\Library\Services\ProcessedFileLineageService;
use App\Library\ValueObjects\ScanGates;
use App\Library\ValueObjects\ScanStart;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\Tasks\Batch\Models\BatchContext;
use App\Tasks\Batch\Processors\OutputFileReconciler;
use App\Tasks\Batch\Results\OutputFile;
use App\Tasks\Batch\Results\OutputKind;
use App\Tasks\Batch\Results\ProcessOutcomeBuilder;
use DI\Container;
use DI\ContainerBuilder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Config\FixedLibraryRegistry;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\StubConnectionRegistry;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * A rename that changes the episode number in a file's name moves the file to the episode its new
 * name gives, whether the scan finds the rename, the folder watcher names it, or a task of Tabularr
 * made it. A rename that keeps the number, or that leaves a name with none, keeps the file on its
 * episode.
 *
 * The scans run over the application's container and a migrated database, with the reconcile
 * gate alone, so nothing asks a connection or a provider.
 */
final class RenamedEpisodeScanTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $root = '';
    private string $movies = '';
    private string $series = '';
    private ?Container $container = null;
    private ?SqliteConnection $db = null;
    private string|false $previousDataDir = false;

    protected function setUp(): void
    {
        $this->previousDataDir = getenv(AppDataRoot::ENV_VAR);
        $this->openLibrary();
    }

    protected function tearDown(): void
    {
        $this->container = null;
        $this->db?->close();
        $this->db = null;
        gc_collect_cycles();
        putenv($this->previousDataDir === false ? AppDataRoot::ENV_VAR : AppDataRoot::ENV_VAR . '=' . $this->previousDataDir);
        AppDataRoot::resetForTests();
        parent::tearDown();
    }

    private string $season = '';

    private function season(string $name = 'Season 01'): string
    {
        return $this->season = $this->series . '/Goedam (2020)/' . $name;
    }

    public function testARenameToAnotherNumberMovesTheFileAndKeepsTheEpisodeItLeaves(): void
    {
        $this->write($this->season() . '/Goedam - S01E02 - Special Guest.mkv', 'three');
        $this->scan();
        $left = $this->item('Goedam - S01E02 - Special Guest.mkv');

        $this->move('Goedam - S01E02 - Special Guest.mkv', 'Goedam - S01E03 - Special Guest.mkv');
        $this->scan();

        self::assertSame(['Goedam - S01E03 - Special Guest.mkv' => ['S01E03']], $this->places());
        self::assertSame(['S01E02', 'S01E03'], $this->episodes(), 'The episode the file left keeps its row.');
        self::assertSame(1, $this->number('SELECT COUNT(*) FROM media_items WHERE id = ' . $left), 'The item the file left stays.');
    }

    /** Sonarr can have a file on another episode than its name numbers, and Reorder Files puts it there. */
    public function testARenameThatKeepsTheNumberKeepsTheFileOnTheEpisodeItWasPlacedOn(): void
    {
        $this->write($this->season() . '/Goedam - S01E02 - WEBDL-720p.mkv', 'three');
        $this->scan();
        $this->place('Goedam - S01E02 - WEBDL-720p.mkv', 1, [3]);

        $this->move('Goedam - S01E02 - WEBDL-720p.mkv', 'Goedam - S01E02 - Bluray-1080p.mkv');
        $this->scan();

        self::assertSame(['Goedam - S01E02 - Bluray-1080p.mkv' => ['S01E03']], $this->places());
    }

    public function testARenameToANameWithNoNumberKeepsTheFileOnItsEpisode(): void
    {
        $this->write($this->season() . '/Goedam - S01E02 - Destination.mkv', 'two');
        $this->scan();

        $this->move('Goedam - S01E02 - Destination.mkv', 'Destination.mkv');
        $this->scan();

        self::assertSame(['Destination.mkv' => ['S01E02']], $this->places());
    }

    /**
     * @param list<string> $expected
     */
    #[DataProvider('multiEpisodeRenames')]
    public function testARenameBetweenOneAndSeveralEpisodesTakesTheEpisodesOfTheNewName(string $from, string $to, array $expected): void
    {
        $this->write($this->season() . '/' . $from, 'bytes');
        $this->scan();

        $this->move($from, $to);
        $this->scan();

        self::assertSame([$to => $expected], $this->places());
    }

    /** @return iterable<string, array{string, string, list<string>}> */
    public static function multiEpisodeRenames(): iterable
    {
        yield 'one to two' => ['Goedam - S01E05.mkv', 'Goedam - S01E05-E06.mkv', ['S01E05', 'S01E06']];
        yield 'two to one' => ['Goedam - S01E05-E06.mkv', 'Goedam - S01E06.mkv', ['S01E06']];
        yield 'two to two' => ['Goedam - S01E05-E06.mkv', 'Goedam - S01E06-E07.mkv', ['S01E06', 'S01E07']];
    }

    public function testOneOfTwoFilesOfAnEpisodeMovesAndTheOtherStays(): void
    {
        $this->write($this->season() . '/Goedam - S01E02 - WEBDL-720p.mkv', 'two');
        $this->write($this->season() . '/Goedam - S01E02 - Bluray-1080p.mkv', 'three');
        $this->scan();
        $this->answer('S01E02', '7896593');

        $this->move('Goedam - S01E02 - Bluray-1080p.mkv', 'Goedam - S01E03 - Bluray-1080p.mkv');
        $this->scan();

        self::assertSame(['Goedam - S01E02 - WEBDL-720p.mkv' => ['S01E02'], 'Goedam - S01E03 - Bluray-1080p.mkv' => ['S01E03']], $this->places());
        self::assertSame(['S01E02' => '7896593'], $this->answers(), 'The match a person chose stays with the file that stayed.');
    }

    public function testTwoFilesThatSwapTheirNumbersTakeTheirChosenMatchesAlong(): void
    {
        $this->write($this->season() . '/Goedam - S01E02 - Special Guest.mkv', 'guest');
        $this->write($this->season() . '/Goedam - S01E03 - Destination.mkv', 'destination');
        $this->scan();
        $this->answer('S01E02', 'guest');
        $this->answer('S01E03', 'destination');

        $this->move('Goedam - S01E02 - Special Guest.mkv', 'Goedam - S01E03 - Special Guest.mkv');
        $this->move('Goedam - S01E03 - Destination.mkv', 'Goedam - S01E02 - Destination.mkv');
        $this->scan();

        self::assertSame(['Goedam - S01E02 - Destination.mkv' => ['S01E02'], 'Goedam - S01E03 - Special Guest.mkv' => ['S01E03']], $this->places());
        self::assertSame(['S01E02' => 'destination', 'S01E03' => 'guest'], $this->answers());
    }

    /** Names that hold only numbers are found at each other's path, so the bytes say which file is which. */
    public function testTwoFilesThatSwapTheirWholeNamesTakeTheirChosenMatchesAlong(): void
    {
        $this->write($this->season() . '/Goedam S01E02.mkv', 'the special guest');
        $this->write($this->season() . '/Goedam S01E03.mkv', 'destination');
        $this->scan();
        $this->answer('S01E02', 'guest');
        $this->answer('S01E03', 'destination');

        $this->move('Goedam S01E02.mkv', 'between.tmp');
        $this->move('Goedam S01E03.mkv', 'Goedam S01E02.mkv');
        $this->move('between.tmp', 'Goedam S01E03.mkv');
        $this->scan();

        self::assertSame(['Goedam S01E02.mkv' => ['S01E02'], 'Goedam S01E03.mkv' => ['S01E03']], $this->places());
        self::assertSame(['S01E02' => 'destination', 'S01E03' => 'guest'], $this->answers());
    }

    public function testAFileRenamedIntoAnotherSeasonsFolderMovesToThatSeason(): void
    {
        $from = $this->write($this->season() . '/Goedam - S01E08 - Birth.mkv', 'birth');
        $this->scan();
        $this->answer('S01E08', 'birth');

        self::assertTrue(mkdir($this->season('Season 02')));
        self::assertTrue(rename($from, $this->season . '/Goedam - S02E01 - Birth.mkv'));
        $this->scan();

        self::assertSame(['Goedam - S02E01 - Birth.mkv' => ['S02E01']], $this->places());
        self::assertSame(['S02E01' => 'birth'], $this->answers());
    }

    /** A new file of that name makes the episode too, so a rename does. */
    public function testANumberTheSeriesDoesNotHaveMakesTheEpisodeAsANewFileDoes(): void
    {
        $this->write($this->season() . '/Goedam - S01E08.mkv', 'birth');
        $this->scan();

        $this->move('Goedam - S01E08.mkv', 'Goedam - S01E99.mkv');
        $this->scan();

        self::assertSame(['Goedam - S01E99.mkv' => ['S01E99']], $this->places());
    }

    public function testASubtitleRenamedWithItsVideoGoesAlongAndOneThatKeptItsNameStays(): void
    {
        foreach (['Goedam - S01E02.mkv' => 'video', 'Goedam - S01E02.en.srt' => 'english', 'Goedam - S01E02.ko.srt' => 'korean'] as $name => $bytes) {
            $this->write($this->season() . '/' . $name, $bytes);
        }
        $this->scan();

        $this->move('Goedam - S01E02.mkv', 'Goedam - S01E03.mkv');
        $this->move('Goedam - S01E02.en.srt', 'Goedam - S01E03.en.srt');
        $this->scan();

        self::assertSame(['Goedam - S01E02.ko.srt' => ['S01E02'], 'Goedam - S01E03.en.srt' => ['S01E03'], 'Goedam - S01E03.mkv' => ['S01E03']], $this->places());
    }

    /** The folder watcher names the two paths of a rename, and its scan reads those alone. */
    public function testTheWatchersScanMovesTheFileToo(): void
    {
        $from = $this->write($this->season() . '/Goedam - S01E02 - Special Guest.mkv', 'three');
        $this->scan();
        $this->answer('S01E02', 'guest');

        $to = $this->move('Goedam - S01E02 - Special Guest.mkv', 'Goedam - S01E03 - Special Guest.mkv');
        $this->scan(files: [$from, $to]);

        self::assertSame(['Goedam - S01E03 - Special Guest.mkv' => ['S01E03']], $this->places());
        self::assertSame(['S01E03' => 'guest'], $this->answers());
    }

    /** Rename in Sonarr records each rename itself, so the next scan finds the file unchanged and never asks about it. */
    public function testARenameATaskRecordedMovesTheFileBeforeTheNextScan(): void
    {
        $this->write($this->season() . '/Goedam.S01E02.Bluray-1080p.mkv', 'three');
        $this->write($this->season() . '/Goedam.S01E02.Bluray-1080p.en.srt', 'english');
        $this->scan();
        $this->answer('S01E02', 'guest');

        $fileId = $this->fileId('Goedam.S01E02.Bluray-1080p.mkv');
        $file = new TaskRunFile($this->season . '/Goedam.S01E02.Bluray-1080p.mkv');
        $file->setItemDataValue('__originalPath', $file->getRealPath());
        $file->setDbIdentityResolver(static fn(): array => ['media_file_id' => $fileId]);
        // Sonarr renames the subtitle beside the video, so its row follows before the video's does.
        $this->recordRename('Goedam.S01E02.Bluray-1080p.en.srt', 'Goedam - S01E03 - Special Guest.en.srt');
        $video = $this->move('Goedam.S01E02.Bluray-1080p.mkv', 'Goedam - S01E03 - Special Guest.mkv');
        $batch = new BatchContext([$file]);
        $batch->setOutcome($file, (new ProcessOutcomeBuilder())->markChanged()->withOutput(new OutputFile($video, OutputKind::Move))->build());
        $reconciler = $this->container()->get(OutputFileReconciler::class);
        self::assertInstanceOf(OutputFileReconciler::class, $reconciler);
        $history = [];
        $reconciler->reconcile([$file], $batch, $history);

        $expected = ['Goedam - S01E03 - Special Guest.en.srt' => ['S01E03'], 'Goedam - S01E03 - Special Guest.mkv' => ['S01E03']];
        self::assertSame($expected, $this->places());
        self::assertSame(['S01E03' => 'guest'], $this->answers());
        $this->scan();
        self::assertSame($expected, $this->places());
    }

    public function testARenameATaskRecordedThatKeepsTheNumberKeepsTheItem(): void
    {
        $this->write($this->season() . '/Goedam - S01E02 - WEBDL-720p.mkv', 'three');
        $this->scan();
        $this->place('Goedam - S01E02 - WEBDL-720p.mkv', 1, [3]);
        $item = $this->item('Goedam - S01E02 - WEBDL-720p.mkv');

        $this->recordRename('Goedam - S01E02 - WEBDL-720p.mkv', 'Goedam - S01E02 - Bluray-1080p.mkv');

        self::assertSame($item, $this->item('Goedam - S01E02 - Bluray-1080p.mkv'));
        self::assertSame(['Goedam - S01E02 - Bluray-1080p.mkv' => ['S01E03']], $this->places());
    }

    /** Reorder Files and Rename Files change one file of an episode, and the other version was not asked about. */
    public function testPlacingOneOfTwoFilesOfAnEpisodeLeavesTheOtherOnIt(): void
    {
        $this->write($this->season() . '/Goedam - S01E02 - WEBDL-720p.mkv', 'two');
        $this->write($this->season() . '/Goedam - S01E02 - Bluray-1080p.mkv', 'three');
        $this->scan();

        $this->place('Goedam - S01E02 - Bluray-1080p.mkv', 1, [3]);

        self::assertSame(['Goedam - S01E02 - Bluray-1080p.mkv' => ['S01E03'], 'Goedam - S01E02 - WEBDL-720p.mkv' => ['S01E02']], $this->places());

        $followed = $this->renumbered()->follow($this->fileId('Goedam - S01E02 - WEBDL-720p.mkv'), $this->season . '/Goedam - S01E04 - WEBDL-720p.mkv');
        self::assertTrue($followed->isSuccess(), $followed->getMessage());
        self::assertSame(['Goedam - S01E02 - Bluray-1080p.mkv' => ['S01E03'], 'Goedam - S01E02 - WEBDL-720p.mkv' => ['S01E04']], $this->places());
    }

    private function move(string $from, string $to): string
    {
        self::assertTrue(rename($this->season . '/' . $from, $this->season . '/' . $to));
        clearstatcache();

        return $this->season . '/' . $to;
    }

    private function recordRename(string $from, string $to): void
    {
        $id = $this->fileId($from);
        $lineage = $this->container()->get(ProcessedFileLineageService::class);
        self::assertInstanceOf(ProcessedFileLineageService::class, $lineage);
        $recorded = $lineage->recordFileMoved($id, $this->move($from, $to), false);
        self::assertTrue($recorded->isSuccess(), $recorded->getMessage());
    }

    private function renumbered(): RenumberedItems
    {
        $items = $this->container()->get(RenumberedItems::class);
        self::assertInstanceOf(RenumberedItems::class, $items);

        return $items;
    }

    /** @param non-empty-list<int> $episodes */
    private function place(string $name, int $season, array $episodes): void
    {
        $placed = $this->renumbered()->place($this->fileId($name), $season, $episodes);
        self::assertTrue($placed->isSuccess(), $placed->getMessage());
    }

    private function fileId(string $name): int
    {
        return $this->number("SELECT id FROM media_files WHERE deleted_at IS NULL AND filename = '" . $name . "'");
    }

    private function item(string $name): int
    {
        return $this->number("SELECT media_item_id FROM media_files WHERE deleted_at IS NULL AND filename = '" . $name . "'");
    }

    private function number(string $sql): int
    {
        return RowCast::int($this->db()->querySingle($sql));
    }

    /** @return array<string, list<string>> The episodes of each live file, by its name. */
    private function places(): array
    {
        $places = [];
        foreach ($this->rows("SELECT mf.filename, printf('S%02dE%02d', v.number, e.number) AS episode FROM media_files mf LEFT JOIN media_entry_items mei ON mei.media_item_id = mf.media_item_id
            LEFT JOIN media_entries e ON e.id = mei.media_entry_id LEFT JOIN media_volumes v ON v.id = e.media_volume_id WHERE mf.deleted_at IS NULL ORDER BY mf.filename, mei.position") as $row) {
            $places[RowCast::string($row['filename'] ?? null)][] = RowCast::string($row['episode'] ?? null);
        }

        return $places;
    }

    /** @return list<string> */
    private function episodes(): array
    {
        return array_map(static fn(array $row): string => RowCast::string($row['episode'] ?? null), $this->rows("SELECT printf('S%02dE%02d', v.number, e.number) AS episode FROM media_entries e JOIN media_volumes v ON v.id = e.media_volume_id ORDER BY 1"));
    }

    /** Has a person choose the provider's episode of the file on this episode. */
    private function answer(string $episode, string $providerId): void
    {
        self::assertSame(2, sscanf($episode, 'S%dE%d', $season, $number));
        $entry = $this->number("SELECT e.id FROM media_entries e JOIN media_volumes v ON v.id = e.media_volume_id WHERE v.number = {$season} AND e.number = {$number}");
        self::assertTrue($this->db()->exec("INSERT INTO metadataprovider_entry_matches (media_entry_id, service, state, provider_id, created_at, updated_at) VALUES ({$entry}, 'thetvdb', 'person', '{$providerId}', '2026-12-15 00:00:00', '2026-12-15 00:00:00')"));
    }

    /** @return array<string, string> The provider's episode a person chose, by episode. */
    private function answers(): array
    {
        $answers = [];
        foreach ($this->rows("SELECT printf('S%02dE%02d', v.number, e.number) AS episode, m.provider_id FROM metadataprovider_entry_matches m JOIN media_entries e ON e.id = m.media_entry_id
            JOIN media_volumes v ON v.id = e.media_volume_id WHERE m.state = 'person' ORDER BY 1") as $row) {
            $answers[RowCast::string($row['episode'] ?? null)] = RowCast::string($row['provider_id'] ?? null);
        }

        return $answers;
    }

    /** @return list<array<string, mixed>> */
    private function rows(string $sql): array
    {
        $result = $this->db()->query($sql);
        self::assertNotFalse($result);
        $rows = [];
        while (($row = $result->fetchArray(SQLITE3_ASSOC)) !== false) {
            $rows[] = $row;
        }

        return $rows;
    }

    /** @param list<string> $files */
    private function scan(array $files = []): void
    {
        $config = $this->container()->get(Config::class);
        self::assertInstanceOf(Config::class, $config);
        $config->runOptions()->beginRun(['directories' => [], 'files' => $files, 'run_all' => $files === []]);
        $scanner = $this->container()->get(LibraryScanner::class);
        self::assertInstanceOf(LibraryScanner::class, $scanner);
        $result = $scanner->scan(new ScanGates(reconcileFiles: true, populateMediaInfo: false), ScanStart::Person);
        self::assertTrue($result->isSuccess(), $result->getMessage());
    }

    /** Writes the file, and moves a rewritten file's modification time on, as a later download does. */
    private function write(string $path, string $bytes): string
    {
        if (!is_dir(dirname($path))) {
            mkdir(dirname($path), 0777, true);
        }
        $before = is_file($path) ? filemtime($path) : false;
        file_put_contents($path, $bytes);
        clearstatcache();
        if ($before !== false) {
            touch($path, $before + 10);
        }

        return $path;
    }

    private function openLibrary(): void
    {
        $this->root = str_replace('\\', '/', $this->createTemporaryDirectory('renamed-episode-scan'));
        $this->movies = $this->root . '/Movies';
        $this->series = $this->root . '/Series';
        mkdir($this->movies);
        mkdir($this->series);
        mkdir($this->root . '/trash');
        putenv(AppDataRoot::ENV_VAR . '=' . $this->root);
        AppDataRoot::resetForTests();
        file_put_contents($this->root . '/config.json', json_encode([
            'schema_version' => 4,
            'global_config'  => ['db_dir' => $this->root, 'trash_dir' => $this->root . '/trash', 'library_cache_size_mb' => 0],
            'libraries'      => [],
            'connections'    => [],
        ], JSON_THROW_ON_ERROR) . "\n");
        $config = new Config([], $this->root . '/config.json');
        $logger = new SpyLogger();
        $this->db = new SqliteConnection($this->root . '/tabularr.db');
        (new SqliteConnectionFactory())->configure($this->db, self::createStub(LoggerInterface::class));
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($this->db);
        $main->method('getDatabasePath')->willReturn($this->root . '/tabularr.db');
        $runtime = new RuntimeDatabase($logger, $this->root);
        $schema = new CacheSchema($logger);
        (new SchemaMigrator(
            new SystemMonotonicClock(),
            $main,
            $logger,
            $runtime,
            $schema,
            new MigrationState($this->root . '/migration.json'),
            new MigrationLock($this->root . '/migration.lock'),
        ))->migrate();

        $builder = new ContainerBuilder();
        $builder->addDefinitions(array_merge(
            Definitions\BackupDefinitions::definitions(),
            Definitions\ConnectionsDefinitions::definitions(),
            Definitions\CoreDefinitions::definitions(),
            Definitions\MediaInfoDefinitions::definitions(),
            Definitions\LibraryDefinitions::definitions(),
            Definitions\MediaServerDefinitions::definitions(),
            Definitions\MetadataProviderDefinitions::definitions(),
            Definitions\MediaProcessingDefinitions::definitions(),
            Definitions\RealtimeDefinitions::definitions(),
            Definitions\TasksDefinitions::definitions(),
            Definitions\UpdatesDefinitions::definitions(),
            Definitions\WebDefinitions::definitions(),
            Definitions\MediaManagerDefinitions::definitions(),
        ));
        $builder->addDefinitions([
            MainDatabase::class        => $main,
            Config::class              => $config,
            LoggerInterface::class     => $logger,
            RuntimeDatabase::class     => $runtime,
            CacheSchema::class         => $schema,
            LibraryRegistry::class     => FixedLibraryRegistry::withPaths([
                new LibraryPath($this->movies, 'movie', 1, null, false),
                new LibraryPath($this->series, 'series', 1, null, false),
            ]),
            ConnectionRegistry::class  => StubConnectionRegistry::empty(),
        ]);
        $this->container = $builder->build();
        $this->db->exec("INSERT INTO libraries (id, config_key, name) VALUES (1, 'movies', 'Movies'), (2, 'series', 'Series')");
        $this->db->exec("INSERT INTO library_paths (library_id, path, media_type, title_depth) VALUES (1, '" . $this->movies . "', 'movie', 1)");
        $this->db->exec("INSERT INTO library_paths (library_id, path, media_type, title_depth) VALUES (2, '" . $this->series . "', 'series', 1)");
    }

    private function container(): Container
    {
        self::assertNotNull($this->container);

        return $this->container;
    }

    private function db(): SqliteConnection
    {
        self::assertNotNull($this->db);

        return $this->db;
    }
}
