<?php

declare(strict_types=1);

namespace App\Kernel\Definitions;

use App\Backup\PreUpdateBackup;
use App\Config\AppDataRoot;
use App\Config\Automatic\AutomaticSettings;
use App\Config\Automatic\HostTimezone;
use App\Config\Cli\RunOptions;
use App\Config\Config;
use App\Config\Loading\ConfigSettingsHydrator;
use App\Connections\Registry\ConnectionAvailabilityHealthCheck;
use App\Connections\Registry\ConnectionHostLabels;
use App\Connections\Registry\ConnectionKeyHealthCheck;
use App\Connections\Registry\ConnectionMonitoringDuty;
use App\Core\Background\BackgroundDuties;
use App\Core\Background\BackgroundDuty;
use App\Core\Background\BackgroundLauncher;
use App\Core\Background\BackgroundRunner;
use App\Core\Background\BackgroundSupervisor;
use App\Core\Background\DeferredDuty;
use App\Core\Background\RunnerStartupWait;
use App\Core\Cache\VersionedCache;
use App\Core\Database\DatabaseEpoch;
use App\Core\Database\MainConnection;
use App\Core\Database\MainDatabase;
use App\Core\Database\Migration\MigrationCoordinator;
use App\Core\Database\Migration\SchemaMigrator;
use App\Core\Database\Migration\UpdateBackup;
use App\Core\Database\PageCacheCeiling;
use App\Core\Database\PendingSchemaMigration;
use App\Core\Database\ReplaceableDatabase;
use App\Core\Database\RuntimeDatabase;
use App\Core\Database\Schema\CacheSchema;
use App\Core\DataFolder\HandFilledFolder;
use App\Core\Diagnostics\AllocatorTrimmer;
use App\Core\Diagnostics\AppMemoryProbe;
use App\Core\Diagnostics\AppProcessTableCache;
use App\Core\Diagnostics\CommandOutputReader;
use App\Core\Diagnostics\HostResources;
use App\Core\Diagnostics\LibcMallocTrimmer;
use App\Core\Diagnostics\MacOsProcessTable;
use App\Core\Diagnostics\MemoryCompositionProbe;
use App\Core\Diagnostics\MemoryReclaimer;
use App\Core\Diagnostics\OpcacheStatusReader;
use App\Core\Diagnostics\OpcacheStatusSource;
use App\Core\Diagnostics\ProcessMemoryReader;
use App\Core\Diagnostics\ProcessSupervisionReader;
use App\Core\Diagnostics\RunnerReleaseRequest;
use App\Core\Diagnostics\SpawnedProcessTable;
use App\Core\Diagnostics\SqliteMemoryReleaser;
use App\Core\Diagnostics\SqlitePageCacheReporter;
use App\Core\Diagnostics\StartupBanner;
use App\Core\Diagnostics\WebTierActivityStamp;
use App\Core\Diagnostics\WindowsProcessTable;
use App\Core\Events\EventFlusher;
use App\Core\Events\EventRecorder;
use App\Core\Events\FlushedEventsAnnouncer;
use App\Core\Events\OutboxFlush;
use App\Core\Files\AwayShares;
use App\Core\Files\DeviceIdentity;
use App\Core\Files\DirectoryWriteAccess;
use App\Core\Files\DirectoryWriteProbe;
use App\Core\Files\DirectoryWriteProbeRepository;
use App\Core\Files\EndedOutputTemps;
use App\Core\Files\FilePermissions;
use App\Core\Files\FileTransfer;
use App\Core\Files\FolderAccessAdvice;
use App\Core\Files\FolderTimes;
use App\Core\Files\HeldFileProbe;
use App\Core\Files\HeldOutputTemps;
use App\Core\Files\InheritedPermissions;
use App\Core\Files\LongNamePolicy;
use App\Core\Files\MacMountListing;
use App\Core\Files\MountTable;
use App\Core\Files\MoveNotice;
use App\Core\Files\NamingFormatOfFile;
use App\Core\Files\NativeFilePermissions;
use App\Core\Files\NativeHeldFileProbe;
use App\Core\Files\OrphanedOutputTempSweeper;
use App\Core\Files\OutputTempPathProvider;
use App\Core\Files\OwnFileReaders;
use App\Core\Files\PathAnswerPoller;
use App\Core\Files\PathAnswerProbe;
use App\Core\Files\PathAnswerProbeFactory;
use App\Core\Files\RemoteRenameWait;
use App\Core\Files\SilentShares;
use App\Core\Files\TempFileRegistry;
use App\Core\Files\UnfinishedUploads;
use App\Core\Files\UnreachableRootGuard;
use App\Core\Health\AppDirectoryWritabilityHealthCheck;
use App\Core\Health\ContainerDataHealthCheck;
use App\Core\Health\DatabaseFilesystemHealthCheck;
use App\Core\Health\MemoryCeilingHealthCheck;
use App\Core\Health\SystemHealthService;
use App\Core\Health\TrashSizeHealthCheck;
use App\Core\Health\UnreachableRootHealthCheck;
use App\Core\Lifecycle\PowerIntentFile;
use App\Core\Logging\BootErrorHealthCheck;
use App\Core\Logging\Logger;
use App\Core\Logging\LoggerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Net\AddressRedactor;
use App\Core\Net\HostLabelSource;
use App\Core\Net\PortHolder;
use App\Core\Notices\NoticeRepository;
use App\Core\Platform\HostPlatform;
use App\Core\Process\CommandRunner;
use App\Core\Process\DesktopOpener;
use App\Core\Process\DesktopSpawner;
use App\Core\Process\DesktopTypeLookup;
use App\Core\Process\ManagedToolLocations;
use App\Core\Process\ProcessBootLatch;
use App\Core\Process\ProcessDesktopSpawner;
use App\Core\Process\ProcessLeaseRepository;
use App\Core\Process\SharedToolIdentityCheck;
use App\Core\Process\ToolIdentityCheck;
use App\Core\Process\VersionBannerCheck;
use App\Core\Process\XdgMimeTypeLookup;
use App\Core\Utils\AwakeClock;
use App\Core\Utils\ByteFormatter;
use App\Core\Utils\MonotonicClock;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\SystemMonotonicClock;
use App\Library\Access\LibraryRootPresenceDuty;
use App\Library\Access\RefusedLibraryRecheckDuty;
use App\Library\Artwork\CachedTitleArtwork;
use App\Library\Rename\SeriesNamingFormat;
use App\Library\Scanner\AwayStorage;
use App\Library\Scanner\UnreadableLibraryPathHealthCheck;
use App\Library\Watch\ChildProcessWatchScopeCounter;
use App\Library\Watch\InotifyToolsHealthCheck;
use App\Library\Watch\InProcessWatchScopeCounter;
use App\Library\Watch\WatchDuty;
use App\Library\Watch\WatchScopeCounter;
use App\Notifications\Apprise\AppriseTargetModule;
use App\Notifications\Discord\DiscordTargetModule;
use App\Notifications\NotificationDispatchDuty;
use App\Notifications\NotificationFlusher;
use App\Notifications\NotificationPayloads;
use App\Notifications\NotificationPosters;
use App\Notifications\NotificationSenderLock;
use App\Notifications\NotificationTargetFailingHealthCheck;
use App\Notifications\NotificationTargetTypes;
use App\Notifications\Ntfy\NtfyTargetModule;
use App\Notifications\Script\ScriptChangedHealthCheck;
use App\Notifications\Script\ScriptTargetModule;
use App\Notifications\Script\ScriptTargetSender;
use App\Notifications\Webhook\WebhookTargetModule;
use App\Realtime\Mercure\MercureFlushedEventsAnnouncer;
use App\Scheduling\RunnerMemoryReleaseDuty;
use App\Scheduling\SchedulingDuty;
use App\Streaming\TabularrFileReaders;
use App\Tasks\Execution\FailedTaskHealthCheck;
use App\Tasks\Jobs\TaskJobRepository;
use App\Tasks\Staging\StagedOutputRepository;
use App\Tasks\User\Manage\UnfinishedUploadRuns;
use App\Tools\Provisioning\ArchiveExtractor;
use App\Tools\Provisioning\CatalogManagedToolLocations;
use App\Tools\Provisioning\CurlToolDownloader;
use App\Tools\Provisioning\ExternalToolHealthCheck;
use App\Tools\Provisioning\HostArchiveExtractor;
use App\Tools\Provisioning\HostPackageManager;
use App\Tools\Provisioning\OutdatedToolHealthCheck;
use App\Tools\Provisioning\ToolDownloader;

use function DI\autowire;

use DI\Container;

use function DI\factory;
use function DI\get;

/**
 * The DI definitions for core infrastructure, in {@see \App\Core}.
 *
 * It is composition-root data, and only {@see \App\Kernel\Bootstrap} references it.
 * ResultHandler and LoggerFactory autowire from their constructors. Logger,
 * CacheSchema and RuntimeDatabase keep explicit closures: Logger memoizes a once-per-worker
 * instance built by LoggerFactory, which assembles its sinks and exception logs, and
 * RuntimeDatabase takes a filesystem-path scalar. See
 * docs/CODING_STANDARDS.md "Dependency Injection".
 *
 * The Logger static memo is safe, because {@see definitions()} builds a fresh closure on
 * every call and each container build gets its own memo. The returned array is never cached
 * on a static property.
 */
final class CoreDefinitions
{
    use ResolvesFromContainer;

    /**
     * Every notification target type, in the order the Notifications page lists them.
     *
     * @var list<class-string<\App\Notifications\NotificationTargetModule>>
     */
    public const array NOTIFICATION_TARGET_MODULES = [
        WebhookTargetModule::class,
        DiscordTargetModule::class,
        NtfyTargetModule::class,
        AppriseTargetModule::class,
        ScriptTargetModule::class,
    ];

    /** @return array<string, mixed> */
    public static function definitions(): array
    {
        return [
            // The per-run master options, bound to the instance Config already built rather
            // than autowired. RunOptions takes the parsed argv, which only the composition
            // root has, and the whole process shares one instance. A second one would start
            // every job from the engine baseline while the run boundary reset another
            // object.
            RunOptions::class    => fn(Container $container): RunOptions
                => self::resolve($container, Config::class)->runOptions(),
            Logger::class        => function (Container $container) {
                static $logger = null;
                if ($logger === null) {
                    $logger = self::resolve($container, LoggerFactory::class)->create();
                }
                return $logger;
            },
            // The one HTTP client tells the open run of a task how each request to a connection ended.
            // PHP-DI skips optional parameters, so the listener is named here.
            \App\Core\Http\HttpClient::class => autowire()
                ->constructorParameter('answers', get(\App\Connections\Registry\ConnectionRunAnswers::class)),
            LoggerFactory::class => autowire(),
            // Every log line and event names connections through this port, which reads
            // config.json and never the database, so the logger cannot call back into it.
            HostLabelSource::class => \DI\get(ConnectionHostLabels::class),
            // Bound by hand, because PHP-DI does not autowire the optional label source.
            AddressRedactor::class => fn(Container $container): AddressRedactor
                => new AddressRedactor(self::resolve($container, HostLabelSource::class)),
            // A consumer may type-hint the narrow message interface. It resolves to the one
            // memoized Logger, so a decorator can be added here later.
            LoggerInterface::class => \DI\get(Logger::class),
            // ToolLocator asks where an app-installed copy of a tool would be, and the
            // provisioning domain answers from the pinned catalog. It is bound here rather
            // than autowired because the port lives in Core and its implementation does not.
            // The constructor parameter is required rather than optional with a default,
            // because PHP-DI does not autowire an optional parameter and a default would
            // leave production probing nothing while every test that passed one explicitly
            // still passed.
            ManagedToolLocations::class => \DI\get(CatalogManagedToolLocations::class),
            // EventFlusher announces each flush through a port in Core, and the real-time
            // domain answers by publishing on the events topic. It is bound here for the
            // same reason as the tool locations above.
            FlushedEventsAnnouncer::class => \DI\get(MercureFlushedEventsAnnouncer::class),
            // EventFlusher writes the notification outbox through a port in Core, and the
            // notifications domain renders each payload through a port the v1 API answers. Both
            // are bound here for the same reason as the tool locations above.
            OutboxFlush::class => \DI\get(NotificationFlusher::class),
            NotificationPayloads::class => \DI\get(\App\Web\Api\V1\Notifications\V1NotificationPayloads::class),
            // The chat senders attach a title's poster through a port the library answers.
            NotificationPosters::class => \DI\get(CachedTitleArtwork::class),
            // The target types, validated when the container builds the catalog. Each
            // module's senders are resolved here, because autowiring cannot fill a map.
            NotificationTargetTypes::class => function (Container $container): NotificationTargetTypes {
                $services = [];
                foreach (self::NOTIFICATION_TARGET_MODULES as $module) {
                    foreach ($module::services() as $service) {
                        $services[$service] = self::resolve($container, $service);
                    }
                }

                return new NotificationTargetTypes(self::NOTIFICATION_TARGET_MODULES, $services);
            },
            // The lock file under the runtime directory, which takes a path scalar.
            NotificationSenderLock::class => static fn(): NotificationSenderLock => NotificationSenderLock::atDefaultPath(),
            // The Script type runs files from the data root's scripts folder, which takes a path.
            ScriptTargetSender::class => autowire()
                ->constructorParameter('folder', factory(static fn(): HandFilledFolder => new HandFilledFolder(AppDataRoot::scriptsDir()))),
            // The two halves of an install, bound to their real implementations so
            // ToolInstaller can autowire. They are interfaces so the installer's mechanics
            // can be tested against fixture archives and a fake transfer rather than against
            // 34 MB of a release page.
            ToolDownloader::class => \DI\get(CurlToolDownloader::class),
            // The host is read once per process, because os-release and the container markers
            // do not change while it runs.
            HostPackageManager::class => \DI\factory([HostPackageManager::class, 'forThisHost']),
            PortHolder::class => factory(static fn(): PortHolder => new PortHolder(PortHolder::tableForThisHost())),
            ArchiveExtractor::class => \DI\get(HostArchiveExtractor::class),
            CacheSchema::class   => function (Container $container) {
                return new CacheSchema(
                    self::resolve($container, Logger::class),
                );
            },
            // Memoized to one ATTACH owner per container. The directory is the library
            // database's directory, which a machine may override, rather than
            // Config::getDbDir(), so a worktree pointed at a library copy attaches the
            // sibling runtime.db beside it.
            RuntimeDatabase::class => function (Container $container) {
                static $runtimeDb = null;
                if ($runtimeDb === null) {
                    $runtimeDb = new RuntimeDatabase(
                        self::resolve($container, Logger::class),
                        dirname(self::resolve($container, MainDatabase::class)->getDatabasePath()),
                    );
                }
                return $runtimeDb;
            },
            ResultHandler::class => autowire(),
            // The clock every TTL and throttle in the app reads. It lives here rather than
            // beside its first consumer because it is a Core utility with a Core
            // implementation, and the file transfer engine's progress throttle needs it
            // without a dependency on the real-time domain.
            MonotonicClock::class => autowire(SystemMonotonicClock::class),
            // A tool that ran before the machine slept goes on after it, with the time it had left.
            CommandRunner::class => autowire()->constructorParameter('monotonicClock', get(AwakeClock::class)),
            // The physical file layer, in {@see \App\Core\Files}. FileTransfer is the one
            // owner of every media-file move, copy, trash and install. Both autowire, and
            // FileTransfer's two closure parameters are optional so PHP-DI leaves them
            // alone, which is what gives production the real fwrite and sleep.
            DeviceIdentity::class   => autowire(),
            // An optional parameter stays null under PHP-DI unless it is named, and without this one no
            // video that plays in Tabularr could be moved on Windows.
            FileTransfer::class     => autowire()->constructorParameter('readers', get(OwnFileReaders::class))->constructorParameter('moveNotice', get(MoveNotice::class)),
            OwnFileReaders::class   => autowire(TabularrFileReaders::class),
            MoveNotice::class       => get(\App\Tasks\Jobs\RunFolderHold::class),
            FolderTimes::class      => autowire(),
            // The `library.long_names` setting applied to a name a task writes.
            LongNamePolicy::class   => autowire(),
            // Only the library knows the series of a file, whose type decides its naming format.
            NamingFormatOfFile::class => get(SeriesNamingFormat::class),
            // The permissions what the app writes outside the data root takes from its
            // folder, and the advice naming a folder's owner and the commands that join its
            // group.
            FilePermissions::class      => autowire(NativeFilePermissions::class),
            InheritedPermissions::class => autowire(),
            FolderAccessAdvice::class   => static function (Container $container): FolderAccessAdvice {
                $permissions = self::resolve($container, FilePermissions::class);

                return new FolderAccessAdvice($permissions, FolderAccessAdvice::runsAsLinuxPackage($permissions));
            },
            RemoteRenameWait::class => autowire(),
            // Whether another program holds a file open without sharing reads, asked on Windows.
            HeldFileProbe::class    => autowire(NativeHeldFileProbe::class),
            // Where a processor's output is written while it is produced, and the ledger
            // that lets the sweeper tell an abandoned one from a live one, since the path
            // does not carry a PID.
            OutputTempPathProvider::class => autowire(),
            TempFileRegistry::class       => autowire(),
            OrphanedOutputTempSweeper::class => autowire(),
            EndedOutputTemps::class          => autowire(),
            // The temp files a staged output holds, which both sweepers leave alone. The
            // port lives in Core and the `staged_outputs` table in the task domain.
            HeldOutputTemps::class => \DI\get(StagedOutputRepository::class),
            // The uploads whose task has not ended, which the orphan sweeper keeps whatever their
            // age. The port lives in Core and the `jobs` table in the task domain.
            UnfinishedUploads::class => \DI\get(UnfinishedUploadRuns::class),
            // The bound on filesystem probes. Its marks are per instance, and every
            // consumer has to share one or a page that met a dead share pays another
            // timeout in the next class that probes, so this entry says the container's
            // single instance is the point rather than an accident. Each PHP thread and
            // process holds its own, and the silent-share records carry a share's mark
            // between them. A Mac has no /proc/self/mounts, so its mounts come from the
            // `mount` listing, and a share mounted inside a library is a root of its own.
            UnreachableRootGuard::class      => autowire()
                ->constructorParameter('mountTable', factory(
                    static fn(MacMountListing $listing): MountTable => new MountTable(listing: $listing(...)),
                ))
                ->constructorParameter('away', get(AwayShares::class))
                ->constructorParameter('shared', get(SilentShares::class)),
            // A Mac's mounts come from the `mount` listing, as the guard's above do.
            \App\Core\Files\NetworkShareLookup::class => autowire()
                ->constructorParameter('mountTable', factory(
                    static fn(MacMountListing $listing): MountTable => new MountTable(listing: $listing(...)),
                )),
            \App\Tasks\Execution\BackgroundTaskTurns::class => static fn(): \App\Tasks\Execution\BackgroundTaskTurns => new \App\Tasks\Execution\BackgroundTaskTurns(
                AppDataRoot::runtimeDir() . '/' . \App\Tasks\Execution\BackgroundTaskTurns::FILE_NAME,
            ),
            SilentShares::class => static fn(): SilentShares => new SilentShares(AppDataRoot::runtimeDir() . '/' . SilentShares::DIRECTORY),
            // The folders a scan refused while their share was marked, which the background
            // runner scans once the share answers, kept beside the marks they follow.
            \App\Library\Scanner\RefusedShareScans::class => static fn(): \App\Library\Scanner\RefusedShareScans => new \App\Library\Scanner\RefusedShareScans(
                AppDataRoot::runtimeDir() . '/' . \App\Library\Scanner\RefusedShareScans::DIRECTORY,
            ),
            // Where storage belongs and is not there, judged as a library scan judges it. The
            // port lives in Core, and the mount record and the libraries in the library domain.
            AwayShares::class => get(AwayStorage::class),
            // Whether the app can write where it intends to, proved by writing. The probe
            // is stateless and the repository keeps what it saw, because a health check and
            // a refusal run on the request path and may read a row but may not write a file
            // into a directory that might be a mount.
            DirectoryWriteProbe::class           => autowire(),
            // Asks about a library root without letting a silent share hold the caller,
            // with a child process where the platform can watch one.
            PathAnswerProbe::class => static fn(): PathAnswerProbe => PathAnswerProbeFactory::forThisMachine(),
            // The same question for a loop that asks again every pass. Its open questions are
            // per instance, so the container's single instance lets the watcher and the
            // refused-root recheck share them rather than each start a child for one root.
            PathAnswerPoller::class => fn(Container $container): PathAnswerPoller
                => PathAnswerProbeFactory::pollerForThisMachine(self::resolve($container, LoggerInterface::class)),
            DirectoryWriteProbeRepository::class => autowire(),
            // The read half, bound to the store, so the player, the backup task, trash and
            // the output temp path depend on the question rather than on a table.
            DirectoryWriteAccess::class          => get(DirectoryWriteProbeRepository::class),
            // The duties of the one always-on background process, by the name each gives itself, in
            // tick order. Scheduling comes first so a due schedule is never held behind a watch pass
            // that blocks on its inotify pipe. Notification dispatch follows it, so a due retry
            // starts its sender in the same pass, and the script task watch follows that. The
            // runner's own memory release looks last, so a duty that just took on a backlog keeps
            // the runner from counting as idle. Each duty is made at its first tick, and a new one
            // each time, because a duty whose services could not be made starts afresh. A service
            // that a duty needs only once it has something to do is deferred() in the duty's own
            // definition, so the runner never holds the code of work it does not do.
            BackgroundDuties::class => static function (Container $container): BackgroundDuties {
                $duties = [];
                foreach ([
                    'held-calls'                  => \App\Web\Api\HeldCalls\HeldCallsDuty::class,
                    // Before the scheduling duty, whose first pass starts what waits in the queue.
                    'startup-wait'                => \App\Tasks\Execution\StartupWaitDuty::class,
                    'scheduling'                  => SchedulingDuty::class,
                    'notification-dispatch'       => NotificationDispatchDuty::class,
                    'script-task-watch'           => \App\Tasks\Scripts\ScriptTaskWatchDuty::class,
                    'job-deadlines'               => \App\Tasks\Execution\JobDeadlineDuty::class,
                    'task-stalls'                 => \App\Tasks\Execution\TaskStallDuty::class,
                    'run-worker-pulse'            => \App\Tasks\Execution\RunWorkerPulseDuty::class,
                    'hls-output'                  => \App\Streaming\HlsOutputDuty::class,
                    'hls-idle'                    => \App\Streaming\HlsIdleSessionDuty::class,
                    'finish-media-server-reads'   => \App\Tasks\System\FinishMediaServerReadsDuty::class,
                    'scan-feed-follow-up'         => \App\Tasks\System\ScanFeedFollowUpDuty::class,
                    'owed-media-server-scans'     => \App\MediaServer\Notify\OwedScanDuty::class,
                    'left-title-folders'          => \App\MediaServer\Notify\LeftFolderDuty::class,
                    'nfo-reads'                   => \App\MediaServer\NfoReads\NfoReadDuty::class,
                    'save-posters'                => \App\Tasks\System\SavePostersDuty::class,
                    'connection-data-clears'      => \App\Tasks\System\ConnectionDataClearDuty::class,
                    'fetch-other-orders-catch-up' => \App\Tasks\System\FetchOtherOrdersCatchUpDuty::class,
                    'compress-update-backups'     => \App\Tasks\System\CompressUpdateBackupsDuty::class,
                    'rebuild-episode-matches'     => \App\Tasks\System\RebuildEpisodeMatchesDuty::class,
                    'connection-use-owed'         => \App\Tasks\System\ConnectionUseOwedDuty::class,
                    'setup-trigger-urls'          => \App\Web\Setup\SetupTriggerUrlDuty::class,
                    'reorder-renames'             => \App\Web\Services\ReorderRenameDuty::class,
                    'subtitle-downloads'          => \App\Tasks\SubtitleChecks\SubtitleDownloadDuty::class,
                    'read-new-subtitles'          => \App\Tasks\SubtitleChecks\ReadNewSubtitlesDuty::class,
                    'read-speech-profiles'        => \App\Tasks\SubtitleChecks\ReadSpeechProfilesDuty::class,
                    'watch-history-put-back'      => \App\Tasks\System\WatchPutBackDuty::class,
                    'owed-trash-records'          => \App\Tasks\System\OwedTrashRecordDuty::class,
                    'stopped-renames'             => \App\Tasks\System\StoppedRenamesDuty::class,
                    'stopped-mkv-edits'           => \App\MediaProcessing\Pipeline\Services\StoppedMkvEditsDuty::class,
                    'episode-order-groups'        => \App\MetadataProvider\EpisodeOrders\EpisodeOrderGroupDuty::class,
                    'statistics-writer-backfill'  => \App\Tasks\System\StatisticsWriterBackfillDuty::class,
                    'mediainfo-derivation'        => \App\Tasks\System\MediaInfoDerivationDuty::class,
                    'connections'                 => ConnectionMonitoringDuty::class,
                    'plex-provider-host-lookup'   => \App\Web\PlexProvider\PlexProviderHostLookupDuty::class,
                    'this-machine-names'          => \App\Core\Net\ThisMachineNamesDuty::class,
                    'unfinished-downloads'        => \App\Tools\Provisioning\UnfinishedDownloadsDuty::class,
                    'library-write-recheck'       => RefusedLibraryRecheckDuty::class,
                    'refused-share-scans'         => \App\Tasks\System\RefusedShareScanDuty::class,
                    'held-folders'                => \App\Tasks\System\HeldFolderDuty::class,
                    'waiting-folder-ignore'       => \App\Tasks\System\WaitingFolderIgnoreDuty::class,
                    'library-root-presence'       => LibraryRootPresenceDuty::class,
                    'health-notifications'        => \App\Notifications\HealthNotificationDuty::class,
                    'watch'                       => WatchDuty::class,
                    'runner-memory-release'       => RunnerMemoryReleaseDuty::class,
                ] as $name => $class) {
                    $duties[] = new DeferredDuty($name, static fn(): BackgroundDuty => self::makeNew($container, $class), self::resolve($container, MonotonicClock::class));
                }

                return new BackgroundDuties($duties);
            },
            // The one always-on background process.
            BackgroundRunner::class => function (Container $container) {
                return new BackgroundRunner(
                    self::resolve($container, \App\Core\Utils\MonotonicClock::class),
                    self::resolve($container, ProcessLeaseRepository::class),
                    self::resolve($container, BackgroundLauncher::class),
                    self::resolve($container, ProcessSupervisionReader::class),
                    self::resolve($container, VersionedCache::class),
                    self::resolve($container, ReplaceableDatabase::class),
                    self::resolve($container, PendingSchemaMigration::class),
                    self::resolve($container, ResultHandler::class),
                    self::resolve($container, Logger::class),
                    self::resolve($container, BackgroundDuties::class)->all,
                    self::resolve($container, EventFlusher::class),
                    self::resolve($container, EventRecorder::class),
                    startupWait: self::resolve($container, RunnerStartupWait::class),
                    workPause: self::resolve($container, \App\Core\Background\WorkPause::class),
                );
            },
            // A file under the runtime dir keyed to the server's launch, which the runner and every
            // successor name alike, so a recycle keeps the first start and a restart begins again.
            RunnerStartupWait::class => factory(static fn(Container $container): RunnerStartupWait => new RunnerStartupWait(
                AppDataRoot::runtimeDir() . '/' . RunnerStartupWait::FILE_NAME,
                \App\Core\Process\ServerProcess::launchKey(),
                static fn(): int => time(),
                self::resolve($container, MonotonicClock::class),
            )),
            BackgroundLauncher::class   => autowire(),
            // The supervisor launches no runner from a data root that opens another root's shared copy.
            BackgroundSupervisor::class => autowire()
                ->constructorParameter('otherRootsCopy', get(\App\Core\Database\Migration\OtherRootsCopy::class))
                ->constructorParameter('workPause', get(\App\Core\Background\WorkPause::class)),
            \App\Core\Database\DatabaseCompaction::class => static fn(): \App\Core\Database\DatabaseCompaction => new \App\Core\Database\DatabaseCompaction(),
            \App\Core\Process\ProgramReplacement::class => static fn(): \App\Core\Process\ProgramReplacement => new \App\Core\Process\ProgramReplacement(),
            \App\Core\Background\WorkPause::class => autowire()
                ->constructorParameter('compaction', get(\App\Core\Database\DatabaseCompaction::class))
                ->constructorParameter('replacement', get(\App\Core\Process\ProgramReplacement::class)),
            SchedulingDuty::class       => autowire(),
            WatchDuty::class            => autowire(),
            // The watcher counts its scope from a `find` child where it can watch at all,
            // which is Linux, so a share that stops answering mid-walk holds the child.
            WatchScopeCounter::class    => static fn(): WatchScopeCounter => HostPlatform::current()->isPosix()
                ? new ChildProcessWatchScopeCounter()
                : new InProcessWatchScopeCounter(),
            RefusedLibraryRecheckDuty::class => autowire(),
            \App\Tasks\System\RefusedShareScanDuty::class => autowire(),
            \App\Tasks\System\HeldFolderDuty::class => autowire()
                ->constructorParameter('scans', self::deferred(\App\Tasks\System\HeldFolderScans::class)),
            \App\Tasks\System\WaitingFolderIgnoreDuty::class => autowire(),
            LibraryRootPresenceDuty::class   => autowire(),
            // App-wide memory reporting. ProcessMemoryReader's constructor parameters are its
            // /proc root and where a Mac's footprint comes from, which default to the real ones
            // so a unit test can point it at a fixture tree. WindowsProcessTable's optional platform is there for the
            // same reason. A host without /proc reads its processes from a command, `ps` on
            // macOS and CIM on Windows, and a Linux host never asks.
            ProcessMemoryReader::class => autowire(),
            WindowsProcessTable::class => autowire(),
            SpawnedProcessTable::class => static fn(CommandOutputReader $reader): SpawnedProcessTable => HostPlatform::current() === HostPlatform::MacOs
                ? new MacOsProcessTable($reader)
                : new WindowsProcessTable($reader),
            // Handing a file to this machine's desktop, for a browser tab on it. Its second
            // constructor parameter says whether it runs on Windows, defaulted to the host for
            // the reason WindowsProcessTable's platform is, so a unit test can ask for the other
            // platform's answer on this one. The first is the spawner, which carries no
            // default: the installation gets the one that starts the program, and a test
            // gets one that records, because there is no third answer worth having.
            DesktopSpawner::class      => autowire(ProcessDesktopSpawner::class),
            // The version banner a found program is asked for, remembered for every process in one
            // file of the runtime directory, so a newly started worker does not run all six banners
            // before its first page. See SharedToolIdentityCheck.
            ToolIdentityCheck::class   => static fn(MonotonicClock $clock, ResultHandler $resultHandler): ToolIdentityCheck => new SharedToolIdentityCheck(
                new VersionBannerCheck($clock),
                AppDataRoot::runtimeDir() . '/' . SharedToolIdentityCheck::FILE_NAME,
                $resultHandler,
            ),
            // The type lookup is optional in the constructor, so it is named here. An opener
            // without one refuses every file it would hand to xdg-open.
            DesktopTypeLookup::class   => autowire(XdgMimeTypeLookup::class),
            DesktopOpener::class       => autowire()->constructorParameter('types', get(DesktopTypeLookup::class)),
            // Shared with the port pre-flight, which builds its own because it runs before
            // a container exists. The class has no dependencies, so both copies are the same
            // object in everything but identity.
            CommandOutputReader::class => autowire(),
            AppMemoryProbe::class      => autowire(),
            // The probe's second memo tier, beside the other runtime-directory files and
            // wired the way DatabaseEpoch is. The path comes from AppDataRoot, the one
            // authority for it, rather than from a constructor default that would let a
            // second answer exist. AppProcessTableCache says why the window lives somewhere
            // with a longer life than the container.
            AppProcessTableCache::class => function (): AppProcessTableCache {
                return new AppProcessTableCache(
                    AppDataRoot::runtimeDir() . '/' . AppProcessTableCache::FILE_NAME,
                );
            },
            // The page-cache port is bound to the library connection in the composition
            // root, which keeps App\Core\Diagnostics free of a dependency on the main connection
            // while still naming the app's largest configurable allocation in the
            // breakdown.
            SqlitePageCacheReporter::class => \DI\get(MainDatabase::class),
            MainConnection::class          => \DI\get(MainDatabase::class),
            // The release port, on the same connection in the opposite direction. It is
            // bound here for the same reason, and separate from the reporter because
            // reporting is a free read on every widget poll while releasing throws the cache
            // away.
            SqliteMemoryReleaser::class    => \DI\get(MainDatabase::class),
            // The background runner lowers its own ceiling through this one, see
            // SettingsRegistry::BACKGROUND_RUNNER_CACHE_MB.
            PageCacheCeiling::class        => \DI\get(MainDatabase::class),
            // The third port on the same connection, which reports that the file may have
            // been swapped. It is bound here for the reason the two above are. Its callers
            // are the unit-of-work boundaries, the web kernel, the background runner and the
            // task worker, and none of them holds a whole database to honor a lifecycle
            // obligation. See ReplaceableDatabase.
            ReplaceableDatabase::class     => \DI\get(MainDatabase::class),
            // The restore's other lifecycle port. A backup taken by an older build lands an
            // older schema in front of an already-booted process, and SchemaMigrator runs at
            // boot. See PendingSchemaMigration.
            PendingSchemaMigration::class  => \DI\get(MigrationCoordinator::class),
            // The migrator backs the database up before an update's first step, through a port the
            // backups implement, because they sit a layer above the schema. The parameter is
            // optional so a test builds a migrator without backups, and autowiring passes an
            // optional parameter nothing, so it is named here.
            UpdateBackup::class            => \DI\get(PreUpdateBackup::class),
            SchemaMigrator::class          => \DI\autowire()->constructorParameter('updateBackup', \DI\get(UpdateBackup::class)),
            // Where every process learns that a restore replaced the database file. It sits
            // beside the power-intent file, and for the same reason it lives outside the
            // database: a process reading it out of its own orphaned copy would be told
            // forever that its copy is the current one.
            DatabaseEpoch::class           => function (): DatabaseEpoch {
                return new DatabaseEpoch(
                    AppDataRoot::runtimeDir() . '/' . DatabaseEpoch::FILE_NAME,
                );
            },
            // Whether this data root opens another data root's shared database copy, from the data
            // root and the database this process opens, which TABULARR_DB_PATH can name.
            \App\Core\Database\Migration\OtherRootsCopy::class => static fn(Container $container): \App\Core\Database\Migration\OtherRootsCopy => new \App\Core\Database\Migration\OtherRootsCopy(
                AppDataRoot::resolve(),
                MainDatabase::pathFor(self::resolve($container, Config::class)),
            ),
            OpcacheStatusSource::class     => autowire(OpcacheStatusReader::class),
            MemoryCompositionProbe::class  => autowire(),
            MemoryReclaimer::class         => autowire(),
            // glibc keeps SQLite's freed pages inside fragmented worker arenas, so a
            // release without a malloc_trim reports 0 B on a production server. It is a singleton
            // because the FFI cdef parses a header once per worker.
            AllocatorTrimmer::class        => autowire(LibcMallocTrimmer::class),
            // The startup banner. The formatter has no dependencies, and HostResources
            // takes only its /proc root, which is defaulted and overridden in tests. The
            // facts are assembled a layer up, in App\Web\Services\StartupBannerBuilder.
            StartupBanner::class           => autowire(),
            HostResources::class           => autowire(),
            ConfigSettingsHydrator::class  => autowire(),
            // Machine-derived "Automatic" settings.
            //
            // Both take only defaulted parameters, so autowire() gives the shared instance
            // every service uses. Config builds its own AutomaticSettings rather than
            // resolving one here, because the composition root constructs it before this
            // container exists. The duplication is two stateless probes, and the formulas
            // live in one class either way, so the settings page and the runtime agree about
            // what "Automatic" resolves to.
            HostTimezone::class            => autowire(),
            AutomaticSettings::class       => autowire(),
            RunnerReleaseRequest::class    => fn(): RunnerReleaseRequest
                => new RunnerReleaseRequest(AppDataRoot::runtimeDir() . '/' . RunnerReleaseRequest::FILE_NAME),
            // It asks the duties the runner ticks whether one has work in hand.
            RunnerMemoryReleaseDuty::class => fn(Container $container): RunnerMemoryReleaseDuty => new RunnerMemoryReleaseDuty(
                self::resolve($container, MonotonicClock::class),
                self::resolve($container, Config::class),
                self::resolve($container, TaskJobRepository::class),
                self::resolve($container, MemoryReclaimer::class),
                self::resolve($container, RunnerReleaseRequest::class),
                self::resolve($container, BackgroundDuties::class)->all,
                self::resolve($container, ByteFormatter::class),
                self::resolve($container, ResultHandler::class),
                self::resolve($container, Logger::class),
                self::resolve($container, ProcessMemoryReader::class),
                self::resolve($container, WebTierActivityStamp::class),
            ),
            // The web tier's shared activity reading. It sits under the runtime dir so a
            // worktree writes its own and the scheduler in that tree reads the same one.
            WebTierActivityStamp::class    => function (Container $container): WebTierActivityStamp {
                return new WebTierActivityStamp(
                    AppDataRoot::runtimeDir() . '/' . WebTierActivityStamp::FILE_NAME,
                    self::resolve($container, MonotonicClock::class),
                );
            },
            // This binding is the startup banner's latch, and the marker filename says so.
            // A second consumer of ProcessBootLatch is given its own marker rather than
            // sharing this one, or the first claimant silences the other. It sits under the
            // runtime dir alongside the scheduler's and watcher's state, which in legacy
            // mode resolves from the checkout, so a worktree never latches against main.
            ProcessBootLatch::class        => function (): ProcessBootLatch {
                return new ProcessBootLatch(AppDataRoot::runtimeDir() . '/' . AppDataRoot::BOOT_BANNER_PID);
            },
            // The idle release reads the web server's memory from the background runner, and the
            // banner's latch is what names the web server's process. On Windows the process table
            // comes from kernel32, which a test replaces with a list of its own.
            \App\Core\Diagnostics\WebServerMemory::class => autowire()
                ->constructorParameter('processTable', get(\App\Core\Diagnostics\Kernel32ProcessTable::class)),
            // The restart and shutdown intent file, under the same runtime dir as the
            // markers above, so a worktree writes its own and cannot ask the main checkout's
            // supervisor to restart. The supervisor is given this path, and resolves the
            // data root the way the app does. See docs/PROCESS_LIFECYCLE.md.
            PowerIntentFile::class        => function (): PowerIntentFile {
                return new PowerIntentFile(
                    AppDataRoot::runtimeDir() . '/' . PowerIntentFile::FILE_NAME,
                );
            },
            // The files the database startup check, its damage watch and a recovery choice
            // keep in the runtime directory, beside the other per-install markers.
            \App\Core\Database\DatabaseDamageMarker::class => function (): \App\Core\Database\DatabaseDamageMarker {
                return \App\Core\Database\DatabaseDamageMarker::in(AppDataRoot::runtimeDir());
            },
            \App\Core\Database\NewDatabaseConsent::class => function (): \App\Core\Database\NewDatabaseConsent {
                return \App\Core\Database\NewDatabaseConsent::in(AppDataRoot::runtimeDir());
            },
            \App\Core\Database\DatabaseOpenedRecord::class => function (): \App\Core\Database\DatabaseOpenedRecord {
                return \App\Core\Database\DatabaseOpenedRecord::in(AppDataRoot::runtimeDir());
            },
            \App\Core\Database\DatabaseRecoveryLock::class => function (): \App\Core\Database\DatabaseRecoveryLock {
                return \App\Core\Database\DatabaseRecoveryLock::in(AppDataRoot::runtimeDir());
            },
            // System health.
            //
            // The list of checks is composition-root data rather than something the service
            // discovers. Autowiring cannot fill a `list<HealthCheck>`, and a service that
            // scanned for its own implementations would leave what the badge reports as a
            // question answered by grepping. Spelled out here it is one readable list.
            //
            // Order does not matter, because SystemHealthService sorts by severity, so a new
            // check is appended rather than inserted.
            \App\Notifications\HealthNotificationDuty::class => autowire()
                ->constructorParameter('health', self::deferred(SystemHealthService::class)),
            SystemHealthService::class    => function (Container $container): SystemHealthService {
                return new SystemHealthService(
                    [
                        self::resolve($container, ExternalToolHealthCheck::class),
                        self::resolve($container, OutdatedToolHealthCheck::class),
                        self::resolve($container, BootErrorHealthCheck::class),
                        self::resolve($container, TrashSizeHealthCheck::class),
                        self::resolve($container, \App\Tasks\Staging\StagedSizeHealthCheck::class),
                        self::resolve($container, ConnectionKeyHealthCheck::class),
                        self::resolve($container, ConnectionAvailabilityHealthCheck::class),
                        self::resolve($container, FailedTaskHealthCheck::class),
                        self::resolve($container, \App\Tasks\Triggers\RefusedTriggerHealthCheck::class),
                        self::resolve($container, InotifyToolsHealthCheck::class),
                        self::resolve($container, \App\Library\Watch\WatchLimitHealthCheck::class),
                        self::resolve($container, MemoryCeilingHealthCheck::class),
                        self::resolve($container, DatabaseFilesystemHealthCheck::class),
                        self::resolve($container, ContainerDataHealthCheck::class),
                        self::resolve($container, AppDirectoryWritabilityHealthCheck::class),
                        self::resolve($container, UnreadableLibraryPathHealthCheck::class),
                        self::resolve($container, \App\Library\Health\LibraryWritabilityHealthCheck::class),
                        self::resolve($container, \App\Library\Health\MissingLibraryRootHealthCheck::class),
                        self::resolve($container, UnreachableRootHealthCheck::class),
                        self::resolve($container, \App\Library\Health\LibrariesKeptAsideHealthCheck::class),
                        self::resolve($container, \App\Library\Health\AppFolderInLibraryHealthCheck::class),
                        self::resolve($container, \App\Library\Health\RefusedScanHealthCheck::class),
                        self::resolve($container, \App\Library\Health\OutsideLibraryFilesHealthCheck::class),
                        self::resolve($container, \App\Library\Health\StoppedRenamesHealthCheck::class),
                        self::resolve($container, \App\MediaManager\Health\RenamedFileRecordsHealthCheck::class),
                        self::resolve($container, \App\Library\Health\OwedRefreshHealthCheck::class),
                        self::resolve($container, \App\Library\Health\TitleFoldersHoldTitlesHealthCheck::class),
                        self::resolve($container, \App\Library\Health\LibraryPathTitleDepthHealthCheck::class),
                        self::resolve($container, \App\Library\Health\SeriesFilesAtTitleDepthHealthCheck::class),
                        self::resolve($container, \App\MediaServer\Health\MediaServerNoMatchHealthCheck::class),
                        self::resolve($container, \App\MediaServer\Health\ProviderPrimaryHealthCheck::class),
                        self::resolve($container, \App\MediaManager\Health\UnplacedAlbumsHealthCheck::class),
                        self::resolve($container, \App\Nfo\OtherWriters\Health\NfoOtherWriterHealthCheck::class),
                        self::resolve($container, \App\MetadataProvider\Health\MetadataProviderPassHealthCheck::class),
                        self::resolve($container, \App\Web\Security\AuthenticationDisabledHealthCheck::class),
                        self::resolve($container, \App\Web\Security\RemoteAccessNeedsPasswordHealthCheck::class),
                        self::resolve($container, \App\Web\Setup\SetupWebhookPortHealthCheck::class),
                        self::resolve($container, \App\Web\Security\RelayedVisitorsHealthCheck::class),
                        self::resolve($container, \App\Web\Security\UntrustedProxyHealthCheck::class),
                        self::resolve($container, \App\Web\Security\PlainHttpVisitorsHealthCheck::class),
                        self::resolve($container, \App\Web\Security\LoopbackRelayHealthCheck::class),
                        self::resolve($container, \App\Web\Services\IconCatalogHealthCheck::class),
                        self::resolve($container, NotificationTargetFailingHealthCheck::class),
                        self::resolve($container, \App\Tasks\Scripts\ScriptTaskHealthCheck::class),
                        self::resolve($container, ScriptChangedHealthCheck::class),
                        self::resolve($container, \App\Core\Database\DatabaseDamageHealthCheck::class),
                        self::resolve($container, \App\Updates\UpdateFeedHealthCheck::class),
                        self::resolve($container, \App\Updates\UpdateAvailableHealthCheck::class),
                        self::resolve($container, \App\Backup\WaitingRestoreHealthCheck::class),
                    ],
                    self::resolve($container, NoticeRepository::class),
                    self::resolve($container, ResultHandler::class),
                );
            },
            // The counts every page shows, stored once for every process. A source is a class
            // whose counts the process that wrote their tables counts again before it finishes.
            \App\Core\Database\Changes\RunningWriters::class => get(\App\Tasks\Jobs\RunningTaskRuns::class),
            \App\Core\Database\Changes\SharedCountRefresher::class => function (Container $container): \App\Core\Database\Changes\SharedCountRefresher {
                return new \App\Core\Database\Changes\SharedCountRefresher(
                    self::resolve($container, \App\Core\Database\Changes\SharedCounts::class),
                    [
                        self::resolve($container, \App\Library\Health\SeriesFilesAtTitleDepthHealthCheck::class),
                        self::resolve($container, \App\MediaManager\Health\UnplacedAlbumsHealthCheck::class),
                        self::resolve($container, \App\Library\Files\LibraryFileCount::class),
                        self::resolve($container, \App\Web\Services\MatchesOverview::class),
                        self::resolve($container, \App\Web\Repositories\FileExtensionCountRepository::class),
                        self::resolve($container, \App\Web\PresetBrowser\LibraryPresetPreview::class),
                    ],
                    [
                        self::resolve($container, \App\Web\Repositories\DefaultFolderViewCount::class),
                        self::resolve($container, \App\Web\Query\KeptFolderViews::class),
                    ],
                    [
                        self::resolve($container, \App\Web\Query\KeptFolderViews::class),
                    ],
                );
            },
        ];
    }
}
