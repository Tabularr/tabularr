<?php

declare(strict_types=1);

namespace App\Kernel\Definitions;

use App\Config\AppDataRoot;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\ResultHandler;
use App\Library\Rename\OwedNameTrade;
use App\Library\Rename\OwedNameTradeRepository;
use App\MediaServer\EpisodeOrders\MediaServerShowOrders;
use App\MediaServer\EpisodeOrders\MediaServerShowOrdersRegistry;
use App\MediaServer\MediaServerArtworkSource;
use App\MediaServer\MediaServerArtworkSources;
use App\MediaServer\MediaServerCastPhotoSource;
use App\MediaServer\MediaServerCastPhotoSources;
use App\MediaServer\MediaServerDeepLink;
use App\MediaServer\MediaServerDeepLinks;
use App\MediaServer\MediaServerIdentityRefresh;
use App\MediaServer\MediaServerIdentityRefreshes;
use App\MediaServer\MetadataLocks\MediaServerMetadataLocks;
use App\MediaServer\MetadataLocks\MediaServerMetadataLocksRegistry;
use App\MediaServer\NfoReads\MediaServerNfoReader;
use App\MediaServer\NfoReads\MediaServerNfoReaders;
use App\MediaServer\NfoReads\NfoReadLedgers;
use App\MediaServer\Notify\AskConnectionsOptionsResolver;
use App\MediaServer\Notify\LibraryChangeBroadcaster;
use App\MediaServer\Notify\MediaServerNotifier;
use App\MediaServer\Notify\MediaServerNotifyClient;
use App\MediaServer\Notify\MediaServerNotifyClients;
use App\MediaServer\Notify\MediaServerNotifyOptionsResolver;
use App\MediaServer\Notify\RemovalLedgers;
use App\MediaServer\Notify\RequestPacer;
use App\MediaServer\Notify\RescanConnections;
use App\MediaServer\Notify\ServerKeyReader;
use App\MediaServer\Plexmatch\PlexmatchReader;
use App\MediaServer\Plexmatch\PlexmatchReaders;
use App\MediaServer\ProviderSetup\MediaServerProviderSetup;
use App\MediaServer\ProviderSetup\MediaServerProviderSetups;
use App\MediaServer\SeriesWriters\SeriesTwins;
use App\MediaServer\SeriesWriters\SeriesWriters;
use App\MediaServer\Sync\MediaServerAdapters;
use App\MediaServer\Sync\MediaServerSync;
use App\MediaServer\Sync\MediaServerSyncAdapter;
use App\MediaServer\Sync\MediaServerSyncStatistics;
use App\MediaServer\WatchHistory\MediaServerWatchHistories;
use App\MediaServer\WatchHistory\MediaServerWatchHistory;
use App\MediaServer\WatchHistory\PutBack\WatchPutBackLedgers;
use App\MediaServer\WatchHistory\PutBack\WatchPutBackService;

use function DI\autowire;

use DI\Container;

use function DI\factory;
use function DI\get;

/** The DI definitions for the App\MediaServer domain. */
final class MediaServerDefinitions
{
    use ResolvesFromContainer;

    /** @return array<string, mixed> */
    public static function definitions(): array
    {
        return [
            // The run watch is optional for the tests, and PHP-DI skips an optional parameter.
            LibraryChangeBroadcaster::class => autowire()
                ->constructorParameter('runWatch', get(\App\Connections\Registry\ConnectionRunWatch::class)),
            // The reach is optional for the tests that build the pipeline without one, and
            // PHP-DI skips an optional parameter, so it is named here.
            \App\MediaServer\Sync\MediaServerSyncPipeline::class => autowire()
                ->constructorParameter('reach', get(\App\Connections\Registry\ConnectionReach::class))
                ->constructorParameter('runWatch', get(\App\Connections\Registry\ConnectionRunWatch::class)),
            // The lock tasks leave out a server the connection monitor holds unavailable, and the
            // reach is optional for the tests that build the factory without one.
            \App\MediaServer\MetadataLocks\MetadataLockRunFactory::class => autowire()
                ->constructorParameter('reach', get(\App\Connections\Registry\ConnectionReach::class)),
            MediaServerNotifier::class => autowire()
                ->constructorParameter('runWatch', get(\App\Connections\Registry\ConnectionRunWatch::class))
                ->constructorParameter('heldTitles', get(\App\MediaServer\Repositories\MediaServerTitleRepository::class))
                ->constructorParameter('leftFolders', get(\App\MediaServer\Repositories\MediaServerLeftFolderRepository::class)),
            \App\Connections\Jellyfin\Notify\JellyfinFamilyNotifyClient::class => autowire()
                ->constructorParameter('runWatch', get(\App\Connections\Registry\ConnectionRunWatch::class))
                ->constructorParameter('logger', get(\App\Core\Logging\LoggerInterface::class)),
            ServerKeyReader::class => autowire(),
            MediaServerNotifyOptionsResolver::class => autowire(),
            AskConnectionsOptionsResolver::class => autowire(),
            RescanConnections::class => autowire(),
            // The statistics step is optional, so autowiring would leave it out.
            MediaServerSync::class => autowire()->constructorParameter('statistics', get(MediaServerSyncStatistics::class)),
            MediaServerDeepLinks::class => factory(static fn(Container $container): MediaServerDeepLinks => new MediaServerDeepLinks(
                ConnectionsDefinitions::keyedByType(
                    ConnectionsDefinitions::servicesImplementing($container, MediaServerDeepLink::class),
                    static fn(MediaServerDeepLink $links): array => $links->types(),
                ),
            )),
            // The media server ports are collected from the connection modules, so a new media
            // server type reaches them through its module alone.
            MediaServerAdapters::class => factory(static fn(Container $container): MediaServerAdapters => new MediaServerAdapters(
                ConnectionsDefinitions::keyedByType(
                    ConnectionsDefinitions::servicesImplementing($container, MediaServerSyncAdapter::class),
                    static fn(MediaServerSyncAdapter $adapter): array => $adapter->types(),
                ),
            )),
            MediaServerNotifyClients::class => factory(static fn(Container $container): MediaServerNotifyClients => new MediaServerNotifyClients(
                ConnectionsDefinitions::keyedByType(
                    ConnectionsDefinitions::servicesImplementing($container, MediaServerNotifyClient::class),
                    static fn(MediaServerNotifyClient $client): array => $client->types(),
                ),
            )),
            MediaServerWatchHistories::class => factory(static fn(Container $container): MediaServerWatchHistories => new MediaServerWatchHistories(
                ConnectionsDefinitions::keyedByType(
                    ConnectionsDefinitions::servicesImplementing($container, MediaServerWatchHistory::class),
                    static fn(MediaServerWatchHistory $history): array => $history->types(),
                ),
            )),
            MediaServerShowOrdersRegistry::class => factory(static fn(Container $container): MediaServerShowOrdersRegistry => new MediaServerShowOrdersRegistry(
                ConnectionsDefinitions::keyedByType(
                    ConnectionsDefinitions::servicesImplementing($container, MediaServerShowOrders::class),
                    static fn(MediaServerShowOrders $orders): array => $orders->types(),
                ),
            )),
            MediaServerMetadataLocksRegistry::class => factory(static fn(Container $container): MediaServerMetadataLocksRegistry => new MediaServerMetadataLocksRegistry(
                ConnectionsDefinitions::keyedByType(
                    ConnectionsDefinitions::servicesImplementing($container, MediaServerMetadataLocks::class),
                    static fn(MediaServerMetadataLocks $locks): array => $locks->types(),
                ),
            )),
            MediaServerProviderSetups::class => factory(static fn(Container $container): MediaServerProviderSetups => new MediaServerProviderSetups(
                ConnectionsDefinitions::keyedByType(
                    ConnectionsDefinitions::servicesImplementing($container, MediaServerProviderSetup::class),
                    static fn(MediaServerProviderSetup $setup): array => $setup->types(),
                ),
            )),
            PlexmatchReaders::class => factory(static fn(Container $container): PlexmatchReaders => new PlexmatchReaders(
                ConnectionsDefinitions::keyedByType(
                    ConnectionsDefinitions::servicesImplementing($container, PlexmatchReader::class),
                    static fn(PlexmatchReader $reader): array => $reader->types(),
                ),
            )),
            MediaServerNfoReaders::class => factory(static fn(Container $container): MediaServerNfoReaders => new MediaServerNfoReaders(
                ConnectionsDefinitions::keyedByType(
                    ConnectionsDefinitions::servicesImplementing($container, MediaServerNfoReader::class),
                    static fn(MediaServerNfoReader $reader): array => $reader->types(),
                ),
            )),
            MediaServerArtworkSources::class => factory(static fn(Container $container): MediaServerArtworkSources => new MediaServerArtworkSources(
                ConnectionsDefinitions::keyedByType(
                    ConnectionsDefinitions::servicesImplementing($container, MediaServerArtworkSource::class),
                    static fn(MediaServerArtworkSource $source): array => $source->types(),
                ),
            )),
            MediaServerCastPhotoSources::class => factory(static fn(Container $container): MediaServerCastPhotoSources => new MediaServerCastPhotoSources(
                ConnectionsDefinitions::keyedByType(
                    ConnectionsDefinitions::servicesImplementing($container, MediaServerCastPhotoSource::class),
                    static fn(MediaServerCastPhotoSource $source): array => $source->types(),
                ),
            )),
            MediaServerIdentityRefresh::class => factory(static fn(Container $container): MediaServerIdentityRefresh => new MediaServerIdentityRefreshes(
                ...ConnectionsDefinitions::servicesImplementing($container, MediaServerIdentityRefresh::class),
            )),
            // The lock directory is passed rather than autowired, for the reason
            // MigrationLock and ProcessBootLatch are built from a path. It has to be the
            // same directory every process opens, resolved from the data root, so a worktree
            // paces against its own files instead of throttling the main checkout's app and
            // two task workers under one install share one gap.
            //
            // It is shared within the process too, so the degraded in-memory fallback spans
            // a worker's dispatches when no lock file can be opened.
            RequestPacer::class => factory(function (Container $container): RequestPacer {
                return new RequestPacer(
                    AppDataRoot::runtimeDir() . '/' . AppDataRoot::PACING_FOLDER,
                    self::resolve($container, LoggerInterface::class),
                );
            }),

            // The task workers leave their ledgers here, and the background runner looks here.
            RemovalLedgers::class => factory(static fn(Container $container): RemovalLedgers => new RemovalLedgers(
                AppDataRoot::runtimeDir() . '/' . AppDataRoot::MEDIA_SERVER_OWED_FOLDER,
                self::resolve($container, LoggerInterface::class),
            )),
            // Write NFO Files leaves its ledgers here, and the background runner asks the servers from them.
            NfoReadLedgers::class => factory(static fn(Container $container): NfoReadLedgers => new NfoReadLedgers(
                AppDataRoot::runtimeDir() . '/' . AppDataRoot::NFO_READS_OWED_FOLDER,
                self::resolve($container, LoggerInterface::class),
            )),
            WatchPutBackLedgers::class => factory(static fn(Container $container): WatchPutBackLedgers => new WatchPutBackLedgers(
                AppDataRoot::runtimeDir() . '/' . AppDataRoot::WATCH_HISTORY_OWED_FOLDER,
                self::resolve($container, LoggerInterface::class),
                static function () use ($container): array {
                    $trades = self::resolve($container, OwedNameTradeRepository::class)->all()->log(self::resolve($container, ResultHandler::class), __METHOD__);

                    return $trades->isSuccess() ? array_merge(...array_map(static fn(OwedNameTrade $trade): array => $trade->paths(), $trades->getValue())) : [];
                },
            )),
            \App\MediaServer\Notify\OwedScanDuty::class => autowire()
                ->constructorParameter('mediaManagers', self::deferred(\App\MediaManager\MediaManagerChangeSinks::class, \App\MediaManager\MediaManagerChangeSink::class)),
            \App\MediaServer\NfoReads\NfoReadDuty::class => autowire()
                ->constructorParameter('writers', self::deferred(SeriesWriters::class)),
            SeriesWriters::class => factory(static fn(Container $container): SeriesWriters => new SeriesWriters(
                AppDataRoot::runtimeDir() . '/' . AppDataRoot::SERIES_WRITERS_FOLDER,
                self::resolve($container, SeriesTwins::class),
                self::resolve($container, WatchPutBackService::class),
            )),
        ];
    }
}
