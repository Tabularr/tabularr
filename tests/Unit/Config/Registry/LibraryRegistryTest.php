<?php

declare(strict_types=1);

namespace Tests\Unit\Config\Registry;

use App\Config\Config;
use App\Config\Loading\ConfigDocumentLoader;
use App\Config\Loading\ConfigNormalizer;
use App\Config\Model\LibraryPath;
use App\Config\Model\MediaKind;
use App\Config\Model\MountMap;
use App\Config\Model\TitleFolderException;
use App\Config\Registry\LibraryRegistry;
use App\Connections\Registry\ConnectionRegistry;
use App\Core\Cache\CacheNamespace;
use App\Core\Cache\CacheVersionRepository;
use App\Core\Cache\VersionedCache;
use App\Core\Database\DatabaseEpoch;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\MountMapResolver;
use PHPUnit\Framework\TestCase;
use Tests\Support\Config\FixedLibraryRegistry;
use Tests\Support\Temp\CreatesTemporaryDirectories;

final class LibraryRegistryTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $tempDir;
    private string $configPath;

    protected function setUp(): void
    {
        $this->tempDir = $this->createTemporaryDirectory('libreg') . '/libreg';
        mkdir($this->tempDir . '/movies', 0777, true);
        mkdir($this->tempDir . '/shows', 0777, true);
        mkdir($this->tempDir . '/downloads', 0777, true);
        $this->configPath = $this->tempDir . '/config.json';
    }

    protected function tearDown(): void
    {
        @rmdir($this->tempDir . '/movies');
        @rmdir($this->tempDir . '/shows');
        @rmdir($this->tempDir . '/downloads');
    }

    /** @param array<string, array<string, mixed>> $connections */
    private function buildRegistry(?VersionedCache $cache = null, array $connections = ['radarr_main' => ['type' => 'radarr', 'address' => 'localhost']]): LibraryRegistry
    {
        file_put_contents($this->configPath, json_encode([
            'schema_version' => 2,
            'global_config'  => [],
            'connections'    => $connections,
            'libraries'      => [
                ['id' => 'movies', 'name' => 'Movies', 'paths' => [
                    ['path' => $this->tempDir . '/movies', 'media_type' => 'movie', 'title_depth' => 2, 'connection_id' => 'radarr_main', 'inotify_enabled' => true],
                ]],
                ['id' => 'shows', 'name' => 'Shows', 'paths' => [
                    ['path' => $this->tempDir . '/shows', 'media_type' => 'series'],
                ]],
                // Watched and linked to Radarr on purpose, so only the kind can leave it out.
                ['id' => 'downloads', 'name' => 'Downloads', 'kind' => 'work_folder', 'paths' => [
                    ['path' => $this->tempDir . '/downloads', 'media_type' => 'movie', 'connection_id' => 'radarr_main', 'inotify_enabled' => true],
                ]],
            ],
        ], JSON_THROW_ON_ERROR));

        $config = self::createStub(Config::class);
        $config->method('getConfigJsonPath')->willReturn($this->configPath);
        $config->method('getMountMap')->willReturn(new MountMap([]));

        if ($cache === null) {
            $cache = self::createStub(VersionedCache::class);
            $cache->method('get')->willReturnCallback(
                static fn(string $ns, string $key, callable $loader): mixed => $loader(),
            );
        }

        $loader = new ConfigDocumentLoader();
        $normalizer = new ConfigNormalizer();
        $connectionRegistry = new ConnectionRegistry($config, $loader, $normalizer, $cache, self::createStub(LoggerInterface::class));
        $mountMapResolver = new MountMapResolver($config, self::createStub(LoggerInterface::class));

        return new LibraryRegistry($config, $loader, $normalizer, $cache, $connectionRegistry, self::createStub(LoggerInterface::class), $mountMapResolver);
    }

    /** A library whose connection config.json lost loads, and serves no path through it. */
    public function testALibraryWhoseConnectionIsMissingLoads(): void
    {
        $registry = $this->buildRegistry(null, []);

        $this->assertSame(['movies', 'shows'], $this->ids($registry->getLibraries()));
        $this->assertSame('radarr_main', $registry->getLibraries()[0]->paths[0]->connectionId);
        $this->assertNull($registry->resolveConnectionForPath($this->tempDir . '/movies/Film/film.mkv'));
    }

    /** @return iterable<string, array{0: string}> */
    public static function pathsThatNameNoFolder(): iterable
    {
        yield 'a space and a slash' => [' /'];
        yield 'nothing' => [''];
        yield 'the root by another name' => ['/media/..'];
    }

    /** The other paths and libraries work, and the one that names no folder is no path of any. */
    #[\PHPUnit\Framework\Attributes\DataProvider('pathsThatNameNoFolder')]
    public function testALibraryPathThatNamesNoFolderIsRefusedAlone(string $path): void
    {
        $registry = $this->buildRegistry();
        $document = json_decode((string) file_get_contents($this->configPath), true);
        self::assertIsArray($document);
        self::assertIsArray($document['libraries']);
        $document['libraries'][] = ['id' => 'broken', 'name' => 'Broken', 'paths' => [['path' => $path, 'media_type' => 'movie']]];
        file_put_contents($this->configPath, json_encode($document, JSON_THROW_ON_ERROR));

        $libraries = $registry->getLibraries();

        self::assertSame(['movies', 'shows', 'broken'], $this->ids($libraries));
        self::assertSame($this->tempDir . '/movies', $libraries[0]->paths[0]->path);
        self::assertSame([], $libraries[2]->paths);
        self::assertSame([['path' => $path, 'media_type' => 'movie']], $libraries[2]->refusedPaths);
        self::assertTrue($registry->refusesAPath());
        self::assertNull($registry->findLibraryPathForPath('/home/pat/file.mkv'));
    }

    public function testAConfigurationWithoutSuchAPathRefusesNone(): void
    {
        self::assertFalse($this->buildRegistry()->refusesAPath());
    }

    public function testGetLibraries(): void
    {
        $registry = $this->buildRegistry();
        $this->assertSame(['movies', 'shows'], $this->ids($registry->getLibraries()));
    }

    public function testMusicAvailabilityStaysCachedUntilLibraryVersionChanges(): void
    {
        $version = 0;
        $versions = self::createMock(CacheVersionRepository::class);
        $versions->expects(self::exactly(3))->method('getAllVersions')->willReturnCallback(
            static function () use (&$version): Result {
                return Result::successWithArray([CacheNamespace::CONFIG_LIBRARIES => $version]);
            },
        );
        $cache = new VersionedCache($versions, self::createStub(LoggerInterface::class), new DatabaseEpoch($this->tempDir . '/epoch'));
        $registry = $this->buildRegistry($cache);
        self::assertFalse($registry->hasMusicLibraries());

        $document = [
            'schema_version' => 2,
            'global_config' => [],
            'connections' => [],
            'libraries' => [
                ['id' => 'shows', 'name' => 'Shows', 'paths' => [
                    ['path' => $this->tempDir . '/shows', 'media_type' => 'series'],
                    ['path' => $this->tempDir . '/music', 'media_type' => 'music'],
                ]],
                ['id' => 'downloads', 'name' => 'Downloads', 'kind' => 'work_folder', 'paths' => [
                    ['path' => $this->tempDir . '/downloads', 'media_type' => 'movie'],
                ]],
            ],
        ];
        file_put_contents($this->configPath, json_encode($document, JSON_THROW_ON_ERROR));
        self::assertFalse($registry->hasMusicLibraries());
        self::assertFalse($registry->hasMusicLibraries());

        $version++;
        $cache->beginRequest();
        self::assertTrue($registry->hasMusicLibraries());
        self::assertTrue($registry->hasMusicLibraries());

        array_pop($document['libraries'][0]['paths']);
        $document['libraries'][1]['paths'][0]['media_type'] = 'music';
        file_put_contents($this->configPath, json_encode($document, JSON_THROW_ON_ERROR));
        self::assertTrue($registry->hasMusicLibraries());

        $version++;
        $cache->beginRequest();
        self::assertFalse($registry->hasMusicLibraries());
    }

    /** A library path of series counts, and a work folder of series does not, because the Media page shows libraries. */
    public function testSeriesAreFoundInALibraryPathAndNotInAWorkFolder(): void
    {
        $registry = $this->buildRegistry();
        self::assertTrue($registry->hasSeriesLibraries());

        file_put_contents($this->configPath, json_encode([
            'schema_version' => 2,
            'global_config' => [],
            'connections' => [],
            'libraries' => [
                ['id' => 'music', 'name' => 'Music', 'paths' => [['path' => $this->tempDir . '/movies', 'media_type' => 'music']]],
                ['id' => 'downloads', 'name' => 'Downloads', 'kind' => 'work_folder', 'paths' => [
                    ['path' => $this->tempDir . '/downloads', 'media_type' => 'series'],
                ]],
            ],
        ], JSON_THROW_ON_ERROR));
        self::assertFalse($registry->hasSeriesLibraries());
        self::assertTrue($registry->hasMusicLibraries());
    }

    public function testWorkFoldersHaveTheirOwnAccessorAndBothKindsKeepTheirOrder(): void
    {
        $registry = $this->buildRegistry();

        $this->assertSame(['downloads'], $this->ids($registry->getWorkFolders()));
        $this->assertSame(['movies', 'shows', 'downloads'], $this->ids($registry->getLibrariesAndWorkFolders()));
    }

    /** A path inside a work folder is outside every library, and a Servarr link on it is ignored. */
    public function testTheContainmentLookupsLeaveWorkFoldersOut(): void
    {
        $registry = $this->buildRegistry();
        $file = $this->tempDir . '/downloads/Some Movie (2020)/film.mkv';

        $this->assertNull($registry->findLibraryPathForPath($file));
        $this->assertNull($registry->resolveConnectionForPath($file));
    }

    /**
     * A work folder file's identity is measured from the work folder. The fixture's work
     * folder says movie on purpose, so only its own entry can answer.
     */
    public function testTheIdentityLookupsReadTheWorkFolder(): void
    {
        $registry = $this->buildRegistry();
        $file = $this->tempDir . '/downloads/Some Movie (2020)/film.mkv';

        $match = $registry->findLibraryOrWorkFolderPathForPath($file);
        $this->assertNotNull($match);
        $this->assertSame(str_replace('\\', '/', $this->tempDir . '/downloads'), str_replace('\\', '/', $match->path));
        $this->assertSame(MediaKind::Movie, $registry->getMediaKindForPath($file));
        $this->assertSame(1, $registry->getTitleDepthForPath($file));
        $this->assertSame(2, $registry->getTitleDepthForPath($this->tempDir . '/movies/x/y.mkv'));
        $this->assertNull($registry->findLibraryOrWorkFolderPathForPath('/somewhere/else/z.mkv'));
    }

    /**
     * @param list<\App\Config\Model\Library> $libraries
     * @return list<string>
     */
    private function ids(array $libraries): array
    {
        return array_map(static fn(\App\Config\Model\Library $library): string => $library->id, $libraries);
    }

    /** The library that owns a path comes with the path of it that does, a work folder's included. */
    public function testTheLibraryOfAPathComesWithItsPath(): void
    {
        $registry = $this->buildRegistry();

        $movie = $registry->findLibraryForPath($this->tempDir . '/movies/Some Movie (2020)/film.mkv');
        $this->assertSame('Movies', $movie[0]->name ?? null);
        $this->assertSame('movie', $movie[1]->mediaType ?? null);
        $this->assertSame('Downloads', $registry->findLibraryForPath($this->tempDir . '/downloads/x.mkv')[0]->name ?? null);
        $this->assertNull($registry->findLibraryForPath('/somewhere/else/z.mkv'));
    }

    public function testFindLibraryPathForPathAndMediaType(): void
    {
        $registry = $this->buildRegistry();
        $match = $registry->findLibraryPathForPath($this->tempDir . '/movies/Some Movie (2020)/film.mkv');
        $this->assertNotNull($match);
        $this->assertSame('movie', $match->mediaType);
        $this->assertSame(MediaKind::Movie, $registry->getMediaKindForPath($this->tempDir . '/movies/x/y.mkv'));
        $this->assertNull($registry->getMediaKindForPath('/somewhere/else/z.mkv'));
    }

    public function testResolveConnectionForPath(): void
    {
        $registry = $this->buildRegistry();
        $connection = $registry->resolveConnectionForPath($this->tempDir . '/movies/x/y.mkv');
        $this->assertNotNull($connection);
        $this->assertSame('radarr_main', $connection->id);

        // The shows library path has no connection.
        $this->assertNull($registry->resolveConnectionForPath($this->tempDir . '/shows/x/y.mkv'));
    }

    public function testGetInotifyEnabledPaths(): void
    {
        $registry = $this->buildRegistry();
        $paths = $registry->getInotifyEnabledPaths();
        $this->assertCount(1, $paths);
        $this->assertSame('movies', $paths[0]['library_id']);
        $this->assertSame(2, $paths[0]['title_depth']);
    }

    public function testWatcherEntriesRetainTheirLibraryNamePathAndDepth(): void
    {
        $registry = $this->buildRegistry();
        self::assertSame([[
            'library_id' => 'movies', 'library_name' => 'Movies',
            'path' => str_replace('\\', '/', $this->tempDir) . '/movies', 'title_depth' => 2,
            'title_folder_exceptions' => [],
        ]], $registry->getInotifyEnabledPaths());
        self::assertSame(1, $registry->getTitleDepthForPath('/outside-every-library'));
        self::assertNull($registry->resolveConnectionForPath('/outside-every-library'));
    }

    /** The title depth of a path counts its title folder exception, and an unowned path reads 1. */
    public function testTheTitleDepthOfAPathReadsItsLayout(): void
    {
        $registry = FixedLibraryRegistry::withPaths([
            new LibraryPath('/media/TV', 'series', 1, null, false, titleFolderExceptions: [
                new TitleFolderException('Kids', 1),
                new TitleFolderException('Collections', 2),
            ]),
        ]);

        self::assertSame(
            [2, 3, 1, 1, 1],
            [
                $registry->getTitleDepthForPath('/media/TV/Kids/Bluey'),
                $registry->getTitleDepthForPath('/media/TV/Collections/Star Wars/Empire (1980)'),
                $registry->getTitleDepthForPath('/media/TV/Show A'),
                $registry->getTitleDepthForPath('/media/TV'),
                $registry->getTitleDepthForPath('/elsewhere/Kids/Bluey'),
            ],
        );
    }
}
