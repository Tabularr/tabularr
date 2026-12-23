<?php

declare(strict_types=1);

namespace App\Kernel\Definitions;

use App\Config\AppDataRoot;
use App\Config\AppSettingsRepository;
use App\Config\Config;
use App\Connections\Registry\ConnectionRepository;
use App\Core\Cache\VersionedCache;
use App\Core\Database\DatabaseEpoch;
use App\Core\Database\MainDatabase;
use App\Core\Database\MainDatabasePermit;
use App\Core\Database\Migration\MigrationCoordinator;
use App\Core\Database\Migration\MigrationLock;
use App\Core\Database\Migration\MigrationRunnerLauncher;
use App\Core\Database\Migration\MigrationRunnerStartClaim;
use App\Core\Database\Migration\MigrationState;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Files\MacMountListing;
use App\Core\Files\MountTable;
use App\Core\Files\WritePolicy;
use App\Core\Logging\Logger;
use App\Core\Utils\ResultHandler;
use App\Library\Access\LibraryPathGuard;
use App\Library\Access\LibraryRootWriteVerifier;
use App\Library\Access\LibraryWriteAccess;
use App\Library\Cleanup\LibraryPathDeletionCleaner;
use App\Library\Cleanup\RegenerableFileDataCleaner;
use App\Library\Files\MediaFileLifecycleRepository;
use App\Library\FileUse\FileUseInspector;
use App\Library\FileUse\FileUseProbe;
use App\Library\FileUse\MediaCompletenessInspector;
use App\Library\FileUse\Probes\DotSiblingProbe;
use App\Library\FileUse\Probes\MtimeRecencyProbe;
use App\Library\FileUse\WriterHandoverRegistry;
use App\Library\Health\LibraryWritabilityHealthCheck;
use App\Library\Libraries\LibraryEditLock;
use App\Library\Libraries\LibraryRepository;
use App\Library\Libraries\Location\MediaLocationMoveJournal;
use App\Library\Release\MediaFileReleaseRepository;
use App\Library\Scanner\FollowedLinkRecord;
use App\Library\Scanner\RowUpdatePublisherFactory;
use App\Library\Scanner\ScanEnrichmentRunner;
use App\Library\Scanner\ScannedFilePipeline;
use App\Library\Scanner\ShareMountPoints;
use App\Library\Scanner\UnreadableFileRecord;
use App\Library\Scanner\UnreadableLibraryPathHealthCheck;
use App\Library\Scanner\UnreadableScanPathRepository;
use App\Library\Services\LibrariesAndConnectionsSave;
use App\Library\Services\LiveFileRegistrar;
use App\Library\TitleTags\ChangedTitleTagQueue;
use App\Library\TitleTags\Remote\RemoteTagGateway;
use App\Library\TitleTags\Remote\RemoteTagGatewayRegistry;
use App\Library\TitleTags\Sync\RuleTagSendService;
use App\Library\TitleTags\Sync\TagLinkService;
use App\Library\TitleTags\Sync\TagNameResolver;
use App\Library\TitleTags\Sync\TagReviewService;
use App\Library\TitleTags\Sync\TagSkipRepository;
use App\Library\TitleTags\Sync\TagSyncCreatedTagRepository;
use App\Library\TitleTags\Sync\TagSyncEngine;
use App\Library\TitleTags\Sync\TagSyncPlanner;
use App\Library\TitleTags\Sync\TagSyncReapplyService;
use App\Library\TitleTags\Sync\TagSyncRepository;
use App\Library\TitleTags\Sync\TagSyncScheduleStore;
use App\Library\TitleTags\Sync\TagSyncSettingsRepository;
use App\Library\TitleTags\Sync\TagSyncSettingsService;
use App\Library\TitleTags\Sync\TagSyncTrigger;
use App\Library\TitleTags\TitleAppTagEditService;
use App\Library\TitleTags\TitleTagAssignmentRepository;
use App\Library\TitleTags\TitleTagConfigurationTransfer;
use App\Library\TitleTags\TitleTagDeleteService;
use App\Library\TitleTags\TitleTagInboundSync;
use App\Library\TitleTags\TitleTagIntegrationService;
use App\Library\TitleTags\TitleTagPolicyService;
use App\Library\TitleTags\TitleTagRepository;
use App\Library\TitleTags\TitleTagRuleConditionValidator;
use App\Library\TitleTags\TitleTagRuleRepository;
use App\Library\TitleTags\TitleTagRuleService;
use App\Library\TitleTags\TitleTagService;
use App\Library\TitleTags\TitleTagTaskScope;
use App\Library\Watch\InotifyToolsHealthCheck;
use App\Scheduling\TitleTagSyncSchedules;

use function DI\autowire;

use DI\Container;

use function DI\factory;
use function DI\get;

/**
 * The DI definitions for the {@see \App\Library} domain.
 *
 * It is composition-root data, and only {@see \App\Kernel\Bootstrap} references it. Most
 * entries are plain {@see autowire()} whose all-class constructors resolve by type, and each
 * is registered so the container smoke test covers it. See
 * docs/CODING_STANDARDS.md "Dependency Injection".
 */
final class LibraryDefinitions
{
    use ResolvesFromContainer;

    /** @return array<string, mixed> */
    public static function definitions(): array
    {
        return [
            \App\Library\Cleanup\TrashLocations::class => autowire(),
            // A scan's closing line names each connection its lanes could not read: each lane
            // keeps a run watch of its own and writes it in its summary, and the scan's supervisor
            // takes it into the scan's watch. PHP-DI skips the optional watches, so they are named.
            \App\Library\Scanner\Parallel\EnrichmentLaneRunner::class => autowire()
                ->constructorParameter('runWatch', get(\App\Connections\Registry\ConnectionRunWatch::class)),
            \App\Library\Scanner\Parallel\LaneSupervisorFactory::class => autowire()
                ->constructorParameter('runWatch', get(\App\Connections\Registry\ConnectionRunWatch::class)),
            \App\Library\RecentChanges\RecentChangesSync::class => autowire()
                ->constructorParameter('runWatch', get(\App\Connections\Registry\ConnectionRunWatch::class)),
            // The reach is optional for the tests that build these without one, and PHP-DI
            // skips an optional parameter, so it is named here.
            \App\Library\TitleTags\Sync\TagSyncRunner::class => autowire()
                ->constructorParameter('reach', get(\App\Connections\Registry\ConnectionReach::class)),
            \App\Library\TitleTags\State\TitleTagSender::class => autowire()
                ->constructorParameter('reach', get(\App\Connections\Registry\ConnectionReach::class)),
            // Every move into the trash is recorded before it, in the main database.
            \App\Library\Files\TrashMoveRecords::class => get(\App\Library\Files\OwedTrashRecords::class),
            \App\Library\Files\OwedTrashMovesOfFile::class => get(\App\Tasks\System\OwedTrashMovesOfFileRecorder::class),
            \App\Library\Files\TrashedWithMoves::class => get(\App\Tasks\System\OwedTrashMovesOfFileRecorder::class),
            // Registered rather than autowired, because three of its collaborators are
            // optional constructor parameters and PHP-DI's reflection autowiring skips every
            // optional parameter. Left to autowire, the app's one database connection comes
            // up with `$databaseEpoch = null` and `$sqliteRunnerFactory = null`, and
            // reopenIfReplaced() then returns false for every process, so a restore swaps
            // the file and nothing picks it up. On 2026-08-12 the restore logged success,
            // the file on disk was correct, and the app served the replaced database until
            // the service was restarted by hand, with no reopening line in any log. With a
            // null `$permit` it creates a database that is missing.
            //
            // The parameters stay optional for the 38 places that construct this class
            // directly, in repository tests and integration fixtures, so this binding is
            // what makes the container's instance the complete one.
            // Named here because PHP-DI skips an optional parameter, and the time is what makes
            // every runner of the app log a statement that was slow.
            SqliteRunnerFactory::class    => autowire()
                ->constructorParameter('slowStatementMs', \App\Config\SettingsRegistry::SQLITE_SLOW_STATEMENT_MS),
            MainDatabase::class           => autowire()
                ->constructorParameter('databaseEpoch', get(DatabaseEpoch::class))
                ->constructorParameter('sqliteRunnerFactory', get(SqliteRunnerFactory::class))
                ->constructorParameter('permit', get(MainDatabasePermit::class)),
            MediaFileReleaseRepository::class => autowire(),
            // The one implementation of the write policy, bound to the interface so that
            // FileTransfer and the task engine depend on the rule in App\Core\Files rather
            // than on App\Library. See docs/LIBRARY_ACCESS.md "The three layers".
            WritePolicy::class => get(LibraryWriteAccess::class),
            \App\Library\Restore\RestoreCompletionQueue::class => get(\App\Tasks\System\FinishRestoresLauncher::class),
            // Staged Files belong to the task engine, which answers for a file a restore would set aside.
            \App\Library\Restore\WaitingOutputs::class => get(\App\Tasks\Staging\WaitingOutputCheck::class),
            LibraryWriteAccess::class => autowire(),
            \App\Library\Rename\TemplateContextSource::class => get(\App\Library\Rename\TemplateContextLoader::class),
            \App\Library\Rename\TemplateContextLoader::class => autowire()
                ->constructorParameter(
                    'templateFieldValueSource',
                    get(\App\Library\Rename\TemplateFieldValueSource::class),
                ),
            MediaFileLifecycleRepository::class => autowire()
                ->constructorParameter('mediaFileReleaseRepository', get(MediaFileReleaseRepository::class))
                ->constructorParameter('lines', get(\App\Library\Identity\MediaIdentityRepository::class)),
            \App\Library\Restore\FileRestoreService::class => autowire()
                ->constructorParameter('subtitleChecks', get(\App\MediaProcessing\Subtitles\Checks\SubtitleChecks::class))
                ->constructorParameter('embeddedTrackChecks', get(\App\MediaProcessing\Subtitles\Checks\EmbeddedTrackChecks::class))
                ->constructorParameter('mediaInfo', get(\App\MediaInfo\Database\MediaInfoRepository::class)),
            LiveFileRegistrar::class => autowire()
                ->constructorParameter('mediaFileReleaseRepository', get(MediaFileReleaseRepository::class))
                ->constructorParameter('looseSideFileTitles', get(\App\Library\Identity\LooseSideFileTitles::class))
                ->constructorParameter('leftTitles', get(\App\Library\Identity\LeftTitleRepository::class))
                ->constructorParameter('movedTitleClaims', get(\App\Library\Identity\MovedTitleClaims::class))
                ->constructorParameter('fileChanges', get(\App\Library\Scanner\FileChangeClassifier::class))
                ->constructorParameter('mediaInfo', get(\App\MediaInfo\Database\MediaInfoRepository::class)),
            // Optional constructor parameters, which reflection autowiring skips.
            \App\Library\Scanner\ScanTitlePathCache::class => autowire()
                ->constructorParameter('looseSideFileTitles', get(\App\Library\Identity\LooseSideFileTitles::class)),
            \App\Library\Scanner\LibraryScanner::class => autowire()
                ->constructorParameter('nfoReadPass', get(\App\Nfo\Scan\NfoReadPass::class))
                ->constructorParameter('nfoForcedRead', get(\App\Nfo\Scan\NfoForcedRead::class))
                ->constructorParameter('titleKindFill', get(\App\Library\Identity\TitleKindFill::class))
                ->constructorParameter('owedTitleReads', get(\App\Library\Scanner\ScanOwedTitleReads::class))
                ->constructorParameter('emptiedTitleHandover', get(\App\Library\Identity\EmptiedTitleHandover::class))
                ->constructorParameter('mediaFiles', get(\App\Library\Files\MediaFileRepository::class)),
            \App\Library\Scanner\ScanProgressReporterFactory::class => autowire()
                ->constructorParameter('libraryRegistry', get(\App\Config\Registry\LibraryRegistry::class))
                ->constructorParameter('nfoWalks', get(\App\Nfo\Scan\NfoWalkFactory::class)),
            \App\Library\Scanner\ScanChangeAbsorber::class => autowire()
                ->constructorParameter('nfoReadPass', get(\App\Nfo\Scan\NfoReadPass::class))
                ->constructorParameter('emptiedTitleHandover', get(\App\Library\Identity\EmptiedTitleHandover::class)),
            \App\Library\Identity\MediaIdentityRepository::class => autowire()
                ->constructorParameter('goneFromTheDisk', get(\App\Library\Identity\PathsGoneFromTheDisk::class)),
            ScannedFilePipeline::class => autowire()
                ->constructorParameter('goneFromTheDisk', get(\App\Library\Identity\PathsGoneFromTheDisk::class))
                ->constructorParameter('mediaFileReleaseRepository', get(MediaFileReleaseRepository::class))
                ->constructorParameter('nfoWalkFactory', get(\App\Nfo\Scan\NfoWalkFactory::class))
                ->constructorParameter('firstScans', get(\App\Library\Libraries\LibraryFirstScans::class))
                ->constructorParameter('subtitleChecks', get(\App\MediaProcessing\Subtitles\Checks\SubtitleChecks::class))
                ->constructorParameter('embeddedTrackChecks', get(\App\MediaProcessing\Subtitles\Checks\EmbeddedTrackChecks::class))
                ->constructorParameter('owedHandovers', get(\App\Library\Identity\OwedHandoverRepository::class))
                ->constructorParameter('leftTitles', get(\App\Library\Identity\LeftTitleRepository::class))
                ->constructorParameter('fileNameIndexPause', get(\App\Library\Scanner\FileNameIndexPause::class))
                ->constructorParameter('renumberedAnswers', get(\App\MetadataProvider\EpisodeMap\RenumberedFileAnswers::class))
                ->constructorParameter('stillWritten', get(\App\Library\FileUse\FileStillWritten::class))
                ->constructorParameter('returnedTitle', get(\App\Library\Identity\ReturnedTitle::class))
                ->constructorParameter('unfinishedTrades', get(\App\Library\Rename\UnfinishedTradeFiles::class))
                ->constructorParameter('runHeldFolders', get(\App\Library\Scanner\RunHeldFolders::class))
                ->constructorParameter('rootGuard', get(\App\Core\Files\UnreachableRootGuard::class)),
            \App\Library\Scanner\FileChangeClassifier::class => autowire()
                ->constructorParameter('unfinishedTrades', get(\App\Library\Rename\UnfinishedTradeFiles::class))
                ->constructorParameter('runHeldFolders', get(\App\Library\Scanner\RunHeldFolders::class)),
            // The runs write the folders they hold, and a library scan only reads and marks them.
            \App\Library\Scanner\RunHeldFolders::class => get(\App\Tasks\Jobs\JobHeldFolderRepository::class),
            \App\Library\Services\ReturningFiles::class => autowire()
                ->constructorParameter('subtitleChecks', get(\App\MediaProcessing\Subtitles\Checks\SubtitleChecks::class)),
            // The walk writes the library path it is in where the background runner reads it.
            \App\Library\Scanner\ScanWalkRecord::class => static fn(): \App\Library\Scanner\ScanWalkRecord => new \App\Library\Scanner\ScanWalkRecord(
                AppDataRoot::runtimeDir() . '/' . \App\Library\Scanner\ScanWalkRecord::DIRECTORY,
            ),
            // The walk asks a library path's server itself once a folder in it failed to open
            // after a long pause, because a Linux SMB client answers the stat and the open of a
            // silent share's root from its cache. See PathAnswerChild::POSIX_SERVER_SCRIPT, and
            // PathAnswerChild::MACOS_SERVER_SCRIPT for a Mac.
            \App\Library\Scanner\WalkSilenceCheck::class => factory(
                static fn(\App\Core\Logging\LoggerInterface $logger): \App\Library\Scanner\WalkSilenceCheck => new \App\Library\Scanner\WalkSilenceCheck(
                    new \App\Core\Files\PathAnswerWait(\App\Core\Files\PathAnswerProbeFactory::serverProbeForThisMachine(), $logger),
                ),
            ),
            // The wait before the walk asks the same question of the roots that answered it.
            \App\Library\Scanner\LibraryRootWait::class => autowire()
                ->constructorParameter('serverCheck', get(\App\Library\Scanner\WalkSilenceCheck::class))
                ->constructorParameter('rootGuard', get(\App\Core\Files\UnreachableRootGuard::class))
                ->constructorParameter('refused', get(\App\Library\Scanner\RefusedShareScans::class)),
            \App\Library\Scanner\FileSearch::class => autowire()
                ->constructorParameter('walkRecord', get(\App\Library\Scanner\ScanWalkRecord::class))
                ->constructorParameter('clock', get(\App\Core\Utils\MonotonicClock::class))
                ->constructorParameter('silenceCheck', get(\App\Library\Scanner\WalkSilenceCheck::class)),
            // The resolver opens each library path before the walk, and names it there too.
            \App\Library\Scanner\ScanScopeResolver::class => autowire()
                ->constructorParameter('walkRecord', get(\App\Library\Scanner\ScanWalkRecord::class))
                ->constructorParameter('clock', get(\App\Core\Utils\MonotonicClock::class)),
            // A Mac has no /proc/self/mounts, so its mounts come from the `mount` listing.
            ShareMountPoints::class => autowire()
                ->constructorParameter('table', factory(
                    static fn(MacMountListing $listing): MountTable => new MountTable(listing: $listing(...)),
                )),
            RegenerableFileDataCleaner::class => autowire()
                ->constructorParameter('mediaFileReleaseRepository', get(MediaFileReleaseRepository::class)),
            // The migration's own state file, under the runtime dir alongside the other
            // process markers. It is bound here rather than autowired because its only
            // constructor argument is a path, and it has to be the same file every process
            // opens. Like ProcessBootLatch and PowerIntentFile, resolving it from the data
            // root means a worktree writes its own instead of gating the main checkout's
            // app.
            MigrationState::class            => function (): MigrationState {
                return MigrationState::atDefaultPath();
            },
            // The same reasoning as the state file, and the same directory. One lock file
            // per data root means every process that could migrate contends on the same one
            // and a worktree never blocks the main checkout.
            MigrationLock::class             => function (): MigrationLock {
                return MigrationLock::atDefaultPath();
            },
            // The same reasoning again. One record per data root means the processes and
            // threads of one install agree on when its runner was last started.
            MigrationRunnerStartClaim::class => function (): MigrationRunnerStartClaim {
                return MigrationRunnerStartClaim::atDefaultPath();
            },
            // Bound from the data root like the migration records, because every process that
            // moves the media location or starts opens the one record of a move.
            MediaLocationMoveJournal::class  => function (): MediaLocationMoveJournal {
                return MediaLocationMoveJournal::atDefaultPath();
            },
            // Bound from the data root, because the lock is one file that every worker thread
            // editing the libraries opens.
            LibraryEditLock::class           => function (): LibraryEditLock {
                return LibraryEditLock::atDefaultPath();
            },
            MigrationRunnerLauncher::class   => autowire(),
            MigrationCoordinator::class      => autowire(),
            RowUpdatePublisherFactory::class => autowire(),
            // An explicit closure, because it constructs a fresh ConfigNormalizer inline.
            LibrariesAndConnectionsSave::class => factory(function (Container $container) {
                return new LibrariesAndConnectionsSave(
                    self::resolve($container, Config::class),
                    self::resolve($container, AppSettingsRepository::class),
                    self::resolve($container, LibraryRepository::class),
                    self::resolve($container, ConnectionRepository::class),
                    self::resolve($container, LibraryPathDeletionCleaner::class),
                    self::resolve($container, ResultHandler::class),
                    self::resolve($container, Logger::class),
                    new \App\Config\Loading\ConfigNormalizer(),
                    self::resolve($container, \App\Connections\Registry\ConnectionRegistry::class),
                    self::resolve($container, \App\Config\Registry\LibraryRegistry::class),
                    self::resolve($container, VersionedCache::class),
                    self::resolve($container, \App\Core\Utils\MountMapResolver::class),
                    self::resolve($container, \App\Core\Background\BackgroundSupervisor::class),
                    self::resolve($container, \App\MediaServer\MediaServerIdentityRefresh::class),
                    self::resolve($container, \App\Core\Events\EventRecorder::class),
                    self::resolve($container, \App\Core\Files\DirectoryWriteProbe::class),
                    self::resolve($container, \App\Core\Files\UnreachableRootGuard::class),
                    self::resolve($container, WritePolicy::class),
                    self::resolve($container, \App\Library\Merge\ScanOwedMergeRepository::class),
                    self::resolve($container, \App\Library\Exclusions\AppFolderPlaces::class),
                    self::resolve($container, \App\Realtime\Mercure\MercurePublisher::class),
                    self::resolve($container, \App\Config\Writing\LibrariesAndConnectionsCopy::class),
                );
            }),
            \App\Library\Services\LibrariesAndConnectionsImport::class => factory(fn(Container $container) => new \App\Library\Services\LibrariesAndConnectionsImport(
                new \App\Config\Loading\ConfigNormalizer(),
                self::resolve($container, ConnectionRepository::class),
                self::resolve($container, \App\Connections\Registry\ConnectionRegistry::class),
                self::resolve($container, \App\Config\Registry\LibraryRegistry::class),
                self::resolve($container, LibraryRepository::class),
                self::resolve($container, LibrariesAndConnectionsSave::class),
                self::resolve($container, \App\Library\Files\MediaFileScopeRepository::class),
                self::resolve($container, \App\Library\Cleanup\BulkDeletionGuard::class),
                self::resolve($container, VersionedCache::class),
                self::resolve($container, ResultHandler::class),
                self::resolve($container, \App\Core\Logging\LoggerInterface::class),
            )),
            \App\Library\Services\LibrariesAndConnectionsStart::class => autowire(),
            \App\Library\Services\LibrariesKeptAside::class => autowire(),
            LibraryPathGuard::class => autowire(),
            \App\Library\Access\TaskTargetRefusalList::class => autowire(),
            \App\Library\Services\WorkFolderService::class   => autowire(),
            \App\Library\Libraries\LibraryFirstScans::class  => autowire(),
            // Listed in SystemHealthService's check array in CoreDefinitions. The
            // composition root owns which checks run, and the class belongs to the domain
            // that knows what inotify-tools is for.
            InotifyToolsHealthCheck::class   => autowire(),
            // The same split for the same reason. The composition root decides that this
            // check runs, and the scanner domain owns what an unreadable path means.
            UnreadableScanPathRepository::class      => autowire(),
            \App\Library\Scanner\ScanOwedTitleReadRepository::class => autowire(),
            \App\Library\Scanner\ScanOwedTitleReads::class => autowire(),
            UnreadableFileRecord::class              => autowire(),
            FollowedLinkRecord::class                => autowire(),
            UnreadableLibraryPathHealthCheck::class  => autowire(),
            // The write half of the same pair. The scan measures it where the app may be
            // slow, and the check reports what it recorded.
            LibraryRootWriteVerifier::class          => autowire(),
            LibraryWritabilityHealthCheck::class     => autowire(),
            // The import's and the restore's question, which writes nothing.
            \App\Library\Access\LibraryPathPresence::class => autowire(),
            // The configured roots that are not there, recorded by LibraryRootPresenceDuty.
            \App\Library\Health\MissingLibraryRootHealthCheck::class => autowire(),
            // Counts the live files no library path claims, which only a purge removes.
            \App\Library\Health\OutsideLibraryFilesHealthCheck::class => autowire(),
            \App\Library\Health\StoppedRenamesHealthCheck::class => autowire(),
            // Says that an upgrade left refreshes owed, which Settings → Libraries runs.
            \App\Library\Health\OwedRefreshHealthCheck::class => autowire(),
            // Migration steps declare owed refreshes, and so do the connection types, whose
            // declarations App\Core cannot read itself.
            \App\Core\Database\Migration\OwedRefreshCatalog::class => factory(
                static fn(): \App\Core\Database\Migration\OwedRefreshCatalog => new \App\Core\Database\Migration\OwedRefreshCatalog(
                    \App\Connections\Registry\ConnectionTypes::versionOwedRefreshes(),
                ),
            ),
            // The monitor reports each probe's version. A version a descriptor names owes a refresh,
            // a media manager that answers is asked whether it writes NFO files too, and a Jellyfin or
            // Emby how long it waits before it reads a folder a library scan names.
            \App\Connections\Registry\ServiceVersionObserver::class => factory(static fn(Container $container): \App\Connections\Registry\ServiceVersionObservers => new \App\Connections\Registry\ServiceVersionObservers([
                self::resolve($container, \App\Library\OwedRefreshes\ServiceVersionRefreshes::class),
                self::resolve($container, \App\Nfo\OtherWriters\NfoOtherWriterStatus::class),
                self::resolve($container, \App\Connections\Jellyfin\Services\JellyfinFamilyFolderReadWait::class),
            ])),
            \App\Library\OwedRefreshes\ServiceVersionRefreshes::class => autowire(),
            \App\Library\OwedRefreshes\ConnectionVersionRepository::class => autowire(),
            TitleTagRepository::class        => autowire(),
            TitleTagAssignmentRepository::class => autowire(),
            TitleTagRuleRepository::class    => autowire(),
            TitleTagRuleService::class       => autowire(),
            ChangedTitleTagQueue::class      => get(TitleTagRuleService::class),
            TitleTagService::class           => autowire(),
            TitleAppTagEditService::class    => autowire(),
            TitleTagDeleteService::class     => autowire(),
            TitleTagTaskScope::class         => autowire(),
            TitleTagPolicyService::class     => autowire(),
            TitleTagIntegrationService::class => autowire(),
            TitleTagInboundSync::class    => get(\App\Library\TitleTags\State\TitleTagReads::class),
            \App\Library\TitleTags\State\TitleTagReads::class => autowire(),
            \App\Library\TitleTags\State\TitleTagChanges::class => autowire(),
            \App\Library\TitleTags\State\TitleTagSends::class => autowire(),
            TitleTagConfigurationTransfer::class => autowire(),
            \App\Library\TitleTags\TitleTagStarterCopies::class => get(\App\Web\Services\StarterRuleCopyUpgrade::class),
            TitleTagRuleConditionValidator::class => autowire(),
            TagSyncSettingsRepository::class => autowire(),
            TagSyncSettingsService::class => autowire(),
            // The port the tag sync settings keep a connection's own schedule row through.
            TagSyncScheduleStore::class => get(TitleTagSyncSchedules::class),
            TagSyncRepository::class => autowire(),
            TagSyncCreatedTagRepository::class => autowire(),
            TagSyncReapplyService::class => autowire(),
            TagNameResolver::class => autowire(),
            TagSyncPlanner::class => autowire(),
            TagSyncEngine::class => autowire(),
            TagReviewService::class => autowire(),
            TagLinkService::class => autowire(),
            RuleTagSendService::class => autowire(),
            TagSkipRepository::class => autowire(),

            \App\Library\RecentChanges\ConnectionChangeFeeds::class => factory(
                static fn(Container $container): \App\Library\RecentChanges\ConnectionChangeFeeds => new \App\Library\RecentChanges\ConnectionChangeFeeds(ConnectionsDefinitions::keyedByType(
                    ConnectionsDefinitions::servicesImplementing($container, \App\Library\RecentChanges\ConnectionChangeFeed::class),
                    static fn(\App\Library\RecentChanges\ConnectionChangeFeed $feed): array => $feed->types(),
                )),
            ),

            RemoteTagGatewayRegistry::class => factory(
                static fn(Container $container): RemoteTagGatewayRegistry => new RemoteTagGatewayRegistry(ConnectionsDefinitions::keyedByType(
                    ConnectionsDefinitions::servicesImplementing($container, RemoteTagGateway::class),
                    static fn(RemoteTagGateway $gateway): array => $gateway->types(),
                )),
            ),

            // Registered rather than autowired for the reason MainDatabase is.
            // `$titleTagInboundSync` is an optional constructor parameter, and PHP-DI's
            // reflection autowiring skips those. Left to autowire, a scan would queue its
            // changed titles for the rules and reconcile no tag mapping, with every unit
            // test still green because they pass the collaborator by hand.
            ScanEnrichmentRunner::class => autowire()
                ->constructorParameter('titleTagInboundSync', get(TitleTagInboundSync::class))
                ->constructorParameter('tagSyncTrigger', get(TagSyncTrigger::class))
                ->constructorParameter('mediaServerOwedReads', get(\App\MediaServer\Sync\MediaServerOwedReads::class))
                ->constructorParameter('unlistedFileRescans', get(\App\MediaManager\UnlistedFileRescans::class))
                ->constructorParameter('metadataProviderPhases', get(\App\MetadataProvider\MetadataProviderScanPhases::class))
                ->constructorParameter('mediaTitleOwedMerges', get(\App\Library\Merge\MediaTitleOwedMerges::class))
                ->constructorParameter('scanPlannerStatistics', get(\App\Library\Scanner\ScanPlannerStatistics::class))
                ->constructorParameter('scanChangeAbsorber', get(\App\Library\Scanner\ScanChangeAbsorber::class))
                ->constructorParameter('mediaServerLibraryFills', get(\App\MediaServer\Sync\MediaServerLibraryFills::class))
                ->constructorParameter('mediaManagerLibraryFills', get(\App\MediaManager\MediaManagerLibraryFills::class))
                ->constructorParameter('mediaManagerScanCoverage', get(\App\MediaManager\MediaManagerScanCoverage::class))
                ->constructorParameter('mediaServerScanCoverage', get(\App\MediaServer\MediaServerScanCoverage::class))
                ->constructorParameter('embeddedTrackChecks', get(\App\MediaProcessing\Subtitles\Checks\EmbeddedTrackChecks::class))
                ->constructorParameter('scanChangeFeedStep', get(\App\Library\Scanner\ScanChangeFeedStep::class))
                ->constructorParameter('libraryRegistry', get(\App\Config\Registry\LibraryRegistry::class))
                ->constructorParameter('metadataProviderDueTitles', get(\App\MetadataProvider\MetadataProviderDueTitles::class))
                ->constructorParameter('mediaFileScopeRepository', get(\App\Library\Files\MediaFileScopeRepository::class))
                ->constructorParameter('posterSaves', get(\App\Library\Artwork\PosterSavesOwed::class)),
            // The posters a scan's final merge owes, which the background runner saves, are files of
            // the runtime folder, so every process of this Tabularr owes into the one the runner reads.
            // The artwork cache drops the posters nobody opened from the oldest title on.
            \App\ImageCache\ArtworkCacheStore::class => autowire()
                ->constructorParameter('titles', get(\App\Library\Artwork\TitleAgeRepository::class)),
            \App\Library\Artwork\PosterSavesOwed::class => static fn(): \App\Library\Artwork\PosterSavesOwed => \App\Library\Artwork\PosterSavesOwed::atDefaultPath(),

            // The map keeps the scores of a series' other orders, and places the files named by an air date first.
            \App\MetadataProvider\EpisodeMap\EpisodeMapBuilder::class => autowire()
                ->constructorParameter('orders', get(\App\MetadataProvider\EpisodeOrders\EpisodeOrderUpkeep::class))
                ->constructorParameter('dated', get(\App\MetadataProvider\EpisodeMap\AirDateFilePlacer::class)),

            // The merge owes a metadata provider fetch to a title whose ids it moved, judges the
            // media server items of the titles it merges, and keeps their episode map.
            // A second part that stacks onto a film kept loose names its title after the name
            // the parts share.
            \App\Library\Identity\FilmPartStacks::class => autowire()
                ->constructorParameter('stackedFilmName', get(\App\Library\Identity\StackedFilmName::class)),
            \App\Library\Merge\MetadataMergeService::class => autowire()
                ->constructorParameter('metadataProviderIdChanges', get(\App\MetadataProvider\MetadataProviderIdChanges::class))
                ->constructorParameter('titleParser', get(\App\Library\Scanner\TitleMetadataParser::class))
                ->constructorParameter('stackedFilmName', get(\App\Library\Identity\StackedFilmName::class))
                ->constructorParameter('serverItems', get(\App\MediaServer\Repositories\MediaServerAnotherWorkRepository::class))
                ->constructorParameter('episodeMap', get(\App\MetadataProvider\EpisodeMap\EpisodeMapBuilder::class))
                ->constructorParameter('episodeGuard', get(\App\Library\EpisodeGuard\EpisodeGuard::class))
                ->constructorParameter('nextEpisodes', get(\App\MetadataProvider\NextEpisode\NextEpisodeUpkeep::class))
                ->constructorParameter('choices', get(\App\Library\MetadataChoices\MetadataChoiceResolver::class))
                ->constructorParameter('nfoSource', get(\App\Nfo\Source\NfoSource::class))
                ->constructorParameter('nfoEchoes', get(\App\MediaServer\Repositories\MediaServerNfoEchoRepository::class))
                ->constructorParameter('nfoIdConflicts', get(\App\MetadataProvider\NfoIds\NfoIdConflictFlags::class))
                ->constructorParameter('nfoUnheldIds', get(\App\MetadataProvider\NfoIds\NfoUnheldIds::class))
                ->constructorParameter('nfoReleaseCopies', get(\App\MetadataProvider\NfoIds\NfoAlbumIdConflicts::class))
                ->constructorParameter('owedMerges', get(\App\Library\Merge\MediaTitleOwedMergeRepository::class)),

            // A title's NFO file gives it its people and its other names.
            \App\Library\Merge\MediaTitleOwedMerges::class => autowire()
                ->constructorParameter('nfoNames', get(\App\Nfo\Source\NfoTitlePeopleAndNames::class))
                ->constructorParameter('nfoArtists', get(\App\Nfo\Storage\NfoArtistJoin::class)),

            // NFO files are a source once a library path reads them.
            \App\Config\Registry\ProviderAvailability::class => autowire()
                ->constructorParameter('libraryRegistry', get(\App\Config\Registry\LibraryRegistry::class)),

            // A singleton, because the task worker seeds it once per job and the mtime
            // probe reads it live, so both hold the same instance.
            WriterHandoverRegistry::class => autowire(),

            // A singleton for the same reason. It carries the per-run probe budget, which
            // the worker resets per job and the mtime probe spends.
            MediaCompletenessInspector::class => autowire(),

            // The optional parameters keep focused probe tests small. PHP-DI skips optional
            // parameters, so production binds the live settings.
            MtimeRecencyProbe::class => autowire()
                ->constructorParameter('config', get(Config::class)),
            DotSiblingProbe::class   => autowire()
                ->constructorParameter('config', get(Config::class)),

            // Probe order is composition-root data rather than something the inspector
            // hard-codes. It is a cost ranking, and the first probe to report InUse
            // short-circuits the rest. Cheapest comes first: two stats that ride the
            // caller's warm stat cache, then the probes the connection modules list, each an
            // HTTP probe whose cost is amortized behind its own TTL.
            FileUseInspector::class => factory(
                static fn(Container $container): FileUseInspector => new FileUseInspector([
                    self::resolve($container, MtimeRecencyProbe::class),
                    self::resolve($container, DotSiblingProbe::class),
                    ...ConnectionsDefinitions::servicesImplementing($container, FileUseProbe::class),
                ]),
            ),
        ];
    }
}
