<?php

declare(strict_types=1);

namespace Tests\Unit\Config\Loading;

use App\Config\Loading\ConfigNormalizer;
use App\Config\Model\MetadataSource;
use App\Config\SettingsRegistry;
use App\Connections\Registry\ConnectionTypes;
use App\Library\Merge\MetadataSourcePrecedence;
use App\MediaServer\MediaServerService;
use PHPUnit\Framework\TestCase;

/**
 * Config accepts a connection for every media server the satellites can store.
 *
 * These enumerate {@see MediaServerService::cases()} rather than naming plex/jellyfin/emby,
 * so a fourth service cannot be added to the enum (and therefore to the satellites'
 * `service` CHECK constraint) while config silently keeps rejecting it.
 */
final class MediaServerConnectionTypeTest extends TestCase
{
    private ConfigNormalizer $normalizer;

    protected function setUp(): void
    {
        $this->normalizer = new ConfigNormalizer();
    }

    public function testEveryMediaServiceIsAnAcceptedConnectionType(): void
    {
        foreach (MediaServerService::cases() as $service) {
            $result = $this->normalizer->normalizeConnections([
                'c' => ['type' => $service->value, 'address' => 'host', 'api_key' => 'k'],
            ]);

            self::assertTrue($result->isSuccess(), $service->value . ' must be accepted: ' . $result->getMessage());
            $connection = $result->getValue()['c'] ?? null;
            self::assertNotNull($connection);
            self::assertSame($service->value, $connection->type);
        }
    }

    /** A connection that names no port takes its type's descriptor port. */
    public function testEveryMediaServiceHasADefaultPort(): void
    {
        foreach (MediaServerService::cases() as $service) {
            $descriptor = ConnectionTypes::find($service->value);
            self::assertNotNull($descriptor, $service->value . ' has no descriptor.');

            $result = $this->normalizer->normalizeConnections([
                'c' => ['type' => $service->value, 'address' => 'host'],
            ]);

            self::assertTrue($result->isSuccess(), $result->getMessage());
            $port = $result->getValue()['c']->port;
            self::assertSame($descriptor->defaultPort, $port);
        }
    }

    /** Explicit ports win over the fill-in. This deployment runs Emby on 8097, not 8096. */
    public function testAnExplicitPortOverridesTheDefault(): void
    {
        $result = $this->normalizer->normalizeConnections([
            'c' => ['type' => 'emby', 'address' => 'host', 'port' => 8097],
        ]);

        self::assertTrue($result->isSuccess());
        self::assertSame(8097, $result->getValue()['c']->port);
    }

    public function testAnUnknownTypeIsStillRejected(): void
    {
        $result = $this->normalizer->normalizeConnections([
            'c' => ['type' => 'notatype', 'address' => 'host'],
        ]);

        self::assertTrue($result->isFailure());
        self::assertStringContainsString('Invalid connection type', $result->getMessage());
    }

    /**
     * Each media server is its own orderable precedence source. Never one shared
     * "mediaserver" entry, because two of them can hold the same title at once.
     */
    public function testEveryMediaServiceIsItsOwnPrecedenceSource(): void
    {
        $shipped = MetadataSource::toValues(MetadataSourcePrecedence::defaults($jsonProblem));

        foreach (MediaServerService::cases() as $service) {
            self::assertContains($service->value, $shipped, $service->value . ' must be orderable in metadata.source_precedence');
        }

        self::assertStringNotContainsString('"mediaserver"', SettingsRegistry::defaultFor('metadata.source_precedence'), 'each media server has its own entry, never a shared one');
        self::assertNotContains('mediaserver', $shipped, 'each media server has its own entry, never a shared one');
    }
}
