<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Registry;

use App\Config\Config;
use App\Config\Loading\ConfigDocumentLoader;
use App\Config\Loading\ConfigNormalizer;
use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionKeyHealthCheck;
use App\Connections\Registry\ConnectionRegistry;
use App\Core\Cache\VersionedCache;
use App\Core\Health\HealthSeverity;
use App\Core\Logging\LoggerInterface;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The "enabled connection with no API key" warning.
 *
 * Built over a real {@see ConnectionRegistry} reading a real config.json rather than a
 * stubbed one: the state this check exists to catch is produced by the config pipeline
 * (a bundle import writes connections with the key absent), so a test that hand-built
 * {@see Connection} objects would be testing the check against a shape the app never
 * actually produces.
 */
final class ConnectionKeyHealthCheckTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $tempDir = '';
    private string $configPath = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->tempDir = $this->createTemporaryDirectory('connkeyhealth');
        $this->configPath = $this->tempDir . '/config.json';
    }

    protected function tearDown(): void
    {
        parent::tearDown();
    }

    public function testSilentWhenEveryEnabledConnectionHasAKey(): void
    {
        $check = $this->check([
            'sonarr' => $this->connection('sonarr', 'Sonarr', apiKey: 'real-key'),
            'plex'   => $this->connection('plex', 'Plex', apiKey: 'real-token'),
        ]);

        self::assertSame([], $check->issues());
    }

    public function testWarnsAboutAnEnabledConnectionWithNoKey(): void
    {
        $issues = $this->check([
            'sonarr' => $this->connection('sonarr', 'Sonarr', apiKey: ''),
            'plex'   => $this->connection('plex', 'Plex', apiKey: 'real-token'),
        ])->issues();

        self::assertCount(1, $issues);
        self::assertSame('connections.missing_api_key', $issues[0]->key);
        self::assertSame(HealthSeverity::Warning, $issues[0]->severity);
        self::assertSame('A connection has no API key', $issues[0]->title);
        self::assertStringContainsString('"Sonarr"', $issues[0]->message);
        self::assertStringNotContainsString('Plex', $issues[0]->message);
        self::assertSame('/settings/connections', $issues[0]->actionUrl);
    }

    /**
 * The template placeholder is a prompt, not a credential. A connection carrying it
 * authenticates against nothing, so it must be reported exactly like an empty key.
 */
    public function testTheTemplatePlaceholderCountsAsMissing(): void
    {
        $issues = $this->check([
            'radarr' => $this->connection('radarr', 'Radarr', apiKey: Connection::PLACEHOLDER_API_KEY),
        ])->issues();

        self::assertCount(1, $issues);
        self::assertStringContainsString('"Radarr"', $issues[0]->message);
    }

    /** A parked connection is a legitimate state; the warning appears when it is enabled. */
    public function testDisabledConnectionsAreNotReported(): void
    {
        $check = $this->check([
            'sonarr' => $this->connection('sonarr', 'Sonarr', apiKey: '', enabled: false),
        ]);

        self::assertSame([], $check->issues());
    }

    /** Tdarr's API is unauthenticated in a default install. Warning about it is noise. */
    public function testTdarrIsExemptBecauseItRunsKeyless(): void
    {
        $check = $this->check([
            'tdarr' => $this->connection('tdarr', 'Tdarr', apiKey: ''),
        ]);

        self::assertSame([], $check->issues());
    }

    /**
 * One row naming every affected connection, not one row each. The fix is the same
 * click for all of them, and the key stays stable as connections come and go.
 */
    public function testSeveralMissingKeysProduceOneIssueNamingThemAll(): void
    {
        $issues = $this->check([
            'sonarr'   => $this->connection('sonarr', 'Sonarr', apiKey: ''),
            'radarr'   => $this->connection('radarr', 'Radarr', apiKey: ''),
            'jellyfin' => $this->connection('jellyfin', 'Jellyfin', apiKey: ''),
        ])->issues();

        self::assertCount(1, $issues);
        self::assertSame('connections.missing_api_key', $issues[0]->key);
        self::assertSame('3 connections have no API key', $issues[0]->title);
        self::assertStringContainsString('"Sonarr", "Radarr", and "Jellyfin"', $issues[0]->message);
    }

    /** An unreadable config is "cannot tell", which the HealthCheck contract spells as no issues. */
    public function testAnUnreadableConfigReportsNothing(): void
    {
        file_put_contents($this->configPath, '{ this is not json');

        self::assertSame([], $this->buildCheck()->issues());
    }

    /**
 * @param array<string, array<string, mixed>> $connections
 */
    private function check(array $connections): ConnectionKeyHealthCheck
    {
        file_put_contents($this->configPath, json_encode([
            'schema_version' => 2,
            'global_config'  => [],
            'connections'    => $connections,
            'libraries'      => [],
        ], JSON_THROW_ON_ERROR));

        return $this->buildCheck();
    }

    private function buildCheck(): ConnectionKeyHealthCheck
    {
        $config = self::createStub(Config::class);
        $config->method('getConfigJsonPath')->willReturn($this->configPath);

        // Bypass the versioned cache: run the loader every time.
        $cache = self::createStub(VersionedCache::class);
        $cache->method('get')->willReturnCallback(
            static fn(string $ns, string $key, callable $loader): mixed => $loader(),
        );

        return new ConnectionKeyHealthCheck(new ConnectionRegistry(
            $config,
            new ConfigDocumentLoader(),
            new ConfigNormalizer(),
            $cache,
            self::createStub(LoggerInterface::class),
        ));
    }

    /** @return array<string, mixed> */
    private function connection(string $type, string $name, string $apiKey, bool $enabled = true): array
    {
        return [
            'name'    => $name,
            'type'    => $type,
            'enabled' => $enabled,
            'address' => '127.0.0.1',
            'api_key' => $apiKey,
        ];
    }
}
