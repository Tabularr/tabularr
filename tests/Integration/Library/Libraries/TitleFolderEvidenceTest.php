<?php

declare(strict_types=1);

namespace Tests\Integration\Library\Libraries;

use App\Config\Config;
use App\Config\Model\Library;
use App\Config\Model\LibraryPath;
use App\Config\Model\TitleFolderException;
use App\Config\Registry\LibraryRegistry;
use App\Connections\Registry\Connection;
use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\SchemaMigrator;
use App\Core\Database\RuntimeDatabase;
use App\Core\Database\Schema\CacheSchema;
use App\Core\Database\Schema\RuntimeSchema;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Library\Libraries\LibraryPathDepthFinding;
use App\Library\Libraries\TitleFolderEvidence;
use App\Library\Libraries\TitleFolderEvidenceRepository;
use App\Library\Libraries\TitleFolderFinding;
use App\Library\Libraries\TitleFolderSignal;
use PHPUnit\Framework\TestCase;
use Tests\Support\MigrationStates;
use Tests\Support\StubConnectionRegistry;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The title folder evidence against the migrated schema: the record, the folders each signal
 * places, and the cases docs/LIBRARY_SCAN_CONTRACT.md "Title folder exceptions" leaves out.
 */
final class TitleFolderEvidenceTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const string NOW = '2026-10-29 12:00:00';

    private string $tempDir = '';

    private ?MainDatabase $mainDatabase = null;

    /** @var list<LibraryPath> */
    private array $paths = [];

    /** @var list<Connection> */
    private array $connections = [];

    protected function setUp(): void
    {
        $this->tempDir = $this->createTemporaryDirectory('title-folder-evidence');
        $this->runMigration();
        self::assertTrue($this->db()->exec("ATTACH DATABASE ':memory:' AS runtime"));
        foreach (RuntimeSchema::titleFolderEvidenceStatements() as $sql) {
            self::assertTrue($this->db()->exec($sql));
        }
        $this->db()->exec("INSERT INTO libraries (config_key, name, kind) VALUES ('tv', 'TV', 'library')");
        $this->paths = [self::path('/media/TV', 'series', 1)];
        $this->connections = [StubConnectionRegistry::connection('sonarr')];
    }

    protected function tearDown(): void
    {
        $this->mainDatabase = null;
    }

    /** A failed read keeps the folders of the last read and stamps the attempt. */
    public function testAFailedRootReadKeepsTheLastFolders(): void
    {
        $repository = $this->repository();
        self::assertTrue($repository->recordRootRead('sonarr', 'Sonarr', 'series', 1, ['/media/TV/Kids'], '2026-10-29 10:00:00')->isSuccess());
        self::assertTrue($repository->recordRootRead('sonarr', 'Sonarr', 'series', 1, null, self::NOW)->isSuccess());

        $reads = $repository->rootReads()->getValue();

        self::assertCount(1, $reads);
        self::assertSame(['/media/TV/Kids'], $reads[0]->rootFolders);
        self::assertSame(self::NOW, $reads[0]->readAt);
        self::assertSame(1, $reads[0]->titleDepth);
        self::assertSame('series', $reads[0]->itemLabel);
    }

    /**
     * A title whose path is a live video file of its own counts, and a title folder, a subtitle read
     * as a title, a deleted file, and a title under another path whose name starts the same do not.
     */
    public function testTitlesThatAreVideoFilesAreCountedUnderThePath(): void
    {
        foreach (['/media/TV/Example S01E01.mkv', '/media/TV/Example S01E02.mp4', '/media/TV/Example', '/media/TV/Example S01E01.en.srt',
            '/media/TV/Gone S01E01.mkv', '/media/TV 4K/Other S01E01.mkv'] as $titlePath) {
            $this->db()->exec("INSERT INTO media_titles (title, title_path, created_at, updated_at) VALUES ('t', '" . $titlePath . "', '" . self::NOW . "', '" . self::NOW . "')");
        }
        foreach (['/media/TV/Example S01E01.mkv', '/media/TV/Example S01E02.mp4', '/media/TV/Example/Season 01/S01E03.mkv',
            '/media/TV/Example S01E01.en.srt', '/media/TV/Gone S01E01.mkv', '/media/TV 4K/Other S01E01.mkv'] as $filePath) {
            $id = $this->seedFile($filePath);
            if (str_contains($filePath, 'Gone')) {
                $this->db()->exec("UPDATE media_files SET deleted_at = '2026-09-01 00:00:00' WHERE id = {$id}");
            }
        }

        $read = $this->repository()->titlesThatAreVideoFiles('/media/TV');

        self::assertTrue($read->isSuccess(), $read->getMessage());
        self::assertSame(['count' => 2, 'first' => '/media/TV/Example S01E01.mkv'], $read->getValue());
        self::assertSame(['count' => 0, 'first' => ''], $this->repository()->titlesThatAreVideoFiles('/media/Movies')->getValue());
    }

    /** A noted subfolder counts while a live file sits under it, and the prune removes it after. */
    public function testATaggedSubfolderWithoutLiveFilesIsPruned(): void
    {
        $repository = $this->repository();
        $this->seedFile('/media/TV/Kids/Bluey {tvdb-1}/Season 01/e01.mkv');
        $gone = $this->seedFile('/media/TV/Cartoons/Gone {tvdb-2}/e01.mkv');
        $this->db()->exec("UPDATE media_files SET deleted_at = '2026-09-01 00:00:00' WHERE id = {$gone}");
        self::assertTrue($repository->noteTaggedSubfolders(['/media/TV/Kids/Bluey {tvdb-1}', '/media/TV/Cartoons/Gone {tvdb-2}'], self::NOW)->isSuccess());

        self::assertSame(['/media/TV/Kids/Bluey {tvdb-1}'], $repository->liveTaggedSubfolders()->getValue());
        self::assertSame(1, $repository->pruneTaggedSubfolders()->getValue());
        self::assertSame(1, (int) $this->db()->querySingle('SELECT COUNT(*) FROM runtime.scan_tagged_subfolders'));
    }

    /**
     * A title folder keeps one tagged subfolder across scans, because every page render reads
     * each row, and 35,707 rows for one path read one level too shallow cost 450 ms of seeks.
     * A row deeper in the folder does not stand in for it.
     */
    public function testATitleFolderKeepsOneTaggedSubfolderAcrossScans(): void
    {
        $repository = $this->repository();
        self::assertTrue($repository->noteTaggedSubfolders(['/media/TV/Kids/Bluey {tvdb-1}', '/media/TV/Kids/Deep/Show {tvdb-4}'], self::NOW)->isSuccess());
        self::assertTrue($repository->noteTaggedSubfolders(['/media/TV/Kids/Peppa {tvdb-2}', '/media/TV/Kids/Bluey {tvdb-1}'], self::NOW)->isSuccess());
        self::assertTrue($repository->noteTaggedSubfolders(['/media/TV/Cartoons/Hey Duggee {tvdb-3}'], self::NOW)->isSuccess());

        $result = $this->db()->query('SELECT subfolder_path FROM runtime.scan_tagged_subfolders ORDER BY subfolder_path');
        self::assertNotFalse($result);
        $rows = [];
        while (($row = $result->fetchArray(SQLITE3_ASSOC)) !== false) {
            $rows[] = $row['subfolder_path'];
        }

        self::assertSame(['/media/TV/Cartoons/Hey Duggee {tvdb-3}', '/media/TV/Kids/Bluey {tvdb-1}', '/media/TV/Kids/Deep/Show {tvdb-4}'], $rows);
    }

    /** The direct child test cuts in bytes, so a row two folders down a non-ASCII folder still does not stand in for one. */
    public function testADeeperRowUnderANonAsciiFolderDoesNotStandIn(): void
    {
        $repository = $this->repository();
        self::assertTrue($repository->noteTaggedSubfolders(['/media/TV/ÑÑÑ/X/Show {tvdb-4}'], self::NOW)->isSuccess());
        self::assertTrue($repository->noteTaggedSubfolders(['/media/TV/ÑÑÑ/Bluey {tvdb-1}'], self::NOW)->isSuccess());

        self::assertSame(2, (int) $this->db()->querySingle('SELECT COUNT(*) FROM runtime.scan_tagged_subfolders'));
    }

    /** A Sonarr root folder directly under a path read one title per folder places its series below it. */
    public function testASonarrRootFolderUnderThePathIsFound(): void
    {
        self::assertTrue($this->repository()->recordRootRead('sonarr', 'Sonarr', 'series', 1, ['/media/TV/Kids', '/media/TV'], self::NOW)->isSuccess());

        $findings = $this->evidence()->findings() ?? [];

        self::assertEquals([new TitleFolderFinding('/media/TV', 'Kids', 1, TitleFolderSignal::RootFolder, 'Sonarr', 'series')], $findings);
        self::assertSame('Sonarr keeps series in it', $findings[0]->reason());
    }

    /** The exception clears the finding at once, and the folder list still reads the signal. */
    public function testAnExceptionClearsTheFinding(): void
    {
        self::assertTrue($this->repository()->recordRootRead('sonarr', 'Sonarr', 'series', 1, ['/media/TV/Kids'], self::NOW)->isSuccess());
        $this->paths = [self::path('/media/TV', 'series', 1, [new TitleFolderException('Kids', 1)])];

        self::assertSame([], $this->evidence()->findings());
        self::assertSame(['kids'], array_map('strtolower', array_keys($this->evidence()->forPath('/media/TV'))));
    }

    /** A root folder two folders down, outside every path, or of a disabled connection places nothing. */
    public function testRootFoldersOutsideTheRuleAreLeftOut(): void
    {
        self::assertTrue($this->repository()->recordRootRead('sonarr', 'Sonarr', 'series', 1, ['/media/TV/Kids/Animated', '/media/Other/Kids'], self::NOW)->isSuccess());
        self::assertTrue($this->repository()->recordRootRead('radarr', 'Radarr', 'movies', 1, ['/media/TV/Films'], self::NOW)->isSuccess());
        $this->connections = [
            StubConnectionRegistry::connection('sonarr'),
            StubConnectionRegistry::connection('radarr', enabled: false),
        ];

        self::assertSame([], $this->evidence()->findings());
    }

    /** A Lidarr root folder keeps artist folders of albums, so its folder reads one folder down. */
    public function testALidarrRootFolderReadsOneFolderDown(): void
    {
        $this->paths = [self::path('/media/Music', 'music', 2)];
        $this->connections = [StubConnectionRegistry::connection('lidarr')];
        self::assertTrue($this->repository()->recordRootRead('lidarr', 'Lidarr', 'artists', 2, ['/media/Music/Lossless'], self::NOW)->isSuccess());

        $findings = $this->evidence()->findings() ?? [];

        self::assertCount(1, $findings);
        self::assertSame(['Lossless', 2, 1], [$findings[0]->folder, $findings[0]->titleDepth, $findings[0]->readDepth]);
    }

    /** The findings follow the configured paths and then the folders, whatever connection read them first. */
    public function testFindingsFollowThePathsAndThenTheFolders(): void
    {
        $this->paths = [self::path('/media/TV', 'series', 1), self::path('/media/Movies', 'movie', 1)];
        $this->connections = [StubConnectionRegistry::connection('radarr'), StubConnectionRegistry::connection('sonarr')];
        self::assertTrue($this->repository()->recordRootRead('radarr', 'Radarr', 'movies', 1, ['/media/Movies/Kids'], self::NOW)->isSuccess());
        self::assertTrue($this->repository()->recordRootRead('sonarr', 'Sonarr', 'series', 1, ['/media/TV/Kids', '/media/TV/Anime'], self::NOW)->isSuccess());

        $placed = array_map(
            static fn(TitleFolderFinding $finding): string => $finding->libraryPath . '/' . $finding->folder,
            $this->evidence()->findings() ?? [],
        );

        self::assertSame(['/media/TV/Anime', '/media/TV/Kids', '/media/Movies/Kids'], $placed);
    }

    /** A Radarr root folder under a path already read one folder down raises nothing. */
    public function testARootFolderTheLayoutAlreadyReadsRaisesNothing(): void
    {
        $this->paths = [self::path('/media/Videos', 'movie', 2)];
        $this->connections = [StubConnectionRegistry::connection('radarr')];
        self::assertTrue($this->repository()->recordRootRead('radarr', 'Radarr', 'movies', 1, ['/media/Videos/English'], self::NOW)->isSuccess());

        self::assertSame([], $this->evidence()->findings());
    }

    /** A folder without an id holding a tagged subfolder places its titles below it, and a tagged one does not. */
    public function testATaggedSubfolderOfAnUntaggedFolderIsFound(): void
    {
        $this->seedFile('/media/TV/Kids/Bluey {tvdb-1}/Season 01/e01.mkv');
        $this->seedFile('/media/TV/Show {tvdb-9}/Show {tvdb-9} Extras/e01.mkv');
        self::assertTrue($this->repository()->noteTaggedSubfolders(['/media/TV/Kids/Bluey {tvdb-1}', '/media/TV/Show {tvdb-9}/Show {tvdb-9} Extras'], self::NOW)->isSuccess());

        $findings = $this->evidence()->findings() ?? [];

        self::assertEquals([new TitleFolderFinding('/media/TV', 'Kids', 1, TitleFolderSignal::FolderIds, 'Bluey {tvdb-1}')], $findings);
        self::assertSame('its subfolders carry IDs, such as Bluey {tvdb-1}', $findings[0]->reason());
    }

    /** A tagged subfolder of a deeper title would move its siblings too, so it places nothing. */
    public function testATaggedSubfolderOfADeeperTitleIsLeftOut(): void
    {
        $this->paths = [self::path('/media/Videos', 'movie', 2)];
        $this->seedFile('/media/Videos/English/Kids/Film (2000) {tmdb-1}/f.mkv');
        self::assertTrue($this->repository()->noteTaggedSubfolders(['/media/Videos/English/Kids/Film (2000) {tmdb-1}'], self::NOW)->isSuccess());

        self::assertSame([], $this->evidence()->findings());
    }

    /** Two signals that disagree about one folder place nothing. */
    public function testDisagreeingSignalsPlaceNothing(): void
    {
        self::assertTrue($this->repository()->recordRootRead('sonarr', 'Sonarr', 'series', 2, ['/media/TV/Kids'], self::NOW)->isSuccess());
        $this->seedFile('/media/TV/Kids/Bluey {tvdb-1}/e01.mkv');
        self::assertTrue($this->repository()->noteTaggedSubfolders(['/media/TV/Kids/Bluey {tvdb-1}'], self::NOW)->isSuccess());

        self::assertSame([], $this->evidence()->findings());
    }

    /** A music path that is itself a Lidarr root folder and reads its titles directly under it is found. */
    public function testAPathThatIsARootFolderAtAnotherDepthIsFound(): void
    {
        $this->paths = [self::path('/media/TV', 'series', 1), self::path('/media/Music', 'music', 1)];
        $this->connections = [StubConnectionRegistry::connection('lidarr'), StubConnectionRegistry::connection('sonarr')];
        self::assertTrue($this->repository()->recordRootRead('lidarr', 'Lidarr', 'artists', 2, ['/media/Music/'], self::NOW)->isSuccess());
        self::assertTrue($this->repository()->recordRootRead('sonarr', 'Sonarr', 'series', 1, ['/media/TV'], self::NOW)->isSuccess());

        self::assertEquals([new LibraryPathDepthFinding('/media/Music', 'music', 2, 1, 'Lidarr', 'artists')], $this->evidence()->pathFindings());
        self::assertSame([], $this->evidence()->findings());
    }

    /** A path read at its manager's depth, a disabled connection and two disagreeing reads raise nothing. */
    public function testAPathFindingNeedsOneEnabledReadThatDisagreesWithThePath(): void
    {
        $this->paths = [self::path('/media/Music', 'music', 2), self::path('/media/Mixed', 'unknown', 1), self::path('/media/Old', 'music', 1)];
        $this->connections = [
            StubConnectionRegistry::connection('lidarr'),
            StubConnectionRegistry::connection('sonarr'),
            StubConnectionRegistry::connection('lidarr-old', enabled: false),
        ];
        self::assertTrue($this->repository()->recordRootRead('lidarr', 'Lidarr', 'artists', 2, ['/media/Music', '/media/Mixed'], self::NOW)->isSuccess());
        self::assertTrue($this->repository()->recordRootRead('sonarr', 'Sonarr', 'series', 1, ['/media/Mixed'], self::NOW)->isSuccess());
        self::assertTrue($this->repository()->recordRootRead('lidarr-old', 'Lidarr Old', 'artists', 2, ['/media/Old'], self::NOW)->isSuccess());

        self::assertSame([], $this->evidence()->pathFindings());
    }

    /** @param list<TitleFolderException> $exceptions */
    private static function path(string $path, string $mediaType, int $titleDepth, array $exceptions = []): LibraryPath
    {
        return new LibraryPath($path, $mediaType, $titleDepth, null, false, titleFolderExceptions: $exceptions);
    }

    /**
     * Findings drawn from reads that failed are not known, so they are null rather than none, and
     * the health checks that ask say what Tabularr could not check.
     */
    public function testFindingsFromAReadThatFailedAreNotKnown(): void
    {
        foreach (['rootReads', 'liveTaggedSubfolders'] as $failing) {
            $repository = self::createStub(TitleFolderEvidenceRepository::class);
            $repository->method('rootReads')->willReturn($failing === 'rootReads' ? Result::databaseFailure('locked') : Result::successWithArray([]));
            $repository->method('liveTaggedSubfolders')->willReturn($failing === 'liveTaggedSubfolders' ? Result::databaseFailure('locked') : Result::successWithArray([]));
            $libraries = self::createStub(LibraryRegistry::class);
            $libraries->method('getLibraries')->willReturn([new Library('lib', 'Library', '', $this->paths)]);
            $evidence = new TitleFolderEvidence($repository, $libraries, StubConnectionRegistry::of($this->connections), new ResultHandler(self::createStub(LoggerInterface::class)));

            self::assertNull($evidence->findings(), $failing . ' failed, so the folders are not known.');
            if ($failing === 'rootReads') {
                self::assertNull($evidence->pathFindings(), 'The root folder reads failed, so the paths are not known.');
            }
        }
    }

    private function evidence(): TitleFolderEvidence
    {
        $libraries = self::createStub(LibraryRegistry::class);
        $libraries->method('getLibraries')->willReturn([new Library('lib', 'Library', '', $this->paths)]);

        return new TitleFolderEvidence(
            $this->repository(),
            $libraries,
            StubConnectionRegistry::of($this->connections),
            new ResultHandler(self::createStub(LoggerInterface::class)),
        );
    }

    private function repository(): TitleFolderEvidenceRepository
    {
        return new TitleFolderEvidenceRepository($this->mainDatabase(), new SqliteRunnerFactory(), self::createStub(LoggerInterface::class));
    }

    private function seedFile(string $filePath): int
    {
        $db = $this->db();
        $stmt = $db->prepare(
            "INSERT INTO media_files (library_id, file_path, filename, file_extension, file_size, file_mtime, created_at)
             VALUES (1, :path, :name, :ext, 1000, 1748000000, '2026-01-01 00:00:00')",
        );
        self::assertNotFalse($stmt);
        $stmt->bindValue(':path', $filePath, SQLITE3_TEXT);
        $stmt->bindValue(':name', basename($filePath), SQLITE3_TEXT);
        $stmt->bindValue(':ext', pathinfo($filePath, PATHINFO_EXTENSION), SQLITE3_TEXT);
        $stmt->execute();

        return (int) $db->lastInsertRowID();
    }

    private function db(): SqliteConnection
    {
        return $this->mainDatabase()->getDb();
    }

    private function mainDatabase(): MainDatabase
    {
        if ($this->mainDatabase !== null) {
            return $this->mainDatabase;
        }

        $config = self::createStub(Config::class);
        $config->method('getDbDir')->willReturn($this->tempDir);
        $this->mainDatabase = new MainDatabase(new \App\Core\Utils\SystemMonotonicClock(), $config, self::createStub(LoggerInterface::class));

        return $this->mainDatabase;
    }

    private function runMigration(): void
    {
        $runtime = self::createStub(RuntimeDatabase::class);
        $runtime->method('ensureAttached')
            ->willReturn(Result::success('attached.', LogLevel::Debug)->withCategory('RuntimeDatabase'));
        $cache = self::createStub(CacheSchema::class);
        $cache->method('ensure')
            ->willReturn(Result::success('ensured.', LogLevel::Debug)->withCategory('CacheSchema'));

        (new SchemaMigrator(
            new \App\Core\Utils\SystemMonotonicClock(),
            $this->mainDatabase(),
            self::createStub(LoggerInterface::class),
            $runtime,
            $cache,
            MigrationStates::temporary(),
            MigrationStates::temporaryLock(),
        ))->migrate();
    }
}
