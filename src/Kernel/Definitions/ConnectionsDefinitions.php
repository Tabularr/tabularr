<?php

declare(strict_types=1);

namespace App\Kernel\Definitions;

use App\Config\Config;
use App\Connections\Bazarr\BazarrModule;
use App\Connections\FileFlows\FileFlowsModule;
use App\Connections\FileFlows\FileFlowsQueueProbe;
use App\Connections\Jellyfin\JellyfinModule;
use App\Connections\Jellyfin\Probes\JellyfinFamilyPlaybackProbe;
use App\Connections\Plex\PlexModule;
use App\Connections\Plex\Probes\PlexPlaybackProbe;
use App\Connections\Registry\ConnectionDataPurge;
use App\Connections\Registry\ConnectionDataPurges;
use App\Connections\Registry\ConnectionLibraryFileCounts;
use App\Connections\Registry\ConnectionLibraryFileCountsRegistry;
use App\Connections\Registry\ConnectionMonitoringDuty;
use App\Connections\Registry\ConnectionProbe;
use App\Connections\Registry\ConnectionRepository;
use App\Connections\Registry\ConnectionRootFolders;
use App\Connections\Registry\ConnectionRootFoldersRegistry;
use App\Connections\Registry\ConnectionTester;
use App\Connections\Registry\ConnectionTesterRegistry;
use App\Connections\Registry\ConnectionTypeChangePurge;
use App\Connections\Registry\ConnectionTypeChangePurges;
use App\Connections\Registry\ConnectionTypes;
use App\Connections\Registry\ConnectionUseChange;
use App\Connections\Registry\ConnectionWebIdentity;
use App\Connections\Registry\ConnectionWebIdentityRegistry;
use App\Connections\Registry\Detection\ConnectionDetector;
use App\Connections\Registry\Detection\ConnectionDetectorRegistry;
use App\Connections\Registry\SignIn\ConnectionPasswordSignIn;
use App\Connections\Registry\SignIn\ConnectionPasswordSignInRegistry;
use App\Connections\Registry\SignIn\ConnectionSignIn;
use App\Connections\Registry\SignIn\ConnectionSignInRegistry;
use App\Connections\Servarr\ServarrModule;
use App\Connections\Tdarr\TdarrModule;
use App\Connections\Tdarr\TdarrQueueProbe;
use App\Connections\Tmdb\TmdbAddress;
use App\Connections\Tmdb\TmdbClient;
use App\Connections\Tmdb\TmdbConnectionTester;
use App\Connections\Tmdb\TmdbModule;
use App\Connections\Tvdb\TvdbModule;
use App\Connections\Unmanic\UnmanicModule;
use App\Connections\Unmanic\UnmanicQueueProbe;
use App\Library\Merge\ConnectionUseOwedMerges;
use App\Library\Merge\TypeChangeOwedMerges;
use App\Library\TitleTags\TitleTagConnectionPurge;
use App\MediaManager\Repositories\MediaManagerConnectionPurge;
use App\MediaManager\Repositories\MediaManagerDataPurge;
use App\MediaServer\Repositories\MediaServerDataPurge;
use App\MediaServer\Repositories\MediaServerSweepRepository;

use function DI\autowire;

use DI\Container;

use function DI\factory;
use function DI\get;

/**
 * The connection modules, and the DI definitions for the connection registries.
 *
 * {@see MODULES} is the one list of adapters. Its order, and each module's descriptor order,
 * is the order the connection dialog lists the types: media managers, then Tdarr, then the
 * media servers, then the metadata providers. `Bootstrap` installs it into {@see ConnectionTypes}, and the registries
 * collect their services from the modules installed there.
 */
final class ConnectionsDefinitions
{
    use ResolvesFromContainer;

    /** @var list<class-string<\App\Connections\Registry\ConnectionModule>> */
    public const array MODULES = [
        ServarrModule::class,
        BazarrModule::class,
        TdarrModule::class,
        UnmanicModule::class,
        FileFlowsModule::class,
        PlexModule::class,
        JellyfinModule::class,
        TvdbModule::class,
        TmdbModule::class,
    ];

    /** @return array<string, mixed> */
    public static function definitions(): array
    {
        return [
            ConnectionMonitoringDuty::class => autowire(),
            ConnectionProbe::class      => autowire(),
            // App\Connections\Registry declares the port a connection taken into use or out of it
            // tells, and a metadata provider connection's titles are owed a merge by it. PHP-DI skips
            // the optional parameter, so production binds it here.
            ConnectionUseChange::class => autowire(ConnectionUseOwedMerges::class),
            ConnectionRepository::class => autowire()
                ->constructorParameter('useChange', get(ConnectionUseChange::class)),
            // App\Connections\Registry declares the purge a deletion and Clear Data need. The trash
            // restore records, the tag settings, and the confirmed metadata provider matches stay.
            ConnectionDataPurge::class => factory(
                static fn(Container $container): ConnectionDataPurge => new ConnectionDataPurges(
                    self::resolve($container, MediaServerDataPurge::class),
                    self::resolve($container, MediaManagerDataPurge::class),
                    self::resolve($container, \App\MetadataProvider\MetadataProviderDataPurge::class),
                    self::resolve($container, \App\Library\RecentChanges\ConnectionReadPurge::class),
                    self::resolve($container, \App\MediaProcessing\Subtitles\Downloads\SubtitleDownloadDataPurge::class),
                ),
            ),
            // App\Connections\Registry declares the purge a connection type change needs. It
            // deletes the media-server satellites, the media manager satellites, tags and
            // custom formats, then the connection's tag links, skips and settings.
            ConnectionTypeChangePurge::class => factory(
                static fn(Container $container): ConnectionTypeChangePurge => new ConnectionTypeChangePurges(
                    self::resolve($container, TypeChangeOwedMerges::class),
                    self::resolve($container, MediaServerSweepRepository::class),
                    self::resolve($container, MediaManagerConnectionPurge::class),
                    self::resolve($container, TitleTagConnectionPurge::class),
                    self::resolve($container, \App\MetadataProvider\MetadataProviderConnectionPurge::class),
                ),
            ),
            // A failed Plex or Jellyfin request names the connection at the address it asked, and
            // PHP-DI skips the optional parameter the tests leave out, so production binds it here.
            \App\Connections\Plex\Clients\PlexApiClient::class => autowire()
                ->constructorParameter('names', get(\App\Connections\Registry\ConnectionNameAt::class)),
            \App\Connections\Jellyfin\Clients\JellyfinFamilyApiClient::class => autowire()
                ->constructorParameter('names', get(\App\Connections\Registry\ConnectionNameAt::class)),
            \App\Connections\Jellyfin\MetadataLocks\JellyfinFamilyItemEditor::class => autowire()
                ->constructorParameter('names', get(\App\Connections\Registry\ConnectionNameAt::class)),
            // The Plex metadata provider setup and the media managers' cover read write the one line
            // of a failed request themselves, which takes the logger and the names they leave optional.
            \App\Connections\Plex\ProviderSetup\PlexMetadataAgentClient::class => autowire()
                ->constructorParameter('logger', get(\App\Core\Logging\LoggerInterface::class))
                ->constructorParameter('names', get(\App\Connections\Registry\ConnectionNameAt::class)),
            \App\Connections\Servarr\Cover\ServarrCoverClient::class => autowire()
                ->constructorParameter('logger', get(\App\Core\Logging\LoggerInterface::class))
                ->constructorParameter('names', get(\App\Connections\Registry\ConnectionNameAt::class)),
            // A run over files asks a media manager that did not answer, or that the connection
            // monitor holds unavailable, nothing more, and names it once. The watch is one for the
            // process, and each of these takes it as an optional parameter PHP-DI skips.
            \App\Connections\Registry\ConnectionRunWatch::class => autowire(),
            \App\Connections\Servarr\Clients\ServarrFetchFailureTracker::class => autowire()
                ->constructorParameter('runWatch', get(\App\Connections\Registry\ConnectionRunWatch::class)),
            \App\Connections\Servarr\Updates\ServarrProcessor::class => autowire()
                ->constructorParameter('runWatch', get(\App\Connections\Registry\ConnectionRunWatch::class))
                ->constructorParameter('keptTitles', get(\App\Connections\Servarr\Updates\TitlesKeptFromTheirFolder::class)),
            \App\Connections\Servarr\Updates\LidarrUpdateProcessor::class => autowire()
                ->constructorParameter('keptTitles', get(\App\Connections\Servarr\Updates\TitlesKeptFromTheirFolder::class)),
            \App\Connections\Servarr\Services\ServarrFileRecords::class => autowire()
                ->constructorParameter('runWatch', get(\App\Connections\Registry\ConnectionRunWatch::class))
                ->constructorParameter('runReads', get(\App\Connections\Servarr\Resolution\ServarrRunTitleReads::class)),
            // A run that renames files reads each series or movie once before the files move and once after the
            // library scan, and these four share those reads through the one instance of the run's reads.
            \App\Connections\Servarr\Resolution\ServarrRunTitleReads::class => autowire(),
            \App\Connections\Servarr\Resolution\ServarrTitleResolver::class => autowire()
                ->constructorParameter('runReads', get(\App\Connections\Servarr\Resolution\ServarrRunTitleReads::class)),
            \App\Connections\Servarr\Updates\ServarrSyncCoordinator::class => autowire()
                ->constructorParameter('runReads', get(\App\Connections\Servarr\Resolution\ServarrRunTitleReads::class)),
            \App\Connections\Servarr\Services\LidarrFolderRescan::class => autowire()
                ->constructorParameter('runWatch', get(\App\Connections\Registry\ConnectionRunWatch::class)),
            \App\Connections\Servarr\Services\ServarrSyncService::class => autowire()
                ->constructorParameter('runWatch', get(\App\Connections\Registry\ConnectionRunWatch::class)),
            \App\Connections\Servarr\Sync\ServarrItemReconcile::class => autowire()
                ->constructorParameter('runReads', get(\App\Connections\Servarr\Resolution\ServarrRunTitleReads::class)),
            // PHP-DI skips optional parameters, so production binds the live settings.
            TdarrQueueProbe::class   => autowire()
                ->constructorParameter('config', get(Config::class)),
            UnmanicQueueProbe::class => autowire()
                ->constructorParameter('config', get(Config::class)),
            FileFlowsQueueProbe::class => autowire()
                ->constructorParameter('config', get(Config::class)),
            PlexPlaybackProbe::class => autowire()
                ->constructorParameter('config', get(Config::class)),
            JellyfinFamilyPlaybackProbe::class => autowire()
                ->constructorParameter('config', get(Config::class)),
            // TMDB's requests go to the address a development install names, so the address
            // reads the live settings and its client and connection test take it.
            TmdbAddress::class => autowire()
                ->constructorParameter('config', get(Config::class)),
            TmdbClient::class => autowire()
                ->constructorParameter('address', get(TmdbAddress::class)),
            TmdbConnectionTester::class => autowire()
                ->constructorParameter('address', get(TmdbAddress::class)),
            ConnectionTesterRegistry::class => factory(
                static fn(Container $container): ConnectionTesterRegistry => new ConnectionTesterRegistry(self::keyedByType(
                    self::servicesImplementing($container, ConnectionTester::class),
                    static fn(ConnectionTester $tester): array => $tester->types(),
                )),
            ),
            ConnectionRootFoldersRegistry::class => factory(
                static fn(Container $container): ConnectionRootFoldersRegistry => new ConnectionRootFoldersRegistry(self::keyedByType(
                    self::servicesImplementing($container, ConnectionRootFolders::class),
                    static fn(ConnectionRootFolders $reader): array => $reader->types(),
                )),
            ),
            ConnectionLibraryFileCountsRegistry::class => factory(
                static fn(Container $container): ConnectionLibraryFileCountsRegistry => new ConnectionLibraryFileCountsRegistry(self::keyedByType(
                    self::servicesImplementing($container, ConnectionLibraryFileCounts::class),
                    static fn(ConnectionLibraryFileCounts $counter): array => $counter->types(),
                )),
            ),
            ConnectionWebIdentityRegistry::class => factory(
                static fn(Container $container): ConnectionWebIdentityRegistry => new ConnectionWebIdentityRegistry(self::keyedByType(
                    self::servicesImplementing($container, ConnectionWebIdentity::class),
                    static fn(ConnectionWebIdentity $check): array => $check->types(),
                )),
            ),
            ConnectionDetectorRegistry::class => factory(
                static fn(Container $container): ConnectionDetectorRegistry => new ConnectionDetectorRegistry(self::keyedByType(
                    self::servicesImplementing($container, ConnectionDetector::class),
                    static fn(ConnectionDetector $detector): array => $detector->types(),
                )),
            ),
            ConnectionSignInRegistry::class => factory(
                static fn(Container $container): ConnectionSignInRegistry => new ConnectionSignInRegistry(self::keyedByType(
                    self::servicesImplementing($container, ConnectionSignIn::class),
                    static fn(ConnectionSignIn $signIn): array => $signIn->types(),
                )),
            ),
            ConnectionPasswordSignInRegistry::class => factory(
                static fn(Container $container): ConnectionPasswordSignInRegistry => new ConnectionPasswordSignInRegistry(self::keyedByType(
                    self::servicesImplementing($container, ConnectionPasswordSignIn::class),
                    static fn(ConnectionPasswordSignIn $signIn): array => $signIn->types(),
                )),
            ),
        ];
    }

    /**
     * Resolves every class an installed module's `services()` lists that implements `$port`,
     * in {@see ConnectionTypes::modules()} order and then in `services()` order. Production
     * installs {@see MODULES}, and a test that installs a fake module beside them reaches its
     * services through the same factories.
     *
     * @template T of object
     * @param class-string<T> $port
     * @return list<T>
     */
    public static function servicesImplementing(Container $container, string $port): array
    {
        $services = [];
        foreach (ConnectionTypes::modules() as $module) {
            foreach ($module::services() as $service) {
                if (is_a($service, $port, true)) {
                    /** @var T $resolved */
                    $resolved = $container->get($service);
                    $services[] = $resolved;
                }
            }
        }

        return $services;
    }

    /**
     * Keys a port's services by the connection types each serves.
     *
     * A type two services serve throws, naming the type and both classes, because a dispatch
     * that picked either would hide a defect in a module.
     *
     * @template T of object
     * @param list<T> $services
     * @param \Closure(T): list<string> $typesOf
     * @return array<string, T>
     */
    public static function keyedByType(array $services, \Closure $typesOf): array
    {
        $byType = [];
        foreach ($services as $service) {
            foreach ($typesOf($service) as $type) {
                if (isset($byType[$type])) {
                    throw new \LogicException(sprintf(
                        'The connection type "%s" is served by both %s and %s.',
                        $type,
                        $byType[$type]::class,
                        $service::class,
                    ));
                }
                $byType[$type] = $service;
            }
        }

        return $byType;
    }
}
