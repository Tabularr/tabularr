<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Registry;

use App\Config\Loading\ConfigNormalizer;
use App\Connections\Jellyfin\JellyfinModule;
use App\Connections\Plex\PlexModule;
use App\Connections\Registry\ApiKeyUse;
use App\Connections\Registry\ConnectionRole;
use App\Connections\Registry\ConnectionTypeCatalog;
use App\Connections\Registry\ConnectionTypes;
use App\Connections\Servarr\ServarrModule;
use App\Kernel\Definitions\ConnectionsDefinitions;
use App\MediaServer\MediaServerService;
use PHPUnit\Framework\TestCase;

/**
 * What the Add/Edit Connection dialog offers, and where each answer comes from.
 *
 * ## The bug this catalog replaced, and why membership is derived
 *
 * The dialog's `<select>` was a literal in the view, and it had gone stale: it listed
 * sonarr, radarr, tdarr, plex, jellyfin and emby. Not lidarr, which the app has
 * supported for a long time. A music connection created through a settings-bundle import
 * could then not be *edited*, because opening the dialog on it selected a type that was
 * not in the list.
 *
 * So the assertions below are about *derivation*, not about a list of seven strings. A
 * test that restates the seven would go stale in exactly the way the literal did: adding
 * a media server to {@see MediaServerService} would leave both the dialog and the test
 * agreeing with each other and wrong. Each test therefore compares against the catalog
 * that owns the answer.
 */
final class ConnectionTypeCatalogTest extends TestCase
{
    /** Connection labels use a trimmed name or the type's brand label. */
    public function testDisplayNameUsesTheTrimmedNameOrTypeLabel(): void
    {
        self::assertSame('Main', ConnectionTypeCatalog::displayName(' Main ', 'sonarr'));
        self::assertSame('Sonarr', ConnectionTypeCatalog::displayName('', 'sonarr'));
        self::assertSame('Sonarr', ConnectionTypeCatalog::displayName('   ', 'sonarr'));
    }

    /**
     * Membership is every type {@see ConnectionRole} assigns a role, the media managers,
     * Tdarr, the media servers and the metadata providers, so nothing is typed out here.
     */
    public function testMembershipIsEveryTypeWithAConnectionRole(): void
    {
        $expected = [
            ...ConnectionRole::MediaManager->types(),
            ...ConnectionRole::SubtitleManager->types(),
            ...ConnectionRole::Processing->types(),
            ...ConnectionRole::MediaServer->types(),
            ...ConnectionRole::MetadataProvider->types(),
        ];

        self::assertSame(['tdarr', 'unmanic', 'fileflows'], ConnectionRole::Processing->types());
        self::assertSame(
            $expected,
            array_column(ConnectionTypeCatalog::all(), 'value'),
            'The dialog lists exactly the types ConnectionRole knows.',
        );
    }

    /**
     * Lidarr specifically, because it is the one that was missing and the reason this
     * class exists. Stated on its own so the regression has a name in the suite.
     */
    public function testLidarrIsOffered(): void
    {
        self::assertContains('lidarr', array_column(ConnectionTypeCatalog::all(), 'value'));
    }

    /**
     * The Servarr family leads, then Tdarr, then the media servers, then the metadata providers.
     *
     * Order is a UI decision. The commonest choice first. And it is the kind of thing a
     * refactor reorders without noticing, so it is asserted rather than implied.
     */
    public function testTheMediaManagersAreListedFirstAndTheMetadataProvidersLast(): void
    {
        $values = array_column(ConnectionTypeCatalog::all(), 'value');
        $mediaManagerCount = count(ConnectionRole::MediaManager->types());

        self::assertSame(ConnectionRole::MediaManager->types(), array_slice($values, 0, $mediaManagerCount));
        $subtitleManagers = ConnectionRole::SubtitleManager->types();
        self::assertSame($subtitleManagers, array_slice($values, $mediaManagerCount, count($subtitleManagers)));
        $processing = ConnectionRole::Processing->types();
        self::assertSame($processing, array_slice($values, $mediaManagerCount + count($subtitleManagers), count($processing)));
        self::assertSame(
            [
                ...array_map(static fn(MediaServerService $s): string => $s->value, MediaServerService::cases()),
                ...ConnectionRole::MetadataProvider->types(),
            ],
            array_slice($values, $mediaManagerCount + count($subtitleManagers) + count($processing)),
        );
    }

    /**
     * The port beside each type is its descriptor's, not a second copy.
     *
     * The connection card reads {@see ConnectionTypeCatalog::defaultPort()}, so any other
     * source here would let the dialog and the card disagree about what port a Plex server
     * is on.
     */
    public function testEachTypeCarriesItsDescriptorsDefaultPort(): void
    {
        foreach (ConnectionTypeCatalog::all() as $type) {
            self::assertSame(
                ConnectionTypes::find($type['value'])?->defaultPort,
                $type['port'],
                $type['value'] . ' must take its port from its descriptor.',
            );
            self::assertSame($type['port'], ConnectionTypeCatalog::defaultPort($type['value']));
        }
    }

    /**
     * A type no module declares has no port rather than a borrowed one.
     *
     * Falling back to some other type's port is the original bug in miniature, a wrong
     * value presented as something the app knows.
     */
    public function testEveryOfferedTypeHasAKnownPortAndAnUnknownTypeHasNone(): void
    {
        foreach (ConnectionTypeCatalog::all() as $type) {
            self::assertGreaterThan(0, $type['port']);
        }
        self::assertNull(ConnectionTypeCatalog::defaultPort('sabnzbd'));
        self::assertNull(ConnectionTypeCatalog::defaultPort(''));
    }

    /**
     * A catalog installed without the Tdarr module offers no Tdarr, and config.json refuses
     * a Tdarr connection, so the module list alone decides what the app accepts.
     */
    public function testATypeWhoseModuleIsNotInstalledIsAbsentFromTheDialogAndRefusedByConfig(): void
    {
        try {
            ConnectionTypes::install([ServarrModule::class, PlexModule::class, JellyfinModule::class]);

            self::assertNotContains('tdarr', array_column(ConnectionTypeCatalog::all(), 'value'));
            self::assertArrayNotHasKey('tdarr', ConnectionTypeCatalog::defaultPorts());

            $result = (new ConfigNormalizer())->normalizeConnections([
                'queue' => ['type' => 'tdarr', 'address' => 'host'],
            ]);
            self::assertTrue($result->isFailure());
            self::assertSame('Invalid connection type for connection: queue', $result->getMessage());
        } finally {
            ConnectionTypes::install(ConnectionsDefinitions::MODULES);
        }

        $result = (new ConfigNormalizer())->normalizeConnections([
            'queue' => ['type' => 'tdarr', 'address' => 'host'],
        ]);
        self::assertTrue($result->isSuccess(), 'The full catalog accepts Tdarr again.');
    }

    /**
     * Brand casing comes from each descriptor. The media server labels agree with the
     * media-server enum while it exists, and an undeclared type falls back to `ucfirst`.
     */
    public function testMediaServerLabelsComeFromTheEnumRatherThanUcfirst(): void
    {
        $labels = array_column(ConnectionTypeCatalog::all(), 'label', 'value');

        foreach (MediaServerService::cases() as $service) {
            self::assertSame($service->label(), $labels[$service->value]);
        }
        foreach (array_column(ServarrModule::descriptors(), 'type') as $type) {
            self::assertSame(ucfirst($type), $labels[$type]);
        }
        self::assertSame('Tdarr', $labels['tdarr']);
        self::assertSame('Bazarr', ConnectionTypeCatalog::label('bazarr'));
    }

    /**
     * Only a type with no keys at all hides the key field. Tdarr's key is optional, so a
     * Tdarr behind authentication can still be given one.
     */
    public function testTheKeylessTypesAreThoseWhoseServiceHasNoKeys(): void
    {
        $keyless = [];
        foreach (ConnectionTypes::all() as $descriptor) {
            if ($descriptor->apiKeyUse === ApiKeyUse::None) {
                $keyless[] = $descriptor->type;
            }
        }

        self::assertSame($keyless, ConnectionTypeCatalog::keylessTypes());
        self::assertContains('unmanic', ConnectionTypeCatalog::keylessTypes());
        self::assertNotContains('tdarr', ConnectionTypeCatalog::keylessTypes());
    }

    /** Each media manager names where its own details come from, which the band's Metadata line names beside it. */
    public function testEachMediaManagerNamesTheSourceOfItsDetails(): void
    {
        self::assertSame(['radarr' => 'themoviedb', 'sonarr' => 'thetvdb', 'lidarr' => 'musicbrainz'], ConnectionTypeCatalog::detailsSources());
    }

    /**
     * `defaultPorts()` is the map the browser fills the field from once a type is picked,
     * and it must key exactly the types the combo can produce.
     */
    public function testTheBrowserPortMapCoversEveryOfferedType(): void
    {
        $ports = ConnectionTypeCatalog::defaultPorts();

        self::assertSame(array_column(ConnectionTypeCatalog::all(), 'value'), array_keys($ports));
        self::assertSame(array_column(ConnectionTypeCatalog::all(), 'port'), array_values($ports));
        self::assertArrayNotHasKey('', $ports, 'The blank "not chosen yet" entry has no port to offer.');
    }

    public function testScanRequestsCoverMediaManagersAndMediaServersButNotProcessing(): void
    {
        $defaults = ConnectionTypeCatalog::scanRequestDefaults();
        self::assertCount(6, $defaults);
        foreach (ConnectionRole::MediaManager->types() as $type) {
            self::assertTrue(ConnectionTypeCatalog::supportsScanRequests($type));
            self::assertSame('all', $defaults[$type]);
        }
        foreach (MediaServerService::cases() as $service) {
            self::assertTrue(ConnectionTypeCatalog::supportsScanRequests($service->value));
            self::assertSame('off', $defaults[$service->value]);
        }
        self::assertFalse(ConnectionTypeCatalog::supportsScanRequests('tdarr'));
        self::assertFalse(ConnectionTypeCatalog::supportsScanRequests(''));
        self::assertArrayNotHasKey('tdarr', $defaults);
        self::assertSame(\App\Connections\Registry\ScanRequests::Off, ConnectionTypeCatalog::scanRequestsDefault(''));
    }

    /**
     * Base URL Path shows for every type on the user's network that can sit under a path, with
     * an example at its own port. Plex never sits under one, and a provider has no address.
     */
    public function testBasePathExamplesCoverTheTypesThatTakeAPath(): void
    {
        $examples = ConnectionTypeCatalog::basePathExamples();

        self::assertSame('http://host:8989/sonarr', $examples['sonarr']);
        self::assertSame('http://host:8096/jellyfin', $examples['jellyfin']);
        self::assertSame('http://host:8096/emby', $examples['emby']);
        self::assertArrayNotHasKey('plex', $examples);
        foreach (ConnectionTypes::all() as $descriptor) {
            self::assertSame(
                $descriptor->takesBasePath && $descriptor->fixedBaseUrl === null,
                isset($examples[$descriptor->type]),
                $descriptor->type,
            );
        }
        self::assertArrayNotHasKey('themoviedb', $examples);
    }
}
