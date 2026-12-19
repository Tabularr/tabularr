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
use App\Library\Extensions\ExtensionGroupService;
use App\Library\Models\ScanStats;
use App\Library\Scanner\LibraryScanner;
use App\Library\ValueObjects\ScanGates;
use App\Library\ValueObjects\ScanStart;
use App\Library\Watch\WatchEventMapper;
use DI\Container;
use DI\ContainerBuilder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Config\FixedLibraryRegistry;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\StubConnectionRegistry;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * In a music library a file that is neither audio nor video makes no title of its own. It joins
 * the album whose folder holds it, and otherwise is a file without a title until a track makes
 * the album. See docs/MEDIA_IDENTITY.md "A file without a title". A lyrics file named for a song
 * goes on the song's line, as a subtitle goes on its video's.
 *
 * The scans are the real {@see LibraryScanner} over the application's container and a migrated
 * database, with the reconcile gate alone, so nothing asks a connection or a provider. A watcher
 * event is the scan {@see WatchEventMapper} maps the changed path to.
 */
final class MusicFilesWithoutTitleTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $root = '';
    private string $music = '';
    private string $movies = '';
    private ?Container $container = null;
    private ?SqliteConnection $db = null;
    private string|false $previousDataDir = false;
    private int $contentSerial = 0;

    protected function setUp(): void
    {
        $this->previousDataDir = getenv(AppDataRoot::ENV_VAR);
    }

    protected function tearDown(): void
    {
        $this->closeLibrary();
        putenv($this->previousDataDir === false ? AppDataRoot::ENV_VAR : AppDataRoot::ENV_VAR . '=' . $this->previousDataDir);
        AppDataRoot::resetForTests();
        parent::tearDown();
    }

    /** An artist's own files make no album, and an album's cover joins the album its track made. */
    public function testAnArtistFolderHoldsNoAlbumAndACoverJoinsItsAlbum(): void
    {
        $this->openLibrary();
        $this->write('Kelp/artist.nfo');
        $this->write('Kelp/folder.jpg');
        $this->write('Kelp/Surface (2020)/01 - Tide.flac');
        $this->write('Kelp/Surface (2020)/cover.jpg');
        $this->write('Kelp/Surface (2020)/Scans/back.png');

        $this->scan();

        self::assertSame(['Music/Kelp/Surface (2020)'], $this->titlePaths());
        self::assertSame([
            'Music/Kelp/Surface (2020)/01 - Tide.flac'  => 'Music/Kelp/Surface (2020)',
            'Music/Kelp/Surface (2020)/Scans/back.png' => 'Music/Kelp/Surface (2020)',
            'Music/Kelp/Surface (2020)/cover.jpg'      => 'Music/Kelp/Surface (2020)',
            'Music/Kelp/artist.nfo'                    => null,
            'Music/Kelp/folder.jpg'                    => null,
        ], $this->fileTitles());
    }

    /** A picture walked before its album's first track joins the album the track's scan makes. */
    #[DataProvider('laterScans')]
    public function testAPictureSeenFirstJoinsTheAlbumOnceTheTrackIsThere(string $laterScan): void
    {
        $this->openLibrary();
        $cover = $this->write('Kelp/Surface (2020)/cover.jpg');
        $this->watcherEvent($cover);
        self::assertSame([], $this->titlePaths());
        self::assertSame(['Music/Kelp/Surface (2020)/cover.jpg' => null], $this->fileTitles());

        $track = $this->write('Kelp/Surface (2020)/01 - Tide.flac');
        $laterScan === 'watcher' ? $this->watcherEvent($track) : $this->scan();

        self::assertSame(['Music/Kelp/Surface (2020)'], $this->titlePaths());
        self::assertSame([
            'Music/Kelp/Surface (2020)/01 - Tide.flac' => 'Music/Kelp/Surface (2020)',
            'Music/Kelp/Surface (2020)/cover.jpg'      => 'Music/Kelp/Surface (2020)',
        ], $this->fileTitles());
        $coverItem = $this->value("SELECT i.kind FROM media_files f JOIN media_items i ON i.id = f.media_item_id WHERE f.filename = 'cover.jpg'");
        self::assertSame('companion', $coverItem, 'The cover takes the line a scan would give it.');
    }

    /** @return iterable<string, array{string}> */
    public static function laterScans(): iterable
    {
        yield 'the track\'s own watcher scan' => ['watcher'];
        yield 'the next plain scan' => ['plain'];
    }

    /** An album whose tracks go missing keeps its title, its cover, and the title's own rows. */
    public function testAnAlbumWhoseTracksGoMissingKeepsItsTitleAndCover(): void
    {
        $this->openLibrary();
        $track = $this->write('Kelp/Surface (2020)/01 - Tide.flac');
        $this->write('Kelp/Surface (2020)/cover.jpg');
        $this->scan();
        $titleId = RowCast::int($this->value('SELECT id FROM media_titles'));

        unlink($track);
        $this->scan();
        $this->scan();

        self::assertSame(['Music/Kelp/Surface (2020)'], $this->titlePaths());
        self::assertSame($titleId, RowCast::int($this->value('SELECT id FROM media_titles')));
        self::assertSame(['Music/Kelp/Surface (2020)/cover.jpg' => 'Music/Kelp/Surface (2020)'], $this->fileTitles());
    }

    /**
     * A file left without a title in a folder a title holds joins it on the next plain scan, as a
     * title a moved-folder claim moved there leaves its folder's pictures.
     */
    public function testAPlainScanJoinsAFileLeftWithoutTheTitleOfItsFolder(): void
    {
        $this->openLibrary();
        $this->write('Kelp/Surface (2020)/01 - Tide.flac');
        $this->write('Kelp/Surface (2020)/cover.jpg');
        $this->scan();
        self::assertNotNull($this->db);
        $this->db->exec("UPDATE media_files SET media_item_id = NULL WHERE filename = 'cover.jpg'");

        $stats = $this->scan();

        self::assertSame(1, $stats->getRelinked());
        self::assertSame('Music/Kelp/Surface (2020)', $this->fileTitles()['Music/Kelp/Surface (2020)/cover.jpg']);
    }

    /** A plain scan reads an unchanged file without a title from memory and writes nothing for it. */
    public function testAPlainScanPassesAnUnchangedFileWithoutATitle(): void
    {
        $this->openLibrary();
        $this->write('Kelp/artist.nfo');
        $this->write('Kelp/Surface (2020)/01 - Tide.flac');
        $this->scan();
        $files = $this->value('SELECT COUNT(*) FROM media_files');

        $stats = $this->scan();

        self::assertSame(2, $stats->getFastPathHits());
        self::assertSame(0, $stats->getSlowPathChecks());
        self::assertSame(0, $stats->getRelinked());
        self::assertSame($files, $this->value('SELECT COUNT(*) FROM media_files'));
    }

    /** A person's own audio extension makes a title, and a file type nobody knows makes none. */
    public function testAPersonsAudioExtensionMakesATitleAndAnUnknownTypeNone(): void
    {
        $this->openLibrary();
        $groups = $this->container()->get(ExtensionGroupService::class);
        self::assertInstanceOf(ExtensionGroupService::class, $groups);
        $audio = implode(', ', [...$groups->getMergedGroups()['audio'], 'dff']);
        self::assertTrue($groups->updateGroup('audio', $audio)->isSuccess());
        $this->write('Kelp/Deep (2021)/01 - Trench.dff');
        $this->write('Kelp/Odd (2022)/notes.xyz');
        $this->write('Kelp/Bare (2023)/README');

        $this->scan();

        self::assertSame(['Music/Kelp/Deep (2021)'], $this->titlePaths());
    }

    /**
     * Musepack, Speex, TAK, OptimFROG, M4B, AIFC, and DSF files are audio out of the box, so a scan
     * puts each into the album its folder holds, where the music tag tasks reach it.
     */
    public function testTheBuiltInAudioExtensionsMakeTheirAlbum(): void
    {
        $this->openLibrary();
        foreach (['mpc', 'spx', 'tak', 'ofr', 'm4b', 'aifc', 'dsf'] as $number => $extension) {
            $this->write('Kelp/Deep (2021)/0' . ($number + 1) . ' - Trench.' . $extension);
        }

        $this->scan();

        self::assertSame(['Music/Kelp/Deep (2021)'], $this->titlePaths());
        $titles = $this->fileTitles();
        self::assertCount(7, $titles);
        self::assertSame(['Music/Kelp/Deep (2021)'], array_values(array_unique($titles)));
    }

    /**
     * A whole album in one file with a cue sheet beside it links the file's line to each track the
     * sheet lists, in the sheet's order, names the tracks from the sheet, and the sheet's line goes
     * with the file. The sheet names the file it was ripped to, which was encoded to FLAC since. A
     * second plain scan changes nothing.
     */
    public function testAWholeAlbumInOneFileLinksEachTrackOfItsCueSheet(): void
    {
        $this->openLibrary();
        $this->write('Kelp/Live (2022)/Live.flac');
        $this->writeText('Kelp/Live (2022)/Live.cue', self::sheet('CDImage.wav'));

        $this->scan();

        self::assertSame([[1, 1, 1, 'Intro'], [1, 2, 2, 'Tide'], [1, 3, 3, null]], $this->tracksOf('Live.flac'));
        self::assertSame($this->tracksOf('Live.flac'), $this->tracksOf('Live.cue'), 'The cue sheet holds the tracks of its file.');
        self::assertSame($this->lineOf('Live.flac'), RowCast::int($this->value("SELECT i.video_item_id FROM media_files f JOIN media_items i ON i.id = f.media_item_id WHERE f.filename = 'Live.cue'")));
        $spans = $this->value('SELECT COUNT(*) FROM media_entry_item_spans');

        $this->scan();

        self::assertSame($spans, $this->value('SELECT COUNT(*) FROM media_entry_item_spans'));
        self::assertCount(3, $this->tracksOf('Live.flac'));
    }

    /** A cue sheet put beside a whole-album file an earlier scan read gives the file its tracks on the next plain scan. */
    public function testACueSheetAddedLaterGivesTheFileItsTracks(): void
    {
        $this->openLibrary();
        $this->write('Kelp/Live (2022)/Live.flac');
        $this->scan();
        self::assertSame([], $this->tracksOf('Live.flac'));

        $this->writeText('Kelp/Live (2022)/Live.cue', self::sheet('Live.flac'));
        $this->scan();

        self::assertCount(3, $this->tracksOf('Live.flac'));
    }

    /** A cue sheet of a rip split into one file for each track names one track for each file, which the tags decide. */
    public function testACueSheetOfARipSplitIntoTracksDecidesNothing(): void
    {
        $this->openLibrary();
        $this->write('Kelp/Live (2022)/01 - Intro.flac');
        $this->write('Kelp/Live (2022)/02 - Tide.flac');
        $this->writeText('Kelp/Live (2022)/Live.cue', "FILE \"01 - Intro.flac\" WAVE\n  TRACK 01 AUDIO\nFILE \"02 - Tide.flac\" WAVE\n  TRACK 02 AUDIO\n");

        $this->scan();

        self::assertSame([], $this->tracksOf('01 - Intro.flac'));
        self::assertSame([], $this->tracksOf('02 - Tide.flac'));
    }

    private static function sheet(string $fileName): string
    {
        return "REM DISCNUMBER 1\r\nTITLE \"Live\"\r\nFILE \"" . $fileName . "\" WAVE\r\n  TRACK 01 AUDIO\r\n    TITLE \"Intro\"\r\n    INDEX 01 00:00:00\r\n"
            . "  TRACK 02 AUDIO\r\n    TITLE \"Tide\"\r\n    INDEX 01 02:10:00\r\n  TRACK 03 AUDIO\r\n    INDEX 01 06:40:00\r\n";
    }

    /** @return list<array{int, int, int, ?string}> The disc, track, position, and name of each track the file's line links. */
    private function tracksOf(string $fileName): array
    {
        $tracks = [];
        foreach ($this->rows(
            "SELECT v.number AS disc, e.number AS track, l.position, e.name FROM media_files f
               JOIN media_entry_items l ON l.media_item_id = f.media_item_id
               JOIN media_entries e ON e.id = l.media_entry_id JOIN media_volumes v ON v.id = e.media_volume_id
              WHERE f.deleted_at IS NULL AND f.filename = '" . $fileName . "' ORDER BY l.position",
        ) as $row) {
            $tracks[] = [RowCast::int($row['disc']), RowCast::int($row['track']), RowCast::int($row['position']), RowCast::nullableString($row['name'])];
        }

        return $tracks;
    }

    private function lineOf(string $fileName): int
    {
        return RowCast::int($this->value("SELECT media_item_id FROM media_files WHERE deleted_at IS NULL AND filename = '" . $fileName . "'"));
    }

    /** The line of the song a side file names, or null where it names none. */
    private function songOf(string $fileName): ?int
    {
        $song = $this->value("SELECT i.video_item_id FROM media_files f JOIN media_items i ON i.id = f.media_item_id WHERE f.deleted_at IS NULL AND f.filename = '" . $fileName . "'");

        return $song === null ? null : RowCast::int($song);
    }

    private function writeText(string $relative, string $text): void
    {
        $path = $this->music . '/' . $relative;
        if (!is_dir(dirname($path))) {
            mkdir(dirname($path), 0777, true);
        }
        file_put_contents($path, $text);
    }

    /**
     * A lyrics file whose name begins with its song's file name names the song's line, whether the
     * scan finds the song first, both at once, or the lyrics first, and the album's cover names none.
     */
    public function testALyricsFileGoesOnItsSongsLine(): void
    {
        $this->openLibrary();
        $this->write('Kelp/Surface (2020)/01 - Tide.flac');
        $this->write('Kelp/Surface (2020)/02 - Tide Pool.flac');
        $this->write('Kelp/Surface (2020)/01 - Tide.lrc');
        $this->write('Kelp/Surface (2020)/02 - Tide Pool.en.lrc');
        $this->write('Kelp/Surface (2020)/cover.jpg');
        $this->write('Kelp/Depth (2021)/03 - Reef.lrc');

        $this->scan();

        self::assertSame($this->lineOf('01 - Tide.flac'), $this->songOf('01 - Tide.lrc'));
        self::assertSame($this->lineOf('02 - Tide Pool.flac'), $this->songOf('02 - Tide Pool.en.lrc'));
        self::assertNull($this->songOf('cover.jpg'));

        $this->write('Kelp/Depth (2021)/03 - Reef.mp3');
        $this->write('Kelp/Surface (2020)/03 - Current.ogg');
        $this->scan();
        $this->write('Kelp/Surface (2020)/03 - Current.lrc');
        $this->scan();

        self::assertSame($this->lineOf('03 - Reef.mp3'), $this->songOf('03 - Reef.lrc'));
        self::assertSame($this->lineOf('03 - Current.ogg'), $this->songOf('03 - Current.lrc'));
        self::assertSame($this->lineOf('01 - Tide.flac'), $this->songOf('01 - Tide.lrc'));
    }

    /** A loose track at artist level makes its own title, as before. */
    public function testALooseTrackInAnArtistFolderStillMakesATitle(): void
    {
        $this->openLibrary();
        $this->write('Kelp/Demo.mp3');
        $this->write('Kelp/Demo.lrc');

        $this->scan();

        self::assertSame(['Music/Kelp/Demo.mp3'], $this->titlePaths());
        self::assertSame(['Music/Kelp/Demo.lrc' => null, 'Music/Kelp/Demo.mp3' => 'Music/Kelp/Demo.mp3'], $this->fileTitles());
    }

    /** A movie library keeps making a title of a picture where no film is, as it always has. */
    public function testAMovieLibraryIsUnchanged(): void
    {
        $this->openLibrary();
        $this->writeAt($this->movies . '/Arrival (2016)/poster.jpg');

        $this->scan();

        self::assertSame(['Movies/Arrival (2016)'], $this->titlePaths());
    }

    /**
     * Random orders of file arrivals, watcher scans, plain scans, and rewrites end with the titles
     * and the file links one fresh scan of the final tree gives.
     */
    public function testAnyOrderOfScansAndWatcherEventsEndsAsAFreshScan(): void
    {
        $tree = self::tree();
        $this->openLibrary();
        foreach ($tree as $relative) {
            $this->write($relative);
        }
        $this->scan();
        $fresh = [$this->titlePaths(), $this->fileTitles()];
        self::assertContains('Music/Kelp/Surface (2020)', $fresh[0]);
        self::assertNotContains('Music/Kelp/artist.nfo', $fresh[0]);
        $this->closeLibrary();

        for ($seed = 1; $seed <= 16; $seed++) {
            mt_srand($seed);
            $this->openLibrary();
            $this->contentSerial = 0;
            $this->playRandomOrder($tree);

            self::assertSame($fresh, [$this->titlePaths(), $this->fileTitles()], 'Seed ' . $seed);
            $this->closeLibrary();
        }
    }

    /**
     * Writes the tree's files in a random order. Each file's watcher scan runs at once, later,
     * or never, and plain scans and rewrites of written files fall in between. A file whose
     * watcher scan never runs is written before a plain scan, so every file is covered.
     *
     * @param list<string> $tree
     */
    private function playRandomOrder(array $tree): void
    {
        shuffle($tree);
        /** @var list<string> $pending */
        $pending = [];
        $written = [];
        $uncovered = false;
        foreach ($tree as $relative) {
            $path = $this->write($relative);
            $written[] = $path;
            $roll = mt_rand(0, 9);
            if ($roll < 4) {
                $this->watcherEvent($path);
            } elseif ($roll < 8) {
                $pending[] = $path;
            } else {
                $uncovered = true;
            }
            if (mt_rand(0, 5) === 0 && $pending !== []) {
                $index = mt_rand(0, count($pending) - 1);
                $this->watcherEvent($pending[$index]);
                array_splice($pending, $index, 1);
            }
            if (mt_rand(0, 11) === 0) {
                $this->scan();
                $pending = [];
                $uncovered = false;
            }
            if (mt_rand(0, 6) === 0) {
                $picture = $written[mt_rand(0, count($written) - 1)];
                if (!self::isAudio($picture)) {
                    $this->rewrite($picture);
                    $pending[] = $picture;
                }
            }
        }
        shuffle($pending);
        foreach ($pending as $path) {
            $this->watcherEvent($path);
        }
        // Every file has had a watcher scan or a plain one since it was written, so a closing
        // plain scan changes nothing. Half of the orders run one, and so does one that left a
        // file to it.
        if ($uncovered || mt_rand(0, 1) === 0) {
            $this->scan();
        }
    }

    /** @return list<string> The final tree, relative to the music library. */
    private static function tree(): array
    {
        return [
            'Kelp/artist.nfo',
            'Kelp/folder.jpg',
            'Kelp/Surface (2020)/01 - Tide.flac',
            'Kelp/Surface (2020)/02 - Swell.flac',
            'Kelp/Surface (2020)/cover.jpg',
            'Kelp/Surface (2020)/Surface.cue',
            'Kelp/Surface (2020)/Scans/back.png',
            'Kelp/Kelp - Live.mp3',
            'Kelp/Only Art (2019)/cover.jpg',
            'Kelp/Single (2021)/01 - One.flac',
            'Kelp/Single (2021)/cover.jpg',
            'Kelp/Only Art (2019)/README',
            'Moss & Fern/artist.nfo',
            'Moss & Fern/Spores (2018)/01 - Cap.mp3',
            'Moss & Fern/Spores (2018)/folder.jpg',
            'Moss & Fern/Spores (2018)/Disc 2/01 - Stem.mp3',
            'Moss & Fern/Spores (2018)/Disc 2/cover.png',
        ];
    }

    private static function isAudio(string $path): bool
    {
        return in_array(strtolower(pathinfo($path, PATHINFO_EXTENSION)), ['flac', 'mp3'], true);
    }

    private function openLibrary(): void
    {
        $this->root = str_replace('\\', '/', $this->createTemporaryDirectory('music-files-without-title'));
        $this->music = $this->root . '/Music';
        $this->movies = $this->root . '/Movies';
        mkdir($this->music);
        mkdir($this->movies);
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
                new LibraryPath($this->music, 'music', 2, null, false),
                new LibraryPath($this->movies, 'movie', 1, null, false),
            ]),
            ConnectionRegistry::class  => StubConnectionRegistry::empty(),
        ]);
        $this->container = $builder->build();
        $this->db->exec("INSERT INTO libraries (id, config_key, name) VALUES (1, 'library', 'Library')");
        $this->db->exec("INSERT INTO library_paths (library_id, path, media_type, title_depth) VALUES (1, '" . $this->music . "', 'music', 2)");
        $this->db->exec("INSERT INTO library_paths (library_id, path, media_type, title_depth) VALUES (1, '" . $this->movies . "', 'movie', 1)");
    }

    private function closeLibrary(): void
    {
        $this->container = null;
        if ($this->db !== null) {
            $this->db->close();
            $this->db = null;
        }
        gc_collect_cycles();
    }

    private function container(): Container
    {
        self::assertNotNull($this->container);

        return $this->container;
    }

    /**
     * A plain scan of every library, or of the given folders and files.
     *
     * @param list<string> $directories
     * @param list<string> $files
     */
    private function scan(array $directories = [], array $files = []): ScanStats
    {
        $config = $this->container()->get(Config::class);
        self::assertInstanceOf(Config::class, $config);
        $config->runOptions()->beginRun([
            'directories' => $directories,
            'files'       => $files,
            'run_all'     => $directories === [] && $files === [],
        ]);
        $scanner = $this->container()->get(LibraryScanner::class);
        self::assertInstanceOf(LibraryScanner::class, $scanner);
        $result = $scanner->scan(new ScanGates(reconcileFiles: true), ScanStart::Person);
        self::assertTrue($result->isSuccess(), $result->getMessage());
        $stats = $result->getValue();
        self::assertInstanceOf(ScanStats::class, $stats);

        return $stats;
    }

    /** The scan the watcher queues for a changed path: its title folder, or the file at title depth. */
    private function watcherEvent(string $path): void
    {
        $target = WatchEventMapper::mapToScanFolder($path, [
            ['path' => $this->music, 'title_depth' => 2],
            ['path' => $this->movies, 'title_depth' => 1],
        ]);
        self::assertNotNull($target);
        is_dir($target) ? $this->scan([$target]) : $this->scan([], [$target]);
    }

    private function write(string $relative): string
    {
        return $this->writeAt($this->music . '/' . $relative);
    }

    private function writeAt(string $path): string
    {
        if (!is_dir(dirname($path))) {
            mkdir(dirname($path), 0777, true);
        }
        file_put_contents($path, $path . '#' . (++$this->contentSerial) . str_repeat('.', 64));

        return $path;
    }

    private function rewrite(string $path): void
    {
        file_put_contents($path, $path . '#' . (++$this->contentSerial) . str_repeat('!', 96));
        // Another time in the past, longer ago than the file-use check's hot window, so the scan reads
        // the file as changed and finished. A time ahead of the clock would count as a copy arriving.
        touch($path, time() - 3600 + $this->contentSerial);
        clearstatcache(true, $path);
    }

    /** @return list<string> Every title path, below the data root. */
    private function titlePaths(): array
    {
        $paths = [];
        foreach ($this->rows('SELECT title_path FROM media_titles ORDER BY title_path') as $row) {
            $paths[] = $this->relative(RowCast::string($row['title_path']));
        }

        return $paths;
    }

    /** @return array<string, string|null> Each live file's title path, below the data root. */
    private function fileTitles(): array
    {
        $titles = [];
        $paths = [];
        foreach ($this->rows(
            'SELECT f.file_path, t.title_path FROM media_files f
             LEFT JOIN media_items i ON i.id = f.media_item_id
             LEFT JOIN media_titles t ON t.id = i.media_title_id
             WHERE f.deleted_at IS NULL ORDER BY f.file_path',
        ) as $row) {
            $title = RowCast::nullableString($row['title_path']);
            $paths[] = $this->relative(RowCast::string($row['file_path']));
            $titles[$this->relative(RowCast::string($row['file_path']))] = $title === null ? null : $this->relative($title);
        }
        self::assertSame(array_values(array_unique($paths)), $paths, 'One live row per path.');

        return $titles;
    }

    private function relative(string $path): string
    {
        return substr($path, strlen($this->root) + 1);
    }

    private function value(string $sql): mixed
    {
        self::assertNotNull($this->db);

        return $this->db->querySingle($sql);
    }

    /** @return list<array<string, mixed>> */
    private function rows(string $sql): array
    {
        self::assertNotNull($this->db);
        $result = $this->db->query($sql);
        self::assertNotFalse($result);
        $rows = [];
        while (($row = $result->fetchArray(SQLITE3_ASSOC)) !== false) {
            $rows[] = $row;
        }
        $result->finalize();

        return $rows;
    }
}
