<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Scanner;

use App\Config\Config;
use App\Config\Model\Library;
use App\Config\Model\LibraryPath;
use App\Config\Model\MediaKind;
use App\Config\Model\MountMap;
use App\Config\Registry\LibraryRegistry;
use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\SchemaMigrator;
use App\Core\Database\RuntimeDatabase;
use App\Core\Database\Schema\CacheSchema;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\MountMapResolver;
use App\Core\Utils\RowCast;
use App\Library\Factories\EpisodeParserFactory;
use App\Library\Factories\LibraryOptionsFactory;
use App\Library\Identity\MediaIdentityRepository;
use App\Library\Identity\MediaItemIdentityResolver;
use App\Library\Paths\MediaTypeClassifier;
use App\Library\Paths\TitlePathResolver;
use App\Library\Scanner\FilmFileRoleParser;
use App\Library\Scanner\MediaKindEntryParsers;
use App\Library\Scanner\ScanTitlePathCache;
use App\Library\Scanner\SeriesEntryParser;
use App\Library\Scanner\TitleMetadataParser;
use App\Library\ValueObjects\LibraryScanOptions;
use PHPUnit\Framework\TestCase;
use Tests\Support\MigrationStates;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Loose files at title depth each get their own media_titles row when a scan resolves them.
 *
 * It runs the chain a scan runs, over a real database: the scan-scoped title-path cache, the
 * title-metadata parser and the title find-or-create, in the order
 * {@see \App\Library\Scanner\ScannedFilePipeline::resolveItemIdentity()} runs them. Only
 * the filesystem walk and the library registry are stood in for, because the defect is in what
 * the cache remembers rather than in what the walk hands it.
 *
 * {@see ScanTitlePathCache} memoized the title path by the file's parent directory with no
 * exclusion, so under a movie root of loose films the second file took the first file's path as
 * its `title_path` and the whole root collapsed onto one title named after whichever film the
 * walk reached first. The lab measured the same shape over ten loose episodes and scored it
 * a pass.
 */
final class LooseFileTitleResolutionTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $tempDir;
    private string $moviesDir;
    private string $seriesDir;
    private string $now = '2026-09-17 10:00:00';

    protected function setUp(): void
    {
        $this->tempDir = $this->createTemporaryDirectory('loose-file-titles');
        $this->moviesDir = str_replace('\\', '/', $this->tempDir) . '/Movies';
        $this->seriesDir = str_replace('\\', '/', $this->tempDir) . '/Series';
        mkdir($this->moviesDir, 0777, true);
        mkdir($this->seriesDir, 0777, true);
        $this->runMigration();
    }

    public function testThreeLooseFilmsUnderAMovieRootScanToThreeTitles(): void
    {
        $films = [
            $this->moviesDir . '/5.Centimeters.Per.Second.2007.1080p.BluRay.x264-GROUP.mkv',
            $this->moviesDir . '/A.Letter.to.Momo.2012.JAPANESE.1080p.BluRay.H264.AAC-VXT.mp4',
            $this->moviesDir . '/Angels.Egg.1985.1080p.BluRay.x264-GROUP.mkv',
        ];

        $titleIds = $this->scanTitles($films);

        self::assertCount(3, array_unique($titleIds), 'Each loose film is its own title.');
        self::assertSame(3, $this->countTitles());
        self::assertSame($films, $this->titlePaths(), 'Each title_path names the file it is.');
    }

    public function testEachLooseTitleIsNamedAfterItsOwnFile(): void
    {
        $this->scanTitles([
            $this->moviesDir . '/5.Centimeters.Per.Second.2007.1080p.BluRay.x264-GROUP.mkv',
            $this->moviesDir . '/A.Letter.to.Momo.2012.JAPANESE.1080p.BluRay.H264.AAC-VXT.mp4',
        ]);

        self::assertSame(
            ['5 Centimeters Per Second' => 2007, 'A Letter to Momo' => 2012],
            $this->titlesByName(),
        );
    }

    public function testLooseEpisodesUnderASeriesRootEachGetATitle(): void
    {
        // The lab's shape. Ten loose episodes under one series root are ten titles, all
        // named `56 Days`, which is the split the parser predicts and the run did not see.
        $episodes = [];
        for ($number = 1; $number <= 10; $number++) {
            $episodes[] = sprintf('%s/56.Days.S01E%02d.1080p.WEB-DL-GROUP.mkv', $this->seriesDir, $number);
        }

        $this->scanTitles($episodes);

        self::assertSame(10, $this->countTitles());
        self::assertSame($episodes, $this->titlePaths());
        self::assertSame(['56 Days' => 10], $this->titleNameCounts());
    }

    public function testAFolderTitleStillHoldsEveryFileBeneathIt(): void
    {
        // The control. The change must not split a title whose files sit under a title folder,
        // which is every Servarr-named library.
        $this->scanTitles([
            $this->seriesDir . '/56 Days (2026) {tvdb-443312}/Season 01/56 Days - S01E01.mkv',
            $this->seriesDir . '/56 Days (2026) {tvdb-443312}/Season 01/56 Days - S01E02.mkv',
            $this->seriesDir . '/56 Days (2026) {tvdb-443312}/Season 02/56 Days - S02E01.mkv',
        ]);

        self::assertSame(1, $this->countTitles());
        self::assertSame(['56 Days' => 1], $this->titleNameCounts());
    }

    /**
     * Resolves each path the way a scan does and returns the media_title_id per file.
     *
     * @param list<string> $filePaths
     * @return list<int>
     */
    private function scanTitles(array $filePaths): array
    {
        $resolver = new TitlePathResolver($this->libraryRegistry(), $this->mountMapResolver());
        $cache = new ScanTitlePathCache($resolver, self::createStub(LoggerInterface::class));
        $parser = new TitleMetadataParser(self::createStub(LoggerInterface::class), $this->libraryRegistry());
        $identity = $this->mediaItemIdentityResolver();

        $titleIds = [];
        foreach ($filePaths as $filePath) {
            $titlePath = $cache->resolve($filePath);
            self::assertNotSame('', $titlePath, 'The library must own ' . $filePath);
            $titleIds[] = $identity->resolveTitleId($titlePath, $parser->parse($titlePath, $filePath), $this->now)->id;
        }

        return $titleIds;
    }

    private function countTitles(): int
    {
        return (int) $this->db()->querySingle('SELECT COUNT(*) FROM media_titles');
    }

    /** @return list<string> */
    private function titlePaths(): array
    {
        $paths = [];
        $result = $this->db()->query('SELECT title_path FROM media_titles ORDER BY id');
        self::assertNotFalse($result);
        while ($row = $result->fetchArray(SQLITE3_ASSOC)) {
            $paths[] = RowCast::string($row['title_path'] ?? null);
        }
        $result->finalize();

        return $paths;
    }

    /** @return array<string, int> Title name to release year. */
    private function titlesByName(): array
    {
        $titles = [];
        $result = $this->db()->query('SELECT title, release_year FROM media_titles ORDER BY id');
        self::assertNotFalse($result);
        while ($row = $result->fetchArray(SQLITE3_ASSOC)) {
            $titles[RowCast::string($row['title'] ?? null)] = RowCast::int($row['release_year'] ?? null);
        }
        $result->finalize();

        return $titles;
    }

    /** @return array<string, int> Title name to the number of rows carrying it. */
    private function titleNameCounts(): array
    {
        $counts = [];
        $result = $this->db()->query('SELECT title, COUNT(*) AS n FROM media_titles GROUP BY title ORDER BY title');
        self::assertNotFalse($result);
        while ($row = $result->fetchArray(SQLITE3_ASSOC)) {
            $counts[RowCast::string($row['title'] ?? null)] = RowCast::int($row['n'] ?? null);
        }
        $result->finalize();

        return $counts;
    }

    private function mediaItemIdentityResolver(): MediaItemIdentityResolver
    {
        $logger = self::createStub(LoggerInterface::class);
        $repository = new MediaIdentityRepository($this->mainDatabase(), $logger, new SqliteRunnerFactory());

        return new MediaItemIdentityResolver(
            $repository,
            new MediaTypeClassifier($this->libraryRegistry()),
            // Strict notations and no season folder, which is what every library path
            // reads unless it opts in, and what these tests measure.
            new MediaKindEntryParsers(new SeriesEntryParser(
                new EpisodeParserFactory($logger),
                $this->optionsFactory(),
                self::createStub(\App\Config\Registry\LibraryRegistry::class),
                self::createStub(\App\Library\Paths\TitlePathResolver::class),
                $logger,
            )),
            new FilmFileRoleParser(),
            new \App\Library\Identity\FilmPartStacks($repository, new FilmFileRoleParser(), new \App\Library\Scanner\MediaPartParser(), new \App\Library\Identity\PartsReadAgain($repository, new \App\Library\Scanner\MediaPartParser(), $logger), $logger),
            new \App\Library\Identity\EntryPartStacks($repository, new \App\Library\Scanner\MediaPartParser(), new \App\Library\Identity\PartsReadAgain($repository, new \App\Library\Scanner\MediaPartParser(), $logger), $logger),
            $logger,
        );
    }

    private function libraryRegistry(): LibraryRegistry
    {
        $registry = self::createStub(LibraryRegistry::class);
        $configured = [
            new Library('media', 'Media', '', [
                new LibraryPath($this->moviesDir, 'movie', 1, null, false),
                new LibraryPath($this->seriesDir, 'series', 1, null, false),
            ]),
        ];
        $registry->method('getLibraries')->willReturn($configured);
        $registry->method('getLibrariesAndWorkFolders')->willReturn($configured);
        $registry->method('getMediaKindForPath')->willReturnCallback(function (string $path): ?MediaKind {
            $normalized = str_replace('\\', '/', $path);
            if (str_starts_with($normalized, $this->moviesDir . '/')) {
                return MediaKind::Movie;
            }

            return str_starts_with($normalized, $this->seriesDir . '/') ? MediaKind::Series : null;
        });

        return $registry;
    }

    private function mountMapResolver(): MountMapResolver
    {
        $config = self::createStub(Config::class);
        $config->method('getMountMap')->willReturn(new MountMap([]));

        return new MountMapResolver($config, self::createStub(LoggerInterface::class));
    }

    private function optionsFactory(): LibraryOptionsFactory
    {
        $factory = self::createStub(LibraryOptionsFactory::class);
        $factory->method('create')->willReturn(new LibraryScanOptions(
            '/S(?P<season>\d{1,4})E(?P<start>\d{1,4})-E(?P<end>\d{1,4})/i',
        ));

        return $factory;
    }

    private function mainDatabase(): MainDatabase
    {
        $config = self::createStub(Config::class);
        $config->method('getDbDir')->willReturn($this->tempDir);

        return new MainDatabase(new \App\Core\Utils\SystemMonotonicClock(), $config, self::createStub(LoggerInterface::class));
    }

    private function db(): SqliteConnection
    {
        return $this->mainDatabase()->getDb();
    }

    private function runMigration(): void
    {
        $runtimeDb = self::createStub(RuntimeDatabase::class);
        $runtimeDb->method('ensureAttached')
            ->willReturn(Result::success('attached.', LogLevel::Debug)->withCategory('RuntimeDatabase'));

        $cacheDb = self::createStub(CacheSchema::class);
        $cacheDb->method('ensure')
            ->willReturn(Result::success('ensured.', LogLevel::Debug)->withCategory('CacheSchema'));

        (new SchemaMigrator(
            new \App\Core\Utils\SystemMonotonicClock(),
            $this->mainDatabase(),
            self::createStub(LoggerInterface::class),
            $runtimeDb,
            $cacheDb,
            MigrationStates::temporary(),
            MigrationStates::temporaryLock(),
        ))->migrate();
    }
}
