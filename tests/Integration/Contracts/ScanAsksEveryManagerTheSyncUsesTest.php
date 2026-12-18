<?php

declare(strict_types=1);

namespace Tests\Integration\Contracts;

use App\Config\Config;
use App\Config\Loading\ConfigNormalizer;
use App\Config\Model\MountMap;
use App\Config\Registry\LibraryRegistry;
use App\Config\Registry\ProviderAvailability;
use App\Connections\Registry\ConnectionRegistry;
use App\Connections\Registry\StoredLibrariesAndConnections;
use App\Connections\Servarr\Services\ServarrContextProcessor;
use App\Connections\Servarr\Services\ServarrPathContexts;
use App\Core\Cache\VersionedCache;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\MountMapResolver;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Library\Identity\MediaIdentityRepository;
use App\MediaManager\MediaManagerScanCoverage;
use App\MediaManager\Repositories\MediaManagerSatelliteRepository;
use App\MediaManager\Repositories\MediaManagerTitleRepository;
use PHPUnit\Framework\TestCase;
use Tests\Support\MediaServerSatelliteDatabase;

/**
 * A scan keeps every media manager the sync would resolve one of its titles to, over the real
 * path resolution: the library paths the database holds, spelled as they are and through the
 * client mounts.
 */
final class ScanAsksEveryManagerTheSyncUsesTest extends TestCase
{
    use MediaServerSatelliteDatabase;

    private const array TYPES = ['radarr', 'sonarr', 'lidarr'];

    protected function setUp(): void
    {
        $this->setUpSatelliteDatabase();
        $db = $this->db();
        $db->exec("INSERT INTO connections (id, config_key, name, type, address, port, api_key, enabled) VALUES
            (1, 'radarr_main', 'Radarr', 'radarr', 'radarr.lab', 7878, 'key', 1),
            (2, 'sonarr_main', 'Sonarr', 'sonarr', 'sonarr.lab', 8989, 'key', 1),
            (3, 'lidarr_main', 'Lidarr', 'lidarr', 'lidarr.lab', 8686, 'key', 1)");
        $db->exec("INSERT INTO libraries (id, config_key, name) VALUES (1, 'media', 'Media')");
        $db->exec("INSERT INTO library_paths (library_id, path, media_type, media_manager_connection_id) VALUES
            (1, '/media/Movies', 'movie', 1), (1, '/media/Series', 'series', 2), (1, '/media/Music', 'music', 3)");
    }

    /**
     * Every title a manager is resolved for keeps that manager in a scan of the title, of a
     * folder in it, and of each folder above it. The other managers are left out of the scan of
     * the title.
     */
    public function testEveryResolvedTitleKeepsItsManagerInBothDirections(): void
    {
        $contexts = $this->contexts();
        $coverage = $this->coverage($contexts);
        $titles = [
            '/media/Movies/A (2020)' => 'radarr',
            '/media/Series/Show (2021)' => 'sonarr',
            '/media/Music/10cc/Album' => 'lidarr',
            // Spelled through the client mounts, which the settings name.
            'Z:\\Movies\\A (2020)' => 'radarr',
            'z:/Series/Show (2021)' => 'sonarr',
            '//nas/share/Music/10cc/Album' => 'lidarr',
        ];
        if (PathNormalizer::onDiskKey('/A') === '/a') {
            $titles['/MEDIA/movies/A (2020)'] = 'radarr';
        }
        foreach ($titles as $title => $type) {
            self::assertSame($type, $contexts->contextFor($title)?->type, $title . ' is the sync\'s own answer');
            $others = array_values(array_diff(self::TYPES, [$type]));
            self::assertSame($others, $coverage->typesLeftOut(self::TYPES, [$title]), $title);
            self::assertSame($others, $coverage->typesLeftOut(self::TYPES, [$title . '/Season 01']), $title . ' season');
            $above = str_replace('\\', '/', $title);
            while (($cut = strrpos($above, '/')) !== false && $cut > 1) {
                $above = substr($above, 0, $cut);
                if ($above === '//nas') {
                    break;
                }
                self::assertNotContains($type, $coverage->typesLeftOut(self::TYPES, [$above]), $above . ' above ' . $title);
            }
        }
        self::assertNull($contexts->contextFor('/media/Home/B'));
        self::assertSame(self::TYPES, $coverage->typesLeftOut(self::TYPES, ['/media/Home/B']));
    }

    /** A library path the store gains keeps its manager, and one the store loses no longer does. */
    public function testThePathsTheStoreHoldsDecideTheManagers(): void
    {
        $this->db()->exec("DELETE FROM library_paths WHERE path = '/media/Series'");
        $this->db()->exec("INSERT INTO library_paths (library_id, path, media_type, media_manager_connection_id) VALUES (1, '/media/Old Music', 'music', 3)");
        $contexts = $this->contexts();
        $coverage = $this->coverage($contexts);

        self::assertNull($contexts->contextFor('/media/Series/Show'));
        self::assertSame(self::TYPES, $coverage->typesLeftOut(self::TYPES, ['/media/Series/Show']));
        self::assertSame('lidarr', $contexts->contextFor('/media/Old Music/10cc')?->type);
        self::assertSame(['radarr', 'sonarr'], $coverage->typesLeftOut(self::TYPES, ['/media/Old Music/10cc']));
    }

    private function coverage(ServarrPathContexts $contexts): MediaManagerScanCoverage
    {
        $logger = self::createStub(LoggerInterface::class);

        return new MediaManagerScanCoverage(
            new ProviderAvailability($this->connectionRegistry()),
            $contexts,
            new MountMapResolver($this->config(), $logger),
            self::createStub(MediaManagerTitleRepository::class),
            new ResultHandler($logger),
            $logger,
        );
    }

    private function contexts(): ServarrPathContexts
    {
        $logger = self::createStub(LoggerInterface::class);
        $connections = $this->connectionRegistry();
        $runners = new SqliteRunnerFactory();

        return new ServarrPathContexts(new ServarrContextProcessor(
            $connections,
            new LibraryRegistry($this->config(), $this->stored(), new ConfigNormalizer(), $this->cache(), $connections, $logger, new MountMapResolver($this->config(), $logger)),
            new MediaManagerSatelliteRepository(
                $this->mainDatabase(),
                $logger,
                $runners,
                $this->cache(),
                new MediaIdentityRepository($this->mainDatabase(), $logger, $runners),
                resultHandler: new ResultHandler($logger),
            ),
            $logger,
        ));
    }

    private function connectionRegistry(): ConnectionRegistry
    {
        return new ConnectionRegistry($this->stored(), new ConfigNormalizer(), $this->cache(), self::createStub(LoggerInterface::class));
    }

    private function stored(): StoredLibrariesAndConnections
    {
        return new StoredLibrariesAndConnections($this->mainDatabase(), new SqliteRunnerFactory(), self::createStub(LoggerInterface::class));
    }

    private function cache(): VersionedCache
    {
        $cache = self::createStub(VersionedCache::class);
        $cache->method('get')->willReturnCallback(static fn(string $namespace, string $key, callable $loader): mixed => $loader());

        return $cache;
    }

    private function config(): Config
    {
        $config = self::createStub(Config::class);
        $config->method('getDbDir')->willReturn($this->satelliteDbDir);
        $config->method('getMountMap')->willReturn(new MountMap(['Z:' => '/media', '//nas/share' => '/media']));

        return $config;
    }
}
