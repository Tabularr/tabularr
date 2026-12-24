<?php

declare(strict_types=1);

namespace App\Kernel\Definitions;

use App\Connections\Registry\ConnectionPort;
use App\MediaManager\FileRecords\MediaManagerFileRecordPorts;
use App\MediaManager\FileRecords\MediaManagerFileRecords;
use App\MediaManager\MediaManagerArtworkSource;
use App\MediaManager\MediaManagerArtworkSources;
use App\MediaManager\MediaManagerChangeSink;
use App\MediaManager\MediaManagerChangeSinks;
use App\MediaManager\MediaManagerDeepLink;
use App\MediaManager\MediaManagerDeepLinks;
use App\MediaManager\MediaManagerFileLanguageEditor;
use App\MediaManager\MediaManagerFileLanguageEditors;
use App\MediaManager\MediaManagerFilenameLayoutSource;
use App\MediaManager\MediaManagerFilenameLayoutSources;
use App\MediaManager\MediaManagerFileReader;
use App\MediaManager\MediaManagerFileReaders;
use App\MediaManager\MediaManagerFileRenamer;
use App\MediaManager\MediaManagerFileRenamers;
use App\MediaManager\MediaManagerFolderRenamer;
use App\MediaManager\MediaManagerFolderRenamers;
use App\MediaManager\MediaManagerLibraryRescan;
use App\MediaManager\MediaManagerLibraryRescans;
use App\MediaManager\MediaManagerPathContextChain;
use App\MediaManager\MediaManagerPathContexts;
use App\MediaManager\MediaManagerReleaseEditor;
use App\MediaManager\MediaManagerReleaseEditors;
use App\MediaManager\MediaManagerReleaseProfileEditor;
use App\MediaManager\MediaManagerReleaseProfileEditors;
use App\MediaManager\MediaManagerScanSync;
use App\MediaManager\MediaManagerScanSyncs;
use App\MediaManager\MediaManagerSeasonFolderSource;
use App\MediaManager\MediaManagerSeasonFolderSources;
use App\MediaManager\MediaManagerSeriesTypeSource;
use App\MediaManager\MediaManagerSeriesTypeSources;
use App\MediaManager\MediaManagerTitleAdder;
use App\MediaManager\MediaManagerTitleAdders;
use App\MediaManager\MediaManagerTitleEditor;
use App\MediaManager\MediaManagerTitleEditors;
use App\MediaManager\MediaManagerTitleListing;
use App\MediaManager\MediaManagerTitleListings;
use App\MediaManager\MediaManagerTitleRemover;
use App\MediaManager\MediaManagerTitleRemovers;
use App\MediaManager\MediaManagerTitleRescan;
use App\MediaManager\MediaManagerTitleRescans;
use App\MediaManager\MediaManagerTitleTagger;
use App\MediaManager\MediaManagerTitleTaggers;
use App\MediaManager\MediaManagerTrashUnmonitor;
use App\MediaManager\MediaManagerTrashUnmonitors;
use App\MediaManager\MediaManagerVersionTagFormatPusher;
use App\MediaManager\MediaManagerVersionTagFormatPushers;
use App\MediaManager\MediaManagerWebhookReader;
use App\MediaManager\MediaManagerWebhookReaders;
use App\MediaManager\MediaManagerWebhookSetup;
use App\MediaManager\MediaManagerWebhookSetups;
use App\MediaManager\PlexmatchConsumer;
use App\MediaManager\PlexmatchConsumers;

use function DI\autowire;

use DI\Container;

use function DI\factory;
use function DI\get;

/**
 * The DI definitions for the App\MediaManager domain.
 *
 * Each port is answered by the services the connection modules list, collected through
 * {@see ConnectionsDefinitions::servicesImplementing()}.
 */
final class MediaManagerDefinitions
{
    /** @return array<string, mixed> */
    public static function definitions(): array
    {
        return [
            MediaManagerWebhookReaders::class => factory(
                static fn(Container $container): MediaManagerWebhookReaders => new MediaManagerWebhookReaders(
                    ConnectionsDefinitions::keyedByType(
                        ConnectionsDefinitions::servicesImplementing($container, MediaManagerWebhookReader::class),
                        static fn(MediaManagerWebhookReader $reader): array => $reader->types(),
                    ),
                ),
            ),
            MediaManagerWebhookSetups::class => factory(
                static fn(Container $container): MediaManagerWebhookSetups => new MediaManagerWebhookSetups(
                    ConnectionsDefinitions::keyedByType(
                        ConnectionsDefinitions::servicesImplementing($container, MediaManagerWebhookSetup::class),
                        static fn(MediaManagerWebhookSetup $setup): array => $setup->types(),
                    ),
                ),
            ),
            MediaManagerDeepLinks::class => factory(
                static fn(Container $container): MediaManagerDeepLinks => new MediaManagerDeepLinks(
                    ConnectionsDefinitions::keyedByType(
                        ConnectionsDefinitions::servicesImplementing($container, MediaManagerDeepLink::class),
                        static fn(MediaManagerDeepLink $links): array => $links->types(),
                    ),
                ),
            ),
            MediaManagerArtworkSources::class => factory(
                static fn(Container $container): MediaManagerArtworkSources => new MediaManagerArtworkSources(
                    ConnectionsDefinitions::keyedByType(
                        ConnectionsDefinitions::servicesImplementing($container, MediaManagerArtworkSource::class),
                        static fn(MediaManagerArtworkSource $source): array => $source->types(),
                    ),
                ),
            ),
            MediaManagerChangeSink::class => factory(
                static fn(Container $container): MediaManagerChangeSink => new MediaManagerChangeSinks(
                    ...ConnectionsDefinitions::servicesImplementing($container, MediaManagerChangeSink::class),
                ),
            ),
            MediaManagerPathContexts::class => factory(
                static fn(Container $container): MediaManagerPathContexts => new MediaManagerPathContextChain(
                    ...ConnectionsDefinitions::servicesImplementing($container, MediaManagerPathContexts::class),
                ),
            ),
            MediaManagerScanSyncs::class => factory(
                static fn(Container $container): MediaManagerScanSyncs => new MediaManagerScanSyncs(
                    ConnectionsDefinitions::keyedByType(
                        ConnectionsDefinitions::servicesImplementing($container, MediaManagerScanSync::class),
                        static fn(MediaManagerScanSync $sync): array => $sync->types(),
                    ),
                ),
            ),
            MediaManagerTitleRescans::class => factory(
                static fn(Container $container): MediaManagerTitleRescans => new MediaManagerTitleRescans(
                    self::keyed($container, MediaManagerTitleRescan::class),
                ),
            ),
            \App\MediaManager\FileRecords\KeptFileRecords::class => autowire()
                ->constructorParameter('journal', get(\App\Tasks\User\Rename\RenamedFileRecordsOfRuns::class))
                ->constructorParameter('notifier', get(\App\MediaServer\Notify\MediaServerNotifier::class)),
            MediaManagerFileRecordPorts::class => factory(
                static fn(Container $container): MediaManagerFileRecordPorts => new MediaManagerFileRecordPorts(
                    self::keyed($container, MediaManagerFileRecords::class),
                ),
            ),
            MediaManagerTitleListings::class => factory(
                static fn(Container $container): MediaManagerTitleListings => new MediaManagerTitleListings(
                    self::keyed($container, MediaManagerTitleListing::class),
                ),
            ),
            MediaManagerFileRenamers::class => factory(
                static fn(Container $container): MediaManagerFileRenamers => new MediaManagerFileRenamers(
                    self::keyed($container, MediaManagerFileRenamer::class),
                ),
            ),
            MediaManagerFolderRenamers::class => factory(
                static fn(Container $container): MediaManagerFolderRenamers => new MediaManagerFolderRenamers(
                    self::keyed($container, MediaManagerFolderRenamer::class),
                ),
            ),
            \App\Nfo\OtherWriters\NfoOtherWriters::class => factory(
                static fn(Container $container): \App\Nfo\OtherWriters\NfoOtherWriters => new \App\Nfo\OtherWriters\NfoOtherWriters(
                    self::keyed($container, \App\Nfo\OtherWriters\NfoOtherWriter::class),
                ),
            ),
            PlexmatchConsumers::class => factory(
                static fn(Container $container): PlexmatchConsumers => new PlexmatchConsumers(
                    self::keyed($container, PlexmatchConsumer::class),
                ),
            ),
            MediaManagerTitleEditors::class => factory(
                static fn(Container $container): MediaManagerTitleEditors => new MediaManagerTitleEditors(
                    self::keyed($container, MediaManagerTitleEditor::class),
                ),
            ),
            MediaManagerTitleAdders::class => factory(
                static fn(Container $container): MediaManagerTitleAdders => new MediaManagerTitleAdders(
                    self::keyed($container, MediaManagerTitleAdder::class),
                ),
            ),
            MediaManagerTitleRemovers::class => factory(
                static fn(Container $container): MediaManagerTitleRemovers => new MediaManagerTitleRemovers(
                    self::keyed($container, MediaManagerTitleRemover::class),
                ),
            ),
            MediaManagerTrashUnmonitors::class => factory(
                static fn(Container $container): MediaManagerTrashUnmonitors => new MediaManagerTrashUnmonitors(
                    self::keyed($container, MediaManagerTrashUnmonitor::class),
                ),
            ),
            MediaManagerReleaseProfileEditors::class => factory(
                static fn(Container $container): MediaManagerReleaseProfileEditors => new MediaManagerReleaseProfileEditors(
                    self::keyed($container, MediaManagerReleaseProfileEditor::class),
                ),
            ),
            MediaManagerTitleTaggers::class => factory(
                static fn(Container $container): MediaManagerTitleTaggers => new MediaManagerTitleTaggers(
                    self::keyed($container, MediaManagerTitleTagger::class),
                ),
            ),
            MediaManagerFileLanguageEditors::class => factory(
                static fn(Container $container): MediaManagerFileLanguageEditors => new MediaManagerFileLanguageEditors(
                    self::keyed($container, MediaManagerFileLanguageEditor::class),
                ),
            ),
            MediaManagerFileReaders::class => factory(
                static fn(Container $container): MediaManagerFileReaders => new MediaManagerFileReaders(
                    self::keyed($container, MediaManagerFileReader::class),
                ),
            ),
            MediaManagerFilenameLayoutSources::class => factory(
                static fn(Container $container): MediaManagerFilenameLayoutSources => new MediaManagerFilenameLayoutSources(
                    self::keyed($container, MediaManagerFilenameLayoutSource::class),
                ),
            ),
            MediaManagerSeasonFolderSources::class => factory(
                static fn(Container $container): MediaManagerSeasonFolderSources => new MediaManagerSeasonFolderSources(
                    self::keyed($container, MediaManagerSeasonFolderSource::class),
                ),
            ),
            MediaManagerSeriesTypeSources::class => factory(
                static fn(Container $container): MediaManagerSeriesTypeSources => new MediaManagerSeriesTypeSources(
                    self::keyed($container, MediaManagerSeriesTypeSource::class),
                ),
            ),
            MediaManagerLibraryRescans::class => factory(
                static fn(Container $container): MediaManagerLibraryRescans => new MediaManagerLibraryRescans(
                    self::keyed($container, MediaManagerLibraryRescan::class),
                ),
            ),
            MediaManagerReleaseEditors::class => factory(
                static fn(Container $container): MediaManagerReleaseEditors => new MediaManagerReleaseEditors(
                    self::keyed($container, MediaManagerReleaseEditor::class),
                ),
            ),
            MediaManagerVersionTagFormatPushers::class => factory(
                static fn(Container $container): MediaManagerVersionTagFormatPushers => new MediaManagerVersionTagFormatPushers(
                    self::keyed($container, MediaManagerVersionTagFormatPusher::class),
                ),
            ),
        ];
    }

    /**
     * Every installed module's service for a keyed port, keyed by the types it serves.
     *
     * @template T of ConnectionPort
     * @param class-string<T> $port
     * @return array<string, T>
     */
    private static function keyed(Container $container, string $port): array
    {
        return ConnectionsDefinitions::keyedByType(
            ConnectionsDefinitions::servicesImplementing($container, $port),
            static fn(ConnectionPort $service): array => $service->types(),
        );
    }
}
