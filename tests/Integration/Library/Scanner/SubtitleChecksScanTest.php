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
use App\Library\Scanner\LibraryScanner;
use App\Library\ValueObjects\ScanGates;
use App\Library\ValueObjects\ScanStart;
use App\MediaInfo\Database\MediaInfoRepository;
use App\MediaInfo\Models\MediaInfoGeneral;
use App\MediaInfo\Models\MediaInfoRecord;
use App\MediaInfo\Models\MediaInfoText;
use App\MediaInfo\Services\MediaInfoService;
use App\MediaProcessing\Subtitles\Checks\NewSubtitleReason;
use App\MediaProcessing\Subtitles\Checks\NewSubtitleSource;
use App\MediaProcessing\Subtitles\Checks\SubtitleCheckKind;
use App\MediaProcessing\Subtitles\Checks\SubtitleChecks;
use DI\Container;
use DI\ContainerBuilder;
use PHPUnit\Framework\TestCase;
use Tests\Support\Config\FixedLibraryRegistry;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\StubConnectionRegistry;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The real {@see LibraryScanner} tells the subtitle checks about the files it finds: a library
 * path's first scan lists no subtitle, a later scan lists a new one, a renamed subtitle keeps
 * its row and its check, and a video or a subtitle replaced from outside puts a checked
 * subtitle back on the list.
 *
 * The scans run over the application's container and a migrated database, with the reconcile
 * gate alone, so nothing asks a connection or a provider.
 */
final class SubtitleChecksScanTest extends TestCase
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

    public function testTheFirstScanListsNothingAndALaterScanListsANewSubtitle(): void
    {
        $folder = $this->series . '/Severance (2022)/Season 01';
        $this->write($folder . '/Severance - S01E01.mkv', 'video one');
        $this->write($folder . '/Severance - S01E01.en.srt', self::cues('Hello'));

        $this->scan();
        self::assertSame([], $this->rows(), 'An existing library starts with no row.');

        $this->write($folder . '/Severance - S01E01.en.sdh.srt', self::cues('Hello [door]'));
        $this->write($folder . '/Severance - S01E01.fr.srt', self::cues('Bonjour'));
        $this->scan();

        self::assertSame([['Severance - S01E01.en.sdh.srt', 'scan', 'new', false]], $this->rows(), 'The French subtitle is left out, because Languages to List holds only English by default.');
    }

    /**
     * Bazarr 1.5.4 names only the video's folder when it calls its webhook, so the subtitle it
     * downloaded is found by the scan its trigger runs, and that scan lists it as Bazarr's and
     * hands its row to the run, which raises the toast of the download. The next scan lists what
     * it finds as its own again and hands no row.
     */
    public function testAScanToldToListSubtitlesAsBazarrsListsTheNewSubtitleFromBazarr(): void
    {
        $folder = $this->series . '/Severance (2022)/Season 01';
        $this->write($folder . '/Severance - S01E01.mkv', 'video one');
        $this->write($folder . '/Severance - S01E02.mkv', 'video two');
        $this->scan();

        $scanner = $this->container()->get(LibraryScanner::class);
        self::assertInstanceOf(LibraryScanner::class, $scanner);
        $this->write($folder . '/Severance - S01E01.en.srt', self::cues('Hello'));
        $scanner->listNewSubtitlesAs(NewSubtitleSource::Bazarr);
        $this->scan();
        $scanner->listNewSubtitlesAs(NewSubtitleSource::Scan);
        $downloaded = $scanner->takeBazarrArrivals();
        $this->write($folder . '/Severance - S01E02.en.srt', self::cues('Goodbye'));
        $this->scan();

        $listed = $this->db()->querySingle("SELECT n.id FROM media_new_subtitles n JOIN media_files mf ON mf.id = n.media_file_id WHERE mf.filename = 'Severance - S01E01.en.srt'");
        self::assertSame([$listed], $downloaded);
        self::assertSame([], $scanner->takeBazarrArrivals());

        self::assertSame([
            ['Severance - S01E01.en.srt', 'bazarr', 'new', false],
            ['Severance - S01E02.en.srt', 'scan', 'new', false],
        ], $this->rows());
    }

    public function testARenamedSubtitleKeepsItsCheckAndAReplacedVideoPutsItBack(): void
    {
        $folder = $this->series . '/Severance (2022)/Season 01';
        $video = $this->write($folder . '/Severance - S01E01.mkv', 'video one');
        $this->scan();
        $subtitle = $this->write($folder . '/Severance - S01E01.en.srt', self::cues('Hello'));
        $this->scan();
        $this->markAll();

        self::assertTrue(rename($subtitle, $folder . '/Severance - S01E01.English.srt'));
        $this->scan();
        self::assertSame([['Severance - S01E01.English.srt', 'scan', 'new', true]], $this->rows(), 'The rename keeps the row and its check.');

        $this->write($video, 'the video from another release, which is longer');
        $this->scan();
        self::assertSame([['Severance - S01E01.English.srt', 'scan', 'video_changed', false]], $this->rows());
    }

    public function testASubtitleReplacedFromOutsideWaitsAgain(): void
    {
        $folder = $this->series . '/Severance (2022)/Season 01';
        $this->write($folder . '/Severance - S01E01.mkv', 'video one');
        $this->scan();
        $subtitle = $this->write($folder . '/Severance - S01E01.en.srt', self::cues('Hello'));
        $this->scan();
        $this->markAll();

        $this->write($subtitle, self::cues('Hello, a better subtitle'));
        $this->scan();

        self::assertSame([['Severance - S01E01.en.srt', 'scan', 'subtitle_replaced', false]], $this->rows());
    }

    public function testARenamedVideoKeepsTheRowsOfItsTracksWithTheirChecks(): void
    {
        $folder = $this->series . '/Severance (2022)/Season 01';
        $video = $this->write($folder . '/Severance - S01E01.mkv', 'video one');
        $this->scan();
        $videoId = $this->liveFileId($video);
        $checks = $this->container()->get(SubtitleChecks::class);
        self::assertInstanceOf(SubtitleChecks::class, $checks);
        $english = $checks->trackArrived($videoId, 2, 'track:' . $videoId . ':uid:1001', NewSubtitleSource::Embedded);
        $french = $checks->trackArrived($videoId, 3, 'track:' . $videoId . ':uid:1002', NewSubtitleSource::Embedded);
        self::assertTrue($english->isSuccess() && $french->isSuccess());
        $englishId = $english->getValue()->newSubtitleId;
        self::assertNotNull($englishId);
        self::assertTrue($checks->markChecked([$englishId], SubtitleCheckKind::Marked)->isSuccess());

        self::assertTrue(rename($video, $folder . '/Severance - S01E01 - Good News About Hell.mkv'));
        $this->scan();

        self::assertSame([
            ['Severance - S01E01 - Good News About Hell.mkv', 'embedded', 'new', true],
            ['Severance - S01E01 - Good News About Hell.mkv', 'embedded', 'new', false],
        ], $this->rows(), 'The tracks follow the renamed video with their checks.');
    }

    /**
     * A video whose modification time changed and whose bytes did not, as after a media manager
     * set its date, gets a new row, and the rows of its tracks follow it with their checks while
     * List Embedded Subtitles is off too.
     */
    public function testAVideoWithANewDateAndTheSameBytesKeepsTheRowsOfItsTracksWithTheirChecks(): void
    {
        $folder = $this->series . '/Severance (2022)/Season 01';
        $video = $this->write($folder . '/Severance - S01E01.mkv', 'video one');
        $this->scan();
        $videoId = $this->liveFileId($video);
        $checks = $this->container()->get(SubtitleChecks::class);
        self::assertInstanceOf(SubtitleChecks::class, $checks);
        $english = $checks->trackArrived($videoId, 2, 'track:' . $videoId . ':uid:1001', NewSubtitleSource::Task, NewSubtitleReason::TimingChanged);
        $french = $checks->trackArrived($videoId, 3, 'track:' . $videoId . ':uid:1002', NewSubtitleSource::Task, NewSubtitleReason::TimingChanged);
        self::assertTrue($english->isSuccess() && $french->isSuccess());
        $englishId = $english->getValue()->newSubtitleId;
        self::assertNotNull($englishId);
        self::assertTrue($checks->markChecked([$englishId], SubtitleCheckKind::Marked)->isSuccess());

        $this->write($video, 'video one');
        $this->scan();

        $newId = $this->liveFileId($video);
        self::assertNotSame($videoId, $newId, 'The scan read the new date as a new version of the file.');
        self::assertSame(2, RowCast::int($this->db()->querySingle('SELECT count(*) FROM media_new_subtitles WHERE media_file_id = ' . $newId)));
        self::assertSame([
            ['Severance - S01E01.mkv', 'task', 'timing_changed', true],
            ['Severance - S01E01.mkv', 'task', 'timing_changed', false],
        ], $this->rows());
    }

    /**
     * A video the scan noted for its tracks, whose MediaInfo read failed in that scan, has its
     * tracks listed by the later scan whose gap fill reads it, and a scan after that reads
     * nothing MediaInfo filled in and lists nothing again.
     */
    public function testAVideoWhoseReadFailedIsListedWhenALaterScanReadsIt(): void
    {
        $config = $this->container()->get(Config::class);
        self::assertInstanceOf(Config::class, $config);
        $config->setDatabaseSettings([SubtitleChecks::ENABLED_SETTING => '1', SubtitleChecks::LIST_EMBEDDED_SETTING => '1', SubtitleChecks::LANGUAGES_SETTING => 'en']);
        $folder = $this->series . '/Severance (2022)/Season 01';
        $this->write($folder . '/Severance - S01E01.mkv', 'video one');
        $reads = $this->readMediaInfoOf($readable);
        $this->scan(populateMediaInfo: true);

        $video = $this->write($folder . '/Severance - S01E02.mkv', 'video two');
        $this->scan(populateMediaInfo: true);
        $videoId = $this->liveFileId($video);
        self::assertContains($videoId, $reads->getArrayCopy(), 'The scan tried to read the new video.');
        self::assertSame([], $this->rows(), 'The read failed, so no track is known yet.');

        $readable = $videoId;
        $reads->exchangeArray([]);
        $this->scan(populateMediaInfo: true);
        self::assertContains($videoId, $reads->getArrayCopy(), 'The gap fill read the video.');
        self::assertSame([['Severance - S01E02.mkv', 'embedded', 'new', false]], $this->rows(), 'The later scan listed the track.');

        $reads->exchangeArray([]);
        $this->scan(populateMediaInfo: true);
        self::assertNotContains($videoId, $reads->getArrayCopy(), 'A plain scan reads nothing an earlier scan filled in.');
        self::assertSame([['Severance - S01E02.mkv', 'embedded', 'new', false]], $this->rows(), 'The track is listed once.');
    }

    /**
     * Puts in the container a MediaInfo reader that fails every file but the one whose id
     * `$readable` holds when it reads, which it stores with one English subtitle track.
     *
     * @param-out int $readable
     * @return \ArrayObject<int, int> The ids each read was asked for.
     */
    private function readMediaInfoOf(?int &$readable): \ArrayObject
    {
        $readable = 0;
        $reads = new \ArrayObject();
        $repository = $this->container()->get(MediaInfoRepository::class);
        self::assertInstanceOf(MediaInfoRepository::class, $repository);
        $service = self::createStub(MediaInfoService::class);
        $service->method('populateForMediaFileIds')->willReturnCallback(
            static function (array $ids, ?callable $onFile = null) use (&$readable, $reads, $repository): array {
                $stats = ['processed' => 0, 'skipped' => 0, 'refreshed' => 0, 'failed' => 0, 'gone' => 0];
                foreach (array_filter($ids, is_int(...)) as $id) {
                    $reads->append($id);
                    if ($onFile !== null) {
                        $onFile($id, 'before');
                    }
                    if ($id !== $readable) {
                        $stats['failed']++;
                        if ($onFile !== null) {
                            $onFile($id, 'failed');
                        }
                        continue;
                    }
                    $stored = $repository->replaceRecord(new MediaInfoRecord(
                        general: new MediaInfoGeneral(mediaFileId: $id, sourceMtime: 1, sourceSize: 9),
                        textTracks: [new MediaInfoText(mediaFileId: $id, streamOrder: 2, trackId: 3, uniqueId: '1001', format: 'UTF-8', language: 'en', languageNormalized: 'en')],
                    ));
                    self::assertTrue($stored->isSuccess(), $stored->getMessage());
                    $stats['processed']++;
                    if ($onFile !== null) {
                        $onFile($id, 'after');
                    }
                }

                return $stats;
            },
        );
        $this->container()->set(MediaInfoService::class, $service);

        return $reads;
    }

    private function liveFileId(string $path): int
    {
        $statement = $this->db()->prepare('SELECT id FROM media_files WHERE file_path = :path AND deleted_at IS NULL');
        self::assertNotFalse($statement);
        $statement->bindValue(':path', $path, SQLITE3_TEXT);
        $result = $statement->execute();
        self::assertNotFalse($result);
        $row = $result->fetchArray(SQLITE3_ASSOC);
        self::assertIsArray($row);

        return RowCast::int($row['id'] ?? null);
    }

    /** @return list<array{0: string, 1: string, 2: string, 3: bool}> Each row's file name, source, reason, and whether it is checked. */
    private function rows(): array
    {
        $result = $this->db()->query('SELECT mf.filename, n.source_kind, n.reason_kind, n.checked_at FROM media_new_subtitles n JOIN media_files mf ON mf.id = n.media_file_id ORDER BY n.id');
        self::assertNotFalse($result);
        $rows = [];
        while (($row = $result->fetchArray(SQLITE3_ASSOC)) !== false) {
            $rows[] = [RowCast::string($row['filename'] ?? null), RowCast::string($row['source_kind'] ?? null), RowCast::string($row['reason_kind'] ?? null), ($row['checked_at'] ?? null) !== null];
        }

        return $rows;
    }

    private function markAll(): void
    {
        $checks = $this->container()->get(SubtitleChecks::class);
        self::assertInstanceOf(SubtitleChecks::class, $checks);
        $ids = [];
        $result = $this->db()->query('SELECT id FROM media_new_subtitles');
        self::assertNotFalse($result);
        while (($row = $result->fetchArray(SQLITE3_ASSOC)) !== false) {
            $ids[] = RowCast::int($row['id'] ?? null);
        }
        self::assertNotSame([], $ids);
        $marked = $checks->markChecked($ids, SubtitleCheckKind::Marked);
        self::assertTrue($marked->isSuccess(), $marked->getMessage());
    }

    private static function cues(string $text): string
    {
        return "1\n00:00:01,000 --> 00:00:04,000\n$text\n\n";
    }

    /** @param list<string> $directories */
    private function scan(array $directories = [], bool $populateMediaInfo = false): void
    {
        $config = $this->container()->get(Config::class);
        self::assertInstanceOf(Config::class, $config);
        $config->runOptions()->beginRun([
            'directories' => $directories,
            'files'       => [],
            'run_all'     => $directories === [],
        ]);
        $scanner = $this->container()->get(LibraryScanner::class);
        self::assertInstanceOf(LibraryScanner::class, $scanner);
        $result = $scanner->scan(new ScanGates(reconcileFiles: true, populateMediaInfo: $populateMediaInfo), ScanStart::Person);
        self::assertTrue($result->isSuccess(), $result->getMessage());
    }

    /** Writes the file, and gives a rewritten file another modification time, as a later download does. */
    private function write(string $path, string $bytes): string
    {
        if (!is_dir(dirname($path))) {
            mkdir(dirname($path), 0777, true);
        }
        $before = is_file($path) ? filemtime($path) : false;
        file_put_contents($path, $bytes);
        clearstatcache();
        if ($before !== false) {
            // An hour before its last time, so the scan reads it as changed and, past the file-use
            // check's hot window, as finished. A time ahead of the clock would count as a copy arriving.
            touch($path, $before - 3600);
        }

        return $path;
    }

    private function openLibrary(): void
    {
        $this->root = str_replace('\\', '/', $this->createTemporaryDirectory('subtitle-checks-scan'));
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
