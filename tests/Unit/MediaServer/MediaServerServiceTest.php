<?php

declare(strict_types=1);

namespace Tests\Unit\MediaServer;

use App\Connections\Registry\ConnectionRole;
use App\Connections\Registry\ConnectionTypeDescriptor;
use App\Connections\Registry\ConnectionTypes;
use App\Connections\Registry\ScanRequests;
use App\Kernel\Definitions\ConnectionsDefinitions;
use App\MediaServer\MediaServerService;
use PHPUnit\Framework\TestCase;
use Tests\Support\Connections\FakeConnectionModule;

/** One interned service per media server type in the catalog, read from its descriptor. */
final class MediaServerServiceTest extends TestCase
{
    protected function tearDown(): void
    {
        FakeConnectionModule::$descriptors = [];
        ConnectionTypes::install(ConnectionsDefinitions::MODULES);
    }

    /** ConnectionTypeInventoryTest pins today's three in their default precedence order. */
    public function testTheCasesAreTheMediaServerTypesInCatalogOrder(): void
    {
        self::assertSame(ConnectionRole::MediaServer->types(), array_map(static fn(MediaServerService $service): string => $service->value, MediaServerService::cases()));
    }

    /** One instance per type, so `===`, `in_array()` and `match` compare two services. */
    public function testEachTypeHasOneInstance(): void
    {
        self::assertSame(MediaServerService::from('plex'), MediaServerService::tryFrom('plex'));
        self::assertSame(MediaServerService::cases()[1], MediaServerService::from('jellyfin'));
        self::assertNotSame(MediaServerService::from('jellyfin'), MediaServerService::from('emby'));
    }

    public function testTryFromAnswersNullForATypeOfAnotherRoleAndForAnUnknownString(): void
    {
        self::assertNull(MediaServerService::tryFrom('sonarr'));
        self::assertNull(MediaServerService::tryFrom('tdarr'));
        self::assertNull(MediaServerService::tryFrom('Plex'));
        self::assertNull(MediaServerService::tryFrom(''));
    }

    public function testFromRefusesATypeThatIsNoMediaServer(): void
    {
        $this->expectException(\ValueError::class);
        $this->expectExceptionMessage('"radarr" is not a media server connection type.');

        MediaServerService::from('radarr');
    }

    public function testTheLabelAndTableAliasComeFromTheDescriptor(): void
    {
        $shipped = ['plex' => ['Plex', 'p'], 'jellyfin' => ['Jellyfin', 'j'], 'emby' => ['Emby', 'eb']];
        foreach ($shipped as $type => $expected) {
            $service = MediaServerService::from($type);
            self::assertSame($expected, [$service->label(), $service->tableAlias()], $type);
        }
        foreach (MediaServerService::cases() as $service) {
            $descriptor = ConnectionTypes::find($service->value);
            self::assertNotNull($descriptor);
            self::assertSame([$descriptor->label, $descriptor->tableAlias ?? $service->value], [$service->label(), $service->tableAlias()], $service->value);
        }
    }

    public function testTheSqlLiteralQuotesTheType(): void
    {
        self::assertSame("'emby'", MediaServerService::from('emby')->sqlLiteral());
    }

    public function testTheRemoteIdLabelComesFromTheDescriptor(): void
    {
        self::assertSame('Rating Key', MediaServerService::from('plex')->remoteIdLabel());
        self::assertSame('Item ID', MediaServerService::from('jellyfin')->remoteIdLabel());
    }

    public function testPlexIsTheServerThatWritesCast(): void
    {
        self::assertSame(
            ['plex' => true, 'jellyfin' => false, 'emby' => false],
            array_combine(
                array_map(static fn(MediaServerService $service): string => $service->value, MediaServerService::cases()),
                array_map(static fn(MediaServerService $service): bool => $service->writesCast(), MediaServerService::cases()),
            ),
        );
    }

    /** Scheme matching ignores case and requires the complete delimiter at the start. */
    public function testInternalGuidsRequireADeclaredSchemeAtTheStart(): void
    {
        $plex = MediaServerService::from('plex');
        $jellyfin = MediaServerService::from('jellyfin');
        foreach (['plex://movie/abc', 'PLEX://movie/abc', 'pLeX://episode/abc', 'plex://'] as $guid) {
            self::assertTrue($plex->isInternalGuid($guid), $guid);
            self::assertFalse($jellyfin->isInternalGuid($guid), $guid);
        }
        foreach (['', 'plex', 'plex:/movie/abc', 'plex:movie/abc', 'plexs://movie/abc', 'prefixplex://movie/abc', 'https://example.com/plex://movie/abc', 'com.plexapp.agents.imdb://tt1234567?lang=en'] as $guid) {
            self::assertFalse($plex->isInternalGuid($guid), $guid);
            self::assertFalse($jellyfin->isInternalGuid($guid), $guid);
        }
    }

    /** A module supplies its item label and internal GUID schemes through the catalog. */
    public function testANewModuleDeclaresItsOwnRemoteIdLabelAndInternalGuidSchemes(): void
    {
        FakeConnectionModule::$descriptors = [
            new ConnectionTypeDescriptor('fakeserver', ConnectionRole::MediaServer, 'FakeServer', 9100, null, ScanRequests::Off, remoteIdLabel: 'Object handle', internalGuidSchemes: ['fake', 'PrIvAtE']),
        ];
        ConnectionTypes::install([...ConnectionsDefinitions::MODULES, FakeConnectionModule::class]);

        $service = MediaServerService::from('fakeserver');
        self::assertSame('Object handle', $service->remoteIdLabel());
        foreach (['fake://movie/abc', 'FAKE://movie/abc', 'private://movie/abc', 'PRIVATE://movie/abc'] as $guid) {
            self::assertTrue($service->isInternalGuid($guid), $guid);
        }
        foreach (['', 'fake:/movie/abc', 'fakeother://movie/abc', 'prefixfake://movie/abc', 'plex://movie/abc'] as $guid) {
            self::assertFalse($service->isInternalGuid($guid), $guid);
        }
    }

    /** A precedence list orders the services it names and appends the rest in catalog order. */
    public function testOrderFromPrecedenceProjectsAMixedSourceList(): void
    {
        // A media server type beyond the three follows them in catalog order.
        $others = array_values(array_filter(
            MediaServerService::cases(),
            static fn(MediaServerService $service): bool => !in_array($service->value, ['plex', 'jellyfin', 'emby'], true),
        ));
        self::assertSame(
            [MediaServerService::from('emby'), MediaServerService::from('plex'), MediaServerService::from('jellyfin'), ...$others],
            MediaServerService::orderFromPrecedence(['servarr', 'emby', 'mediainfo', 'plex', 'emby']),
        );
        self::assertSame(MediaServerService::cases(), MediaServerService::orderFromPrecedence([]));
    }

    /**
     * A media server type a new module declares is a service with no other edit, labeled by
     * its descriptor and aliased by its type when it declares no alias.
     */
    public function testATypeANewModuleDeclaresIsAService(): void
    {
        FakeConnectionModule::$descriptors = [
            new ConnectionTypeDescriptor('fakeserver', ConnectionRole::MediaServer, 'FakeServer', 9100, null, ScanRequests::Off),
        ];
        ConnectionTypes::install([...ConnectionsDefinitions::MODULES, FakeConnectionModule::class]);

        $service = MediaServerService::from('fakeserver');
        $cases = MediaServerService::cases();
        self::assertSame($service, end($cases));
        self::assertSame('FakeServer', $service->label());
        self::assertSame('fakeserver', $service->tableAlias());
        self::assertSame([...array_slice($cases, 0, -1), $service], MediaServerService::orderFromPrecedence(['servarr']));
    }
}
