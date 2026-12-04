<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Registry;

use App\Config\Config;
use App\Config\Loading\ConfigDocumentLoader;
use App\Config\Loading\ConfigNormalizer;
use App\Connections\Registry\ConnectionRegistry;
use App\Core\Cache\VersionedCache;
use App\Core\Logging\LoggerInterface;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

final class ConnectionRegistryTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $tempDir;
    private string $configPath;

    protected function setUp(): void
    {
        $this->tempDir = $this->createTemporaryDirectory('connreg');
        $this->configPath = $this->tempDir . '/config.json';
    }

    /**
 * @param array<string, mixed> $connections
 */
    private function buildRegistry(array $connections): ConnectionRegistry
    {
        file_put_contents($this->configPath, json_encode([
            'schema_version' => 2,
            'global_config'  => [],
            'connections'    => $connections,
            'libraries'      => [],
        ], JSON_THROW_ON_ERROR));

        $config = self::createStub(Config::class);
        $config->method('getConfigJsonPath')->willReturn($this->configPath);

        // Bypass the versioned cache: run the loader every time.
        $cache = self::createStub(VersionedCache::class);
        $cache->method('get')->willReturnCallback(
            static fn(string $ns, string $key, callable $loader): mixed => $loader(),
        );

        return new ConnectionRegistry(
            $config,
            new ConfigDocumentLoader(),
            new ConfigNormalizer(),
            $cache,
            self::createStub(LoggerInterface::class),
        );
    }

    public function testGetConnectionsAndGetConnection(): void
    {
        $registry = $this->buildRegistry([
            'sonarr_main' => ['type' => 'sonarr', 'address' => 'localhost', 'api_key' => 'k'],
            'radarr_main' => ['type' => 'radarr', 'address' => 'localhost'],
        ]);

        $this->assertCount(2, $registry->getConnections());
        $sonarr = $registry->getConnection('sonarr_main');
        $this->assertNotNull($sonarr);
        $this->assertSame('sonarr', $sonarr->type);
        $this->assertSame(8989, $sonarr->port);
        $this->assertNull($registry->getConnection('missing'));
        $this->assertNull($registry->getConnection(null));
    }

    public function testGetEnabledConnectionsFiltersByTypeAndEnabled(): void
    {
        $registry = $this->buildRegistry([
            'sonarr_main' => ['type' => 'sonarr', 'address' => 'localhost', 'enabled' => true],
            'radarr_off'  => ['type' => 'radarr', 'address' => 'localhost', 'enabled' => false],
        ]);

        $this->assertCount(1, $registry->getEnabledConnections());
        $this->assertCount(1, $registry->getEnabledConnections('sonarr'));
        $this->assertCount(0, $registry->getEnabledConnections('radarr'));
    }

    public function testBuildConnectionBaseUrl(): void
    {
        $registry = $this->buildRegistry([
            'sonarr_main' => ['type' => 'sonarr', 'address' => 'localhost', 'port' => 8989, 'base_url' => 'sonarr'],
        ]);
        $connection = $registry->getConnection('sonarr_main');
        $this->assertNotNull($connection);
        $this->assertSame('http://localhost:8989/sonarr', $registry->buildConnectionBaseUrl($connection));
    }

    /** A metadata provider loads with no address, drops a hand-written one and its mappings, and answers its fixed URL. */
    public function testAMetadataProviderLoadsWithoutAnAddressAndAnswersItsFixedBaseUrl(): void
    {
        $registry = $this->buildRegistry([
            'tmdb' => ['type' => 'themoviedb', 'name' => 'TMDB'],
            'tmdb_edited' => [
                'type' => 'themoviedb', 'address' => 'example.org', 'port' => 8080,
                'path_mappings' => [['remote' => '/media', 'local' => 'M:/']],
            ],
        ]);

        $connection = $registry->getConnection('tmdb');
        $edited = $registry->getConnection('tmdb_edited');
        $this->assertNotNull($connection);
        $this->assertNotNull($edited);
        $this->assertSame('', $connection->address);
        $this->assertSame(443, $connection->port);
        $this->assertSame('', $edited->address);
        $this->assertSame([], $edited->pathMappings);
        $this->assertSame('https://api.themoviedb.org/3', $registry->buildConnectionBaseUrl($connection));
        $this->assertSame('https://api.themoviedb.org/3', $registry->buildConnectionBaseUrl($edited));
    }

    public function testRegistryListsAreDenseAndFiltersNormalizeTheRequestedType(): void
    {
        $registry = $this->buildRegistry([
            'first' => ['type' => 'sonarr', 'address' => 'host'],
            'second' => ['type' => 'radarr', 'address' => 'host'],
        ]);
        self::assertSame([0, 1], array_keys($registry->getConnections()));
        self::assertSame(['second'], array_map(
            static fn(\App\Connections\Registry\Connection $connection): string => $connection->id,
            $registry->getEnabledConnections(" RADARR \t"),
        ));
    }

    public function testBaseUrlNormalizesRawAddressAndOmitsNonpositivePorts(): void
    {
        $registry = $this->buildRegistry([]);
        $connection = new \App\Connections\Registry\Connection(
            'fixture',
            'Fixture',
            'plex',
            true,
            ' HTTPS://host.invalid/// ',
            0,
            true,
            '/base/',
            'key',
            '',
        );
        self::assertSame('https://host.invalid/base', $registry->buildConnectionBaseUrl($connection));
        $empty = new \App\Connections\Registry\Connection(
            'empty',
            'Empty',
            'plex',
            true,
            'https:////',
            -1,
            false,
            '',
            'key',
            '',
        );
        self::assertSame('', $registry->buildConnectionBaseUrl($empty));
    }

}
