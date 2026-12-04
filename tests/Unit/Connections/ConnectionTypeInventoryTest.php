<?php

declare(strict_types=1);

namespace Tests\Unit\Connections;

use App\Config\ServiceIconCatalog;
use App\Connections\Bazarr\BazarrConnectionTester;
use App\Connections\FileFlows\FileFlowsConnectionTester;
use App\Connections\Jellyfin\Probes\JellyfinFamilyConnectionTester;
use App\Connections\Plex\Probes\PlexConnectionTester;
use App\Connections\Registry\ConnectionRole;
use App\Connections\Registry\ConnectionTester;
use App\Connections\Registry\ConnectionTypeCatalog;
use App\Connections\Registry\ConnectionTypeDescriptor;
use App\Connections\Registry\ConnectionTypes;
use App\Connections\Servarr\Probes\ServarrConnectionTester;
use App\Connections\Tdarr\TdarrConnectionTester;
use App\Connections\Tmdb\TmdbConnectionTester;
use App\Connections\Tvdb\TvdbConnectionTester;
use App\Connections\Unmanic\UnmanicConnectionTester;
use App\Kernel\Definitions\ConnectionsDefinitions;
use App\MediaServer\MediaServerService;
use DI\Container;
use PHPUnit\Framework\TestCase;

/**
 * Today's connection types, their order, their roles, their ports and their marks, written out.
 *
 * Every other test reads the catalog, so a new type fails only here, and the type list a
 * reviewer sees change is this one file. docs/CONNECTIONS.md names it as the step that
 * records a new type.
 */
final class ConnectionTypeInventoryTest extends TestCase
{
    public function testTheMediaManagersComeFirstThenBazarrThenTdarrThenTheMediaServersThenTheMetadataProviders(): void
    {
        self::assertSame(
            ['App\Connections\Servarr\ServarrModule', 'App\Connections\Bazarr\BazarrModule', 'App\Connections\Tdarr\TdarrModule', 'App\Connections\Unmanic\UnmanicModule', 'App\Connections\FileFlows\FileFlowsModule', 'App\Connections\Plex\PlexModule', 'App\Connections\Jellyfin\JellyfinModule', 'App\Connections\Tvdb\TvdbModule', 'App\Connections\Tmdb\TmdbModule'],
            ConnectionsDefinitions::MODULES,
        );
    }

    public function testTheInstalledCatalogListsEveryTypeInModuleOrder(): void
    {
        self::assertSame(
            ['radarr', 'sonarr', 'lidarr', 'bazarr', 'tdarr', 'unmanic', 'fileflows', 'plex', 'jellyfin', 'emby', 'thetvdb', 'themoviedb'],
            array_map(static fn(ConnectionTypeDescriptor $d): string => $d->type, ConnectionTypes::all()),
        );
    }

    public function testTypesOfListsEachRolesTypesInModuleOrder(): void
    {
        self::assertSame(['radarr', 'sonarr', 'lidarr'], ConnectionTypes::typesOf(ConnectionRole::MediaManager));
        self::assertSame(['bazarr'], ConnectionTypes::typesOf(ConnectionRole::SubtitleManager));
        self::assertSame(['plex', 'jellyfin', 'emby'], ConnectionTypes::typesOf(ConnectionRole::MediaServer));
        self::assertSame(['tdarr', 'unmanic', 'fileflows'], ConnectionTypes::typesOf(ConnectionRole::Processing));
        self::assertSame(['thetvdb', 'themoviedb'], ConnectionTypes::typesOf(ConnectionRole::MetadataProvider));
    }

    public function testAllTypesListsTheMediaManagersFirstThenTheSubtitleManagersThenProcessingThenTheMediaServersThenTheMetadataProviders(): void
    {
        self::assertSame(['radarr', 'sonarr', 'lidarr', 'bazarr', 'tdarr', 'unmanic', 'fileflows', 'plex', 'jellyfin', 'emby', 'thetvdb', 'themoviedb'], ConnectionRole::allTypes());
    }

    public function testTheSqlLiteralListsTheRolesTypesInOrder(): void
    {
        self::assertSame("'radarr','sonarr','lidarr'", ConnectionRole::MediaManager->sqlLiteral());
        self::assertSame("'bazarr'", ConnectionRole::SubtitleManager->sqlLiteral());
        self::assertSame("'plex','jellyfin','emby'", ConnectionRole::MediaServer->sqlLiteral());
        self::assertSame("'tdarr','unmanic','fileflows'", ConnectionRole::Processing->sqlLiteral());
        self::assertSame("'thetvdb','themoviedb'", ConnectionRole::MetadataProvider->sqlLiteral());
    }

    /** The types the dialog offered before the catalog keep their order and ports, and TheTVDB and TMDB follow on 443. */
    public function testTheDialogListsTodaysTypesInTodaysOrderWithTodaysPorts(): void
    {
        self::assertSame(
            [
                'radarr' => 7878, 'sonarr' => 8989, 'lidarr' => 8686, 'bazarr' => 6767, 'tdarr' => 8265, 'unmanic' => 8888, 'fileflows' => 19200,
                'plex' => 32400, 'jellyfin' => 8096, 'emby' => 8096, 'thetvdb' => 443, 'themoviedb' => 443,
            ],
            ConnectionTypeCatalog::defaultPorts(),
        );
    }

    /** The connection marks the service icon catalog held as a constant before the descriptors carried them. */
    public function testTheConnectionMarksAreTodaysIcons(): void
    {
        $marks = array_intersect_key(ServiceIconCatalog::all(), array_flip(ConnectionRole::allTypes()));
        ksort($marks);

        self::assertSame([
            'bazarr' => ['logo' => 'bazarr', 'title' => 'Bazarr'],
            'emby' => ['logo' => 'emby', 'title' => 'Emby metadata'],
            'fileflows' => ['logo' => 'fileflows', 'title' => 'FileFlows'],
            'jellyfin' => ['logo' => 'jellyfin', 'title' => 'Jellyfin metadata'],
            'lidarr' => ['logo' => 'lidarr', 'title' => 'Lidarr'],
            'plex' => ['logo' => 'plex', 'title' => 'Plex metadata'],
            'radarr' => ['logo' => 'radarr', 'title' => 'Radarr'],
            'sonarr' => ['logo' => 'sonarr', 'title' => 'Sonarr'],
            'tdarr' => ['logo' => 'tdarr', 'title' => 'Tdarr'],
            'themoviedb' => ['logo' => 'tmdb', 'title' => 'TMDB'],
            'thetvdb' => ['logo' => 'tvdb', 'title' => 'TVDB'],
            'unmanic' => ['logo' => 'unmanic', 'title' => 'Unmanic'],
        ], $marks);
    }

    public function testTheMediaServerCasesAreInTheDefaultPrecedenceOrder(): void
    {
        self::assertSame(
            ['plex', 'jellyfin', 'emby'],
            array_map(static fn(MediaServerService $service): string => $service->value, MediaServerService::cases()),
        );
    }

    public function testServicesImplementingResolvesAPortsServicesInModuleOrder(): void
    {
        $container = self::createStub(Container::class);
        $container->method('get')->willReturnCallback(static fn(string $id): object => class_exists($id) ? (new \ReflectionClass($id))->newInstanceWithoutConstructor() : new \stdClass());

        self::assertSame(
            [ServarrConnectionTester::class, BazarrConnectionTester::class, TdarrConnectionTester::class, UnmanicConnectionTester::class, FileFlowsConnectionTester::class, PlexConnectionTester::class, JellyfinFamilyConnectionTester::class, TvdbConnectionTester::class, TmdbConnectionTester::class],
            array_map(static fn(object $tester): string => $tester::class, ConnectionsDefinitions::servicesImplementing($container, ConnectionTester::class)),
        );
    }
}
