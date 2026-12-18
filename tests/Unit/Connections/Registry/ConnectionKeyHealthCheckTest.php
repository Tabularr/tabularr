<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Registry;

use App\Config\Loading\ConfigNormalizer;
use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionKeyHealthCheck;
use App\Connections\Registry\ConnectionRegistry;
use App\Core\Cache\VersionedCache;
use App\Core\Health\HealthSeverity;
use App\Core\Logging\LoggerInterface;
use PHPUnit\Framework\TestCase;
use Tests\Support\Library\StoresLibrariesAndConnections;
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
    use StoresLibrariesAndConnections;

    private string $tempDir = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->tempDir = $this->createTemporaryDirectory('connkeyhealth');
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

    /** A store that cannot be read is "cannot tell", which the HealthCheck contract spells as no issues. */
    public function testAnUnreadableStoreReportsNothing(): void
    {
        $check = $this->check(['sonarr' => $this->connection('sonarr', 'Sonarr', '')]);
        $this->storedDatabase()->exec('ALTER TABLE connections RENAME TO connections_gone');

        self::assertSame([], $check->issues());
    }

    /** @param array<string, array<string, mixed>> $connections */
    private function check(array $connections): ConnectionKeyHealthCheck
    {
        // Bypass the versioned cache: run the loader every time.
        $cache = self::createStub(VersionedCache::class);
        $cache->method('get')->willReturnCallback(
            static fn(string $ns, string $key, callable $loader): mixed => $loader(),
        );

        return new ConnectionKeyHealthCheck(new ConnectionRegistry(
            $this->storeLibrariesAndConnections($this->tempDir, $connections, []),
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
