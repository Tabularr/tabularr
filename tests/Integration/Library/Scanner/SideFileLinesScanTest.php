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
use App\Library\Checksums\ChecksumReading;
use App\Library\Checksums\FileChecksumRepository;
use App\Library\Identity\MediaIdentityRepository;
use App\Library\Scanner\LibraryScanner;
use App\Library\ValueObjects\ScanGates;
use App\Library\ValueObjects\ScanStart;
use App\Web\Repositories\FileHistoryIdentities;
use App\Web\Repositories\FileHistoryRepository;
use DI\Container;
use DI\ContainerBuilder;
use PHPUnit\Framework\TestCase;
use Tests\Support\Config\FixedLibraryRegistry;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\StubConnectionRegistry;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Where a scan puts a side file, a subtitle or an NFO file, now that each side file has a line of
 * versions of its own: beside its video, which its line names, so a video's History lists only that
 * video's versions, with the episode alone where its name names no one copy of the episode, and with
 * a video no episode holds yet, so it follows the video onto its episode later. See
 * docs/MEDIA_IDENTITY.md "A side file has a line of its own".
 *
 * The scans are the real {@see LibraryScanner} over the application's container and a migrated
 * database, with the reconcile gate alone, so nothing asks a connection or a provider.
 */
final class SideFileLinesScanTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $root = '';
    private string $shows = '';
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
        $this->container = null;
        if ($this->db !== null) {
            $this->db->close();
            $this->db = null;
        }
        gc_collect_cycles();
        putenv($this->previousDataDir === false ? AppDataRoot::ENV_VAR : AppDataRoot::ENV_VAR . '=' . $this->previousDataDir);
        AppDataRoot::resetForTests();
        parent::tearDown();
    }

    /**
     * A video's History lists the video's own versions alone, and its subtitle and its NFO file
     * among the other files of its episode, because each side file is on a line of its own.
     */
    public function testAVideosHistoryListsOnlyThatVideosVersions(): void
    {
        $this->openLibrary();
        $video = $this->writeAt($this->shows . '/Show/Season 01/Show - S01E01 - Pilot.mkv');
        $this->writeAt($this->shows . '/Show/Season 01/Show - S01E01 - Pilot.en.srt');
        $this->writeAt($this->shows . '/Show/Season 01/Show - S01E01 - Pilot.nfo');
        $this->scan();

        $history = $this->container()->get(FileHistoryRepository::class);
        self::assertInstanceOf(FileHistoryRepository::class, $history);
        $read = $history->fetchFileHistoryByMediaFileId($this->fileId($video));
        self::assertTrue($read->isSuccess(), $read->getMessage());
        $lines = [];
        foreach ($read->getValue()['files'] as $file) {
            $lines[$this->relative($file['file_path'])] = $file['line'];
        }

        self::assertSame(['Shows/Show/Season 01/Show - S01E01 - Pilot.mkv'], array_keys(array_filter($lines, static fn(string $line): bool => $line === FileHistoryIdentities::OWN_LINE)), 'The video\'s line holds the video alone.');
        self::assertSame(1, RowCast::int($this->value('SELECT COUNT(*) FROM media_files WHERE media_item_id = ' . $this->itemOf($video))));
        self::assertArrayHasKey('Shows/Show/Season 01/Show - S01E01 - Pilot.en.srt', $lines, 'The subtitle is still listed, as a file of the episode.');
        self::assertArrayHasKey('Shows/Show/Season 01/Show - S01E01 - Pilot.nfo', $lines);
    }

    /**
     * A subtitle whose name starts with neither copy's name, beside two copies of its episode,
     * holds the episode and goes with neither copy, so nothing puts it on one copy's line by a guess.
     */
    public function testASideFileThatNamesNoOneCopyHoldsTheEpisodeAndNoCopysLine(): void
    {
        $this->openLibrary();
        $low = $this->writeAt($this->shows . '/Show/Season 01/Show - S01E02 - 720p.mkv');
        $high = $this->writeAt($this->shows . '/Show/Season 01/Show - S01E02 - 1080p.mkv');
        $subtitle = $this->writeAt($this->shows . '/Show/Season 01/Show - S01E02.en.srt');
        $this->scan();

        self::assertNotContains($this->itemOf($subtitle), [$this->itemOf($low), $this->itemOf($high)], 'The subtitle is on neither copy\'s line.');
        self::assertSame(['1x2'], $this->episodesOf($this->itemOf($subtitle)), 'The subtitle holds its episode.');
    }

    /**
     * A subtitle of a video that no episode holds yet, as a video named by its air date, goes with
     * that video, so it is on the episode once the video is, as when Sonarr's read places the video.
     */
    public function testASideFileOfAVideoWithNoEpisodeFollowsItOntoItsEpisode(): void
    {
        $this->openLibrary();
        $video = $this->writeAt($this->shows . '/Show/Season 01/Show - 2001-05-02 - The Visit.mkv');
        $subtitle = $this->writeAt($this->shows . '/Show/Season 01/Show - 2001-05-02 - The Visit.en.srt');
        $this->scan();
        self::assertSame([], $this->episodesOf($this->itemOf($video)), 'No episode holds the video yet.');

        $identity = $this->container()->get(MediaIdentityRepository::class);
        self::assertInstanceOf(MediaIdentityRepository::class, $identity);
        $titleId = RowCast::int($this->value('SELECT media_title_id FROM media_items WHERE id = ' . $this->itemOf($video)));
        $now = '2026-12-18 10:00:00';
        $volume = $identity->findOrCreateMediaVolume($titleId, 1, $now);
        $entry = $identity->findOrCreateMediaEntry($titleId, $volume, 5, $now);
        self::assertNotNull($entry);
        self::assertTrue($identity->replaceItemEntryLinks($this->itemOf($video), $titleId, [$entry], $now)->isSuccess());

        self::assertSame(['1x5'], $this->episodesOf($this->itemOf($video)));
        self::assertSame(['1x5'], $this->episodesOf($this->itemOf($subtitle)), 'The subtitle followed its video onto the episode.');
    }

    /**
     * A subtitle that arrives after its video was replaced under its own name borrows no checksum of
     * the video's earlier version, because the earlier versions a checksum is read from are those of
     * the subtitle's own line.
     */
    public function testASideFileBorrowsNoChecksumOfItsVideosEarlierVersion(): void
    {
        $this->openLibrary();
        $video = $this->writeAt($this->shows . '/Show/Season 01/Show - S01E03 - Name.mkv');
        $this->scan();
        $checksums = $this->container()->get(FileChecksumRepository::class);
        self::assertInstanceOf(FileChecksumRepository::class, $checksums);
        self::assertTrue($checksums->record($this->fileId($video), new ChecksumReading('crc32', 'cafebabe', 64, 1))->isSuccess());
        file_put_contents($video, $video . '#' . (++$this->contentSerial) . str_repeat('!', 96));
        touch($video, time() - 3600 + $this->contentSerial);
        clearstatcache(true, $video);
        $this->scan();
        $subtitle = $this->writeAt($this->shows . '/Show/Season 01/Show - S01E03 - Name.en.srt');
        $this->scan();

        self::assertSame('cafebabe', $checksums->forFile($this->fileId($video))->getValue()?->checksum, 'The video\'s new version lends from its earlier one.');
        self::assertNull($checksums->forFile($this->fileId($subtitle))->getValue(), 'The subtitle borrows nothing of the video.');
    }

    /**
     * A subtitle beside an extra names the extra and not the film, whose name a trailer's name starts
     * with, and a subtitle in the extras' own folder names the extra beside it. The film's own subtitle
     * names the film, and the extra's line gives each of its subtitles its key.
     */
    public function testASideFileBesideAnExtraNamesTheExtraAndNotTheFilm(): void
    {
        $this->openLibrary();
        $folder = $this->movies . '/Film (2001)';
        $film = $this->writeAt($folder . '/Film (2001).mkv');
        $filmSubtitle = $this->writeAt($folder . '/Film (2001).en.srt');
        $trailer = $this->writeAt($folder . '/Film (2001)-trailer.mkv');
        $trailerSubtitle = $this->writeAt($folder . '/Film (2001)-trailer.en.srt');
        $teaser = $this->writeAt($folder . '/Trailers/Teaser.mkv');
        $teaserSubtitle = $this->writeAt($folder . '/Trailers/Teaser.en.srt');
        $late = $this->writeAt($folder . '/Trailers/Late.en.srt');
        $this->scan();

        foreach ([$filmSubtitle => $film, $trailerSubtitle => $trailer, $teaserSubtitle => $teaser] as $subtitle => $video) {
            self::assertSame($this->itemOf($video), $this->videoOf($subtitle), basename($subtitle));
            self::assertSame($this->extraOf($video), $this->extraOf($subtitle), basename($subtitle));
        }
        self::assertNull($this->extraOf($film));
        self::assertNotNull($this->extraOf($trailer));
        self::assertNull($this->videoOf($late), 'The extra it names is not there yet.');

        $lateVideo = $this->writeAt($folder . '/Trailers/Late.mkv');
        $this->scan();

        self::assertSame($this->itemOf($lateVideo), $this->videoOf($late), 'The extra arrived after its subtitle.');
    }

    private function videoOf(string $path): ?int
    {
        return RowCast::nullableInt($this->value('SELECT video_item_id FROM media_items WHERE id = ' . $this->itemOf($path)));
    }

    private function extraOf(string $path): ?int
    {
        return RowCast::nullableInt($this->value('SELECT media_title_extra_id FROM media_items WHERE id = ' . $this->itemOf($path)));
    }

    private function openLibrary(): void
    {
        $this->root = str_replace('\\', '/', $this->createTemporaryDirectory('side-file-lines-scan'));
        $this->shows = $this->root . '/Shows';
        $this->movies = $this->root . '/Movies';
        mkdir($this->shows);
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
        $this->db = new SqliteConnection($this->root . '/tabularr.db');
        (new SqliteConnectionFactory())->configure($this->db, self::createStub(LoggerInterface::class));
        $logger = new SpyLogger();
        (new SchemaMigrator(
            new SystemMonotonicClock(),
            $this->mainDatabase(),
            $logger,
            new RuntimeDatabase($logger, $this->root),
            new CacheSchema($logger),
            new MigrationState($this->root . '/migration.json'),
            new MigrationLock($this->root . '/migration.lock'),
        ))->migrate();
        $this->db->exec("INSERT INTO libraries (id, config_key, name) VALUES (1, 'library', 'Library')");
        $this->db->exec("INSERT INTO library_paths (library_id, path, media_type, title_depth) VALUES (1, '" . $this->shows . "', 'series', 1), (1, '" . $this->movies . "', 'movie', 1)");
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
            MainDatabase::class        => $this->mainDatabase(),
            Config::class              => new Config([], $this->root . '/config.json'),
            LoggerInterface::class     => $logger,
            RuntimeDatabase::class     => new RuntimeDatabase($logger, $this->root),
            CacheSchema::class         => new CacheSchema($logger),
            LibraryRegistry::class     => FixedLibraryRegistry::withPaths([new LibraryPath($this->shows, 'series', 1, null, false), new LibraryPath($this->movies, 'movie', 1, null, false)]),
            ConnectionRegistry::class  => StubConnectionRegistry::empty(),
        ]);
        $this->container = $builder->build();
    }

    private function mainDatabase(): MainDatabase
    {
        self::assertNotNull($this->db);
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($this->db);
        $main->method('getDatabasePath')->willReturn($this->root . '/tabularr.db');

        return $main;
    }

    private function container(): Container
    {
        self::assertNotNull($this->container);

        return $this->container;
    }

    /** A plain scan of every library. */
    private function scan(): void
    {
        $config = $this->container()->get(Config::class);
        self::assertInstanceOf(Config::class, $config);
        $config->runOptions()->beginRun(['directories' => [], 'files' => [], 'run_all' => true]);
        $scanner = $this->container()->get(LibraryScanner::class);
        self::assertInstanceOf(LibraryScanner::class, $scanner);
        $result = $scanner->scan(new ScanGates(reconcileFiles: true), ScanStart::Person);
        self::assertTrue($result->isSuccess(), $result->getMessage());
    }

    private function writeAt(string $path): string
    {
        if (!is_dir(dirname($path))) {
            mkdir(dirname($path), 0777, true);
        }
        file_put_contents($path, $path . '#' . (++$this->contentSerial) . str_repeat('.', 64));

        return $path;
    }

    private function fileId(string $path): int
    {
        return RowCast::int($this->value("SELECT id FROM media_files WHERE deleted_at IS NULL AND file_path = '" . \SQLite3::escapeString($path) . "'"));
    }

    private function itemOf(string $path): int
    {
        return RowCast::int($this->value("SELECT media_item_id FROM media_files WHERE deleted_at IS NULL AND file_path = '" . \SQLite3::escapeString($path) . "'"));
    }

    /** @return list<string> The episodes line `$itemId` holds, as season x episode. */
    private function episodesOf(int $itemId): array
    {
        return array_map(
            static fn(array $row): string => RowCast::int($row['season']) . 'x' . RowCast::int($row['episode']),
            $this->rows('SELECT v.number AS season, e.number AS episode FROM media_entry_items ei
                         JOIN media_entries e ON e.id = ei.media_entry_id JOIN media_volumes v ON v.id = e.media_volume_id
                         WHERE ei.media_item_id = ' . $itemId . ' ORDER BY v.number, e.number'),
        );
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
