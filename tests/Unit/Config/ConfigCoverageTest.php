<?php

declare(strict_types=1);

namespace Tests\Unit\Config;

use App\Config\Config;
use App\Config\Model\ClientFilesystem;
use PHPUnit\Framework\TestCase;
use Tests\Support\DataRoot\PinsATemporaryDataRoot;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/** Verifies config hydration and typed reads with temporary documents. */
final class ConfigCoverageTest extends TestCase
{
    use CreatesTemporaryDirectories;
    use PinsATemporaryDataRoot;

    private string $configPath;

    protected function setUp(): void
    {
        $this->pinTemporaryDataRoot();
        $this->configPath = $this->createTemporaryDirectory('wo146-config') . '/config.json';
    }

    protected function tearDown(): void
    {
        $this->unpinTemporaryDataRoot();
    }

    /** @param array<string, mixed> $global */
    private function config(array $global = []): Config
    {
        file_put_contents($this->configPath, json_encode([
            'schema_version' => 2, 'global_config' => $global,
            'path_mappings' => ['client_filesystem' => 'posix', 'client_mounts' => ['/mnt/client' => '/srv/media']],
        ], JSON_THROW_ON_ERROR));
        return new Config([], $this->configPath);
    }

    public function testRuntimeHydrationNormalizesEveryConfiguredValue(): void
    {
        $config = $this->config([
            'minimum_log_level' => ' DEBUG ', 'security_authentication_method' => ' BASIC ',
            'security_authentication_required' => ' DISABLED_FOR_LOCAL_ADDRESSES ',
            'security_trusted_proxies' => ' proxy.invalid ',
            'security_network_access' => ' ANYWHERE ', 'security_allowed_networks' => ' 100.64.0.0/10 ',
            'security_certificate_validation' => ' DISABLED ',
            'tdarr_cache_ttl' => 17,
            'mercure_subscribe_url' => ' subscribe ',
            'mercure_publisher_jwt_key' => ' publisher ', 'mercure_subscriber_jwt_key' => ' subscriber ',
            'mercure_jwt' => ' jwt ',
            'library_cache_size_mb' => 1, 'mediainfo_workers' => 2,
        ]);
        self::assertSame(dirname(__DIR__, 3), $config->getAppDir());
        self::assertSame('debug', $config->getMinimumLogLevel());
        self::assertSame('basic', $config->getSecurityAuthenticationMethod());
        self::assertSame('disabled_for_local_addresses', $config->getSecurityAuthenticationRequired());
        self::assertSame('proxy.invalid', $config->getSecurityTrustedProxies());
        self::assertSame('anywhere', $config->getSecurityNetworkAccess());
        self::assertSame('100.64.0.0/10', $config->getSecurityAllowedNetworks());
        self::assertSame('disabled', $config->getSecurityCertificateValidation());
        self::assertSame(17, $config->getTdarrCacheTtl());
        self::assertSame(['subscribe', 'publisher', 'subscriber', 'jwt'], array_values(
            get_object_vars($config->getMercureConfigDefaults()),
        ));
        self::assertSame(1, $config->getLibraryCacheSizeMb());
        self::assertSame(2, $config->getMediaInfoWorkers());
        self::assertSame(ClientFilesystem::Posix, $config->getMountMap()->clientFilesystem());
        self::assertSame('/srv/media/Film', $config->getMountMap()->mapClientToServer('/mnt/client/Film'));
    }

    /** A config.json without the network keys, an upgraded one, reads Local Network Only. */
    public function testTheNetworkKeysDefaultToLocalOnly(): void
    {
        $config = $this->config();

        self::assertSame('local_only', $config->getSecurityNetworkAccess());
        self::assertSame('', $config->getSecurityAllowedNetworks());
    }

    public function testDatabaseReadsRetainTypedValuesAndFallbacks(): void
    {
        $config = $this->config();
        $config->setDatabaseSettings([
            'raw.string' => 'text', 'raw.int' => 7, 'raw.bool' => true,
            'raw.array' => [], 'raw.false' => false,
        ]);
        self::assertSame('text', $config->getStringSetting('raw.string', 'fallback'));
        self::assertSame(7, $config->getIntSetting('raw.int', 9));
        self::assertTrue($config->getBoolSetting('raw.bool'));
        self::assertFalse($config->getBoolSetting('raw.false', true));
        self::assertSame([], $config->getDatabaseSetting('raw.array'));
        self::assertSame('fallback', $config->getStringSetting('raw.array', 'fallback'));
    }
}
