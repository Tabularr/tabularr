<?php

declare(strict_types=1);

namespace Tests\Unit\Config\Registry;

use App\Config\Model\MetadataSource;
use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionNeed;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\StubConnectionRegistry;

/**
 * The single definition of "this install has a Sonarr / a Plex / a Jellyfin".
 *
 * Before {@see \App\Config\Registry\ProviderAvailability} the app carried four answers to
 * that question and they disagreed, which is what these cases exist to stop coming back:
 * the menus asked only `enabled`, the scan planner also demanded an address and a
 * non-empty key, the health check demanded a key that is not the `replace-me` placeholder,
 * and two settings dropdowns asked nothing at all. The visible symptoms were a
 * "Force Update Plex" entry for a Plex whose phase the scan planner had already dropped,
 * and a path bound to a disabled Sonarr that then synced nothing forever.
 */
final class ProviderAvailabilityTest extends TestCase
{
    public function testAnEnabledCredentialedConnectionMakesItsSourceAvailable(): void
    {
        $availability = StubConnectionRegistry::withTypes('sonarr')->providers();

        self::assertTrue($availability->has(MetadataSource::from('servarr')));
        self::assertTrue($availability->hasMediaManager());
        self::assertTrue($availability->hasConnectionType('sonarr'));
        self::assertFalse($availability->hasConnectionType('radarr'));
    }

    /** MediaInfo reads the files themselves, so it is available on an install with nothing configured. */
    public function testMediaInfoNeedsNoConnection(): void
    {
        $availability = StubConnectionRegistry::empty()->providers();

        self::assertTrue($availability->has(MetadataSource::from('mediainfo')));
        self::assertSame(['mediainfo'], $availability->sourceKeys());
    }

    /** @return iterable<string, array{0: Connection}> */
    public static function unusableConnections(): iterable
    {
        yield 'disabled' => [StubConnectionRegistry::connection('plex', enabled: false)];
        yield 'no address' => [StubConnectionRegistry::connection('plex', address: '')];
        yield 'blank api key' => [StubConnectionRegistry::connection('plex', apiKey: '')];
        yield 'template placeholder api key' => [
            StubConnectionRegistry::connection('plex', apiKey: Connection::PLACEHOLDER_API_KEY),
        ];
    }

    #[DataProvider('unusableConnections')]
    public function testAnUnusableConnectionIsNotAProvider(Connection $connection): void
    {
        $availability = StubConnectionRegistry::of([$connection])->providers();

        self::assertFalse($availability->has(MetadataSource::from('plex')));
        self::assertSame([], $availability->mediaServerTypes());
        self::assertSame([], $availability->counts());
    }

    /**
 * Tdarr's API is unauthenticated in a default install, so a keyless Tdarr is a
 * supported configuration rather than a broken one. The same fact
 * {@see \App\Connections\Registry\ConnectionKeyHealthCheck} declines to warn about.
 */
    public function testKeylessTdarrIsStillReachable(): void
    {
        $availability = StubConnectionRegistry::of([
            StubConnectionRegistry::connection('tdarr', apiKey: ''),
        ])->providers();

        self::assertSame(['tdarr'], $availability->connectionTypes());
        // It feeds no metadata, so it ranks nowhere and adds no count.
        self::assertSame([], $availability->counts());
        self::assertSame(['mediainfo'], $availability->sourceKeys());
    }

    /** Every *arr collapses into the one `servarr` row the merge ranks. */
    public function testServarrTypesCollapseIntoOneSourceButAreCountedIndividually(): void
    {
        $availability = StubConnectionRegistry::withTypes('sonarr', 'radarr', 'lidarr')->providers();

        self::assertSame(['servarr' => 3], $availability->counts());
        self::assertSame(['servarr', 'mediainfo'], $availability->sourceKeys());
    }

    /** Media servers are separate sources: Plex and Jellyfin routinely hold the same title. */
    public function testMediaServersAreCountedSeparately(): void
    {
        $availability = StubConnectionRegistry::withTypes('plex', 'jellyfin')->providers();

        self::assertSame(['plex' => 1, 'jellyfin' => 1], $availability->counts());
        self::assertSame(['plex', 'jellyfin'], $availability->mediaServerTypes());
    }

    /**
 * Two servers of one kind, one of them broken: the working one must keep the source
 * available, and the count must describe what is reachable rather than what is listed.
 */
    public function testOneBrokenConnectionDoesNotDiscountItsWorkingSibling(): void
    {
        $availability = StubConnectionRegistry::of([
            StubConnectionRegistry::connection('plex'),
            StubConnectionRegistry::connection('plex', apiKey: ''),
        ])->providers();

        self::assertTrue($availability->has(MetadataSource::from('plex')));
        self::assertSame(['plex' => 1], $availability->counts());
    }

    /**
     * A media server that is set up but holds no API key is named, as Run Task names it, because
     * "Needs a media server" would tell a person who has one that they have none. With no such
     * connection, the need's own sentence stands.
     */
    public function testAnUnmetNeedNamesTheConnectionThatLacksItsKey(): void
    {
        $keyless = StubConnectionRegistry::of([StubConnectionRegistry::connection('plex', apiKey: '')])->providers();

        self::assertSame('The connection "Plex" has no API key', $keyless->unmetSentence(ConnectionNeed::server()));
        self::assertSame('The connection "Plex" has no API key', $keyless->unmetSentence(ConnectionNeed::managerOrServer()));
        self::assertSame('Needs a media server', StubConnectionRegistry::of([StubConnectionRegistry::connection('sonarr', apiKey: '')])->providers()->unmetSentence(ConnectionNeed::server()));
        self::assertSame('', StubConnectionRegistry::withTypes('plex')->providers()->unmetSentence(ConnectionNeed::server()));
    }

    /** Sources come back in enum order, so the payload the views read is stable. */
    public function testSourcesKeepEnumOrder(): void
    {
        $availability = StubConnectionRegistry::withTypes('emby', 'sonarr', 'plex')->providers();

        self::assertSame(['servarr', 'plex', 'emby', 'mediainfo'], $availability->sourceKeys());
    }

    /** Duplicate types collapse. This feeds ScanPlan, which wants a set, not a tally. */
    public function testConnectionTypesAreDistinct(): void
    {
        $availability = StubConnectionRegistry::of([
            StubConnectionRegistry::connection('sonarr'),
            StubConnectionRegistry::connection('sonarr'),
            StubConnectionRegistry::connection('plex'),
        ])->providers();

        self::assertSame(['sonarr', 'plex'], $availability->connectionTypes());
    }

    /**
 * No memoization, ever. This service is a container singleton and production runs
 * FrankenPHP worker mode, so a cached answer would outlive the request that built it
 * and every worker would keep serving whichever configuration it happened to boot
 * with. The registry underneath already refreshes through VersionedCache; caching on
 * top of it would undo exactly that.
 */
    public function testEveryCallRereadsTheRegistry(): void
    {
        $registry = new class extends \App\Connections\Registry\ConnectionRegistry {
            /** @var list<Connection> */
            public array $connections = [];

            public function __construct() {}

            /** @return list<Connection> */
            public function getEnabledConnections(?string $type = null): array
            {
                return $this->connections;
            }
        };

        $availability = new \App\Config\Registry\ProviderAvailability($registry);
        self::assertFalse($availability->hasMediaManager());

        $registry->connections = [StubConnectionRegistry::connection('radarr')];

        self::assertTrue($availability->hasMediaManager());
    }

    public function testFilteredProvidersNormalizeTypesAndKeepDenseLists(): void
    {
        $plex = StubConnectionRegistry::connection(' PlEx ');
        $sonarr = StubConnectionRegistry::connection('SONARR');
        $availability = StubConnectionRegistry::of([$sonarr, $plex])->providers();
        self::assertSame([$plex], $availability->usableConnections(' PLEX '));
        self::assertSame(['sonarr', 'plex'], $availability->connectionTypes());
        self::assertSame(['servarr' => 1], $availability->counts());
        self::assertSame([0], array_keys($availability->mediaServerTypes()));
    }

}
