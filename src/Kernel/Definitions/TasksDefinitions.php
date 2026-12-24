<?php

declare(strict_types=1);

namespace App\Kernel\Definitions;

use App\Core\Files\EndedOutputTemps;
use App\Library\Cleanup\TaskFileHistoryPurge;
use App\Library\Release\MediaFileReleaseRepository;
use App\Library\Scanner\Parallel\JobCancelRequests;
use App\Tasks\Batch\Models\ProcessState;
use App\Tasks\Batch\Processors\BatchProcessorFactory;
use App\Tasks\Batch\Processors\OutputFileReconciler;
use App\Tasks\Batch\Progress\DiscoveredFilesRecorder;
use App\Tasks\Cli\BatchProgressBridge;
use App\Tasks\Cli\BatchTaskCliExecutor;
use App\Tasks\Cli\BatchTaskFinalizer;
use App\Tasks\Cli\CliTaskCatalog;
use App\Tasks\Cli\CliTaskRunner;
use App\Tasks\Cli\LibraryScanCliRunner;
use App\Tasks\Cli\SystemTaskCliExecutor;
use App\Tasks\Execution\BatchTaskAdapter;
use App\Tasks\Execution\FailedTaskAlertRuns;
use App\Tasks\Execution\FailedTaskHealthCheck;
use App\Tasks\Execution\History\TaskRunHistory;
use App\Tasks\Execution\Support\WorkerBatchProgressListenerFactory;
use App\Tasks\Execution\TaskCatalogRepository;
use App\Tasks\Execution\TaskClassScanner;
use App\Tasks\Execution\TaskHandler;
use App\Tasks\Execution\TaskJobLifecycle;
use App\Tasks\Execution\TaskPresetRepository;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Execution\TaskWorkerLauncher;
use App\Tasks\Execution\TaskWorkerRunner;
use App\Tasks\Jobs\TaskJobLifecycleRepository;
use App\Tasks\System\SyncTitleTagsSystemTask;
use App\Tasks\TrackEdit\TrackEditLaunchPlanner;
use App\Tasks\TrackEdit\TrackSnapshotService;

use function DI\autowire;

use DI\Container;

use function DI\factory;
use function DI\get;

/**
 * The DI definitions for the {@see \App\Tasks} domain, covering the task registry and
 * handler, the lifecycle, and the batch and CLI execution pipeline.
 *
 * It is composition-root data, and only {@see \App\Kernel\Bootstrap} references it. Most
 * entries autowire from their all-class constructors. The TaskInstantiator contract keeps an
 * explicit closure, because it is the sanctioned container-wrapper binding and autowiring
 * cannot choose it. See docs/CODING_STANDARDS.md "Dependency Injection".
 */
final class TasksDefinitions
{
    use ResolvesFromContainer;

    /** @return array<string, mixed> */
    public static function definitions(): array
    {
        return [
            // Its own poller rather than the shared one, so its questions about task folders
            // never stand in for the watcher's questions about the same roots. On Linux it also
            // asks each folder's server, because an SMB client answers the folder from its cache.
            \App\Tasks\Execution\TaskStallDuty::class => autowire()->constructorParameter(
                'poller',
                factory(static fn(\App\Core\Logging\LoggerInterface $logger): \App\Core\Files\PathAnswerPoller => \App\Core\Files\PathAnswerProbeFactory::stallPollerForThisMachine($logger)),
            ),
            \App\Tasks\Execution\TaskPacing::class => autowire()->constructorParameter('sleep', \DI\value(static function (float $seconds): void {
                while ($seconds > 0.0) {
                    usleep((int) (min(1.0, $seconds) * 1_000_000));
                    $seconds -= 1.0;
                }
            })),
            \App\Core\Process\CommandDeadline::class => get(\App\Tasks\Execution\TaskDeadline::class),
            // The worker stores its deadline as a reading of this clock and the backstop compares it.
            \App\Tasks\Execution\TaskDeadline::class => autowire()->constructorParameter('clock', get(\App\Core\Utils\AwakeClock::class)),
            \App\Tasks\Execution\RunWait::class => autowire(),
            // The connection monitor hears no other observer of a connection that answers.
            \App\Connections\Registry\ConnectionAnswerObserver::class => autowire(\App\Tasks\System\OwedRecentChangesReadLauncher::class),
            \App\Connections\Registry\ConnectionCheckObserver::class => get(\App\Tasks\Execution\AwaitedOutages::class),
            \App\Tasks\Execution\JobDeadlineDuty::class => autowire()
                ->constructorParameter('clock', get(\App\Core\Utils\AwakeClock::class))
                ->constructorParameter('tasks', self::deferred(\App\Tasks\Execution\TaskLifecycleService::class)),
            \App\Tasks\System\FinishMediaServerReadsDuty::class => autowire()
                ->constructorParameter('owedReads', self::deferred(\App\MediaServer\Sync\MediaServerOwedReads::class)),
            \App\Tasks\System\SavePostersDuty::class => autowire()
                ->constructorParameter('saver', self::deferred(\App\Library\Artwork\TitlePosterSaver::class)),
            \App\Tasks\System\FetchOtherOrdersCatchUpDuty::class => autowire()
                ->constructorParameter('fetch', self::deferred(\App\MetadataProvider\EpisodeOrders\EpisodeOrderFetch::class)),
            \App\Tasks\System\WatchPutBackDuty::class => autowire()
                ->constructorParameter('putBack', self::deferred(\App\MediaServer\WatchHistory\PutBack\WatchPutBackService::class)),
            \App\Tasks\System\MediaInfoDerivationDuty::class => autowire()
                ->constructorParameter('followUp', self::deferred(\App\MediaInfo\Services\MediaInfoReadFollowUp::class)),
            \App\Tasks\SubtitleChecks\SubtitleDownloadDuty::class => autowire()
                ->constructorParameter('notifier', self::deferred(\App\MediaProcessing\Subtitles\Checks\NewSubtitlesNotifier::class)),
            // The sanctioned container wrapper, on the NoServiceLocatorInjectionRule
            // allowlist. Autowiring cannot pick the implementation for the interface, so
            // this binding stays explicit.
            \App\Tasks\Execution\Contracts\TaskInstantiator::class => factory(function (Container $container) {
                return new \App\Tasks\Execution\ContainerTaskInstantiator($container);
            }),

            // BatchProcessor is never resolved from the container directly. It is built and
            // run through BatchProcessorFactory, which supplies the per-run
            // ProcessorInterface and BatchProgressListener.
            ProcessState::class                               => autowire(),
            // The scan lane's abort watch declares the cancel check it polls, and the job
            // repository answers it.
            JobCancelRequests::class                          => get(TaskJobLifecycleRepository::class),
            // A running library scan declares the queued watch-scan folders it takes over,
            // and the task queue hands them over.
            \App\Library\Scanner\QueuedWatchScans::class      => get(\App\Tasks\Jobs\QueuedWatchScanHandover::class),
            // Get Recent Changes from Managers and Servers declares the scan it queues for folders a connection changed,
            // and the task queue launches it.
            \App\Library\RecentChanges\ChangeScanQueue::class => get(\App\Tasks\Jobs\ChangeScanLauncher::class),
            // The library purge declares the per-file task history it deletes, and the task
            // history answers it.
            TaskFileHistoryPurge::class                       => get(TaskRunHistory::class),
            \App\MediaProcessing\Subtitles\Inventory\WaitingSubtitleFiles::class => get(\App\Tasks\Staging\StagedSubtitleFiles::class),
            \App\MediaProcessing\Subtitles\Inventory\WaitingVideoTracks::class => get(\App\Tasks\Staging\StagedVideoTracks::class),
            // The memory panel names the run each task worker holds, which the run rows answer.
            \App\Core\Diagnostics\TaskWorkerRuns::class       => get(\App\Tasks\Jobs\TaskWorkerRunNames::class),
            // Export Table View as CSV reads the media table's rows through a port the table answers.
            \App\Tasks\System\ViewExport\MediaViewRows::class => get(\App\Web\Services\MediaViewCsvRows::class),
            // PHP-DI never autowires an optional parameter, and without the catalog the
            // registry serves the built-in tasks alone.
            TaskRegistry::class                               => autowire()
                ->constructorParameter('scriptTasks', get(\App\Tasks\Scripts\ScriptTaskCatalog::class))
                ->constructorParameter('definitionCache', get(\App\Tasks\Execution\TaskDefinitionCache::class)),
            // A task worker and the background runner read the user tasks' definitions from the file
            // the processes that start runs write, so neither loads the class of a task it does not run.
            \App\Tasks\Execution\TaskDefinitionCache::class  => factory(static fn(\App\Config\Config $config): \App\Tasks\Execution\TaskDefinitionCache => new \App\Tasks\Execution\TaskDefinitionCache(
                \App\Config\AppDataRoot::runtimeDir(),
                $config->getAppDir(),
                TaskRegistry::userTaskDir(),
                \App\Tasks\Execution\TaskDefinitionCache::readsInThisProcess(),
            )),
            \App\Tasks\Execution\TaskCatalogTable::class     => autowire()
                ->constructorParameter('definitionCache', get(\App\Tasks\Execution\TaskDefinitionCache::class))
                ->constructorParameter('resultHandler', get(\App\Core\Utils\ResultHandler::class)),
            TaskCatalogRepository::class                      => autowire(),
            TaskPresetRepository::class                       => autowire(),
            \App\Tasks\Triggers\TriggerRepository::class        => autowire(),
            \App\Tasks\Triggers\TriggerReceiptRepository::class => autowire(),
            // The data root's tasks folder, and the runtime directory its lock file sits in.
            \App\Tasks\Scripts\ScriptTaskProbeRun::class => autowire()
                ->constructorParameter('folder', factory(static fn(): \App\Core\DataFolder\HandFilledFolder => new \App\Core\DataFolder\HandFilledFolder(\App\Config\AppDataRoot::tasksDir())))
                ->constructorParameter('runtimeDir', factory(static fn(): string => \App\Config\AppDataRoot::runtimeDir())),
            \App\Tasks\Scripts\ScriptTaskLoader::class => autowire()
                ->constructorParameter('folder', factory(static fn(): \App\Core\DataFolder\HandFilledFolder => new \App\Core\DataFolder\HandFilledFolder(\App\Config\AppDataRoot::tasksDir()))),
            \App\Tasks\Scripts\ScriptTaskWatchDuty::class => autowire()
                ->constructorParameter('folder', factory(static fn(): \App\Core\DataFolder\HandFilledFolder => new \App\Core\DataFolder\HandFilledFolder(\App\Config\AppDataRoot::tasksDir()))),
            FailedTaskAlertRuns::class                        => autowire(),
            FailedTaskHealthCheck::class                      => autowire(),
            // Whether anything is running right now, shared by the update apply task and by
            // App mode's quit endpoint, which answer it identically.
            \App\Tasks\Execution\RunningTaskInspector::class  => autowire(),
            TaskWorkerLauncher::class                         => autowire(),
            \App\Tasks\Execution\LaunchOptionSanitizer::class => autowire(),
            \App\Tasks\Execution\WorkerMemoryLimit::class     => autowire(),
            // PHP-DI never autowires an optional constructor parameter, so every nullable
            // collaborator TaskHandler can act on is wired here. Without that the feature it
            // powers is absent in production while a test constructing TaskHandler by hand
            // passes.
            \App\Tasks\Execution\QueuedJobGate::class         => autowire()
                ->constructorParameter('workPause', get(\App\Core\Background\WorkPause::class)),
            TaskHandler::class                                => autowire()
                ->constructorParameter('trackEditLaunchPlanner', get(TrackEditLaunchPlanner::class))
                ->constructorParameter('titleTagPolicyService', get(\App\Library\TitleTags\TitleTagPolicyService::class))
                ->constructorParameter('waitingFiles', get(\App\MediaProcessing\Subtitles\Inventory\WaitingSubtitleFiles::class))
                ->constructorParameter('waitingTracks', get(\App\MediaProcessing\Subtitles\Inventory\WaitingVideoTracks::class))
                ->constructorParameter('workPause', get(\App\Core\Background\WorkPause::class)),
            TrackEditLaunchPlanner::class                     => autowire(),
            TrackSnapshotService::class                       => autowire(),
            // The planner is optional for the same reason as TaskHandler's: Retry Deferred and Read
            // Detailed MediaInfo and Run Again plan an Edit Tracks entry made from a fast read again
            // with it, and without it they refuse every such retry. Without the found files, Run for
            // Real on the files a dry run found refuses too.
            \App\Tasks\Execution\TaskLifecycleService::class  => autowire()
                ->constructorParameter('trackEditLaunchPlanner', get(TrackEditLaunchPlanner::class))
                ->constructorParameter('endedOutputs', get(EndedOutputTemps::class))
                ->constructorParameter('foundFiles', get(\App\Tasks\Execution\DryRunFoundFiles::class))
                ->constructorParameter('planDraft', get(\App\Tasks\Jobs\PlanEntryDraft::class))
                ->constructorParameter('repeatedOptions', get(\App\Tasks\Execution\RepeatedRunOptions::class)),
            // Cancel and the reconciler remove the unfinished outputs of a worker that ended, which
            // the parameter is optional for only so that a test of something else may leave it out.
            TaskJobLifecycleRepository::class                 => autowire()
                ->constructorParameter('endedOutputs', get(EndedOutputTemps::class))
                ->constructorParameter('reportUnits', get(\App\Tasks\Execution\History\JobReportUnitRepository::class)),
            TaskClassScanner::class                           => autowire(),
            CliTaskCatalog::class                             => autowire(),
            BatchProcessorFactory::class                      => autowire()
                ->constructorParameter('reportUnits', get(\App\Tasks\Batch\Processors\ReportUnits::class))
                ->constructorParameter('runList', get(\App\Tasks\Batch\Processors\RunList::class))
                ->constructorParameter('titlePathResolver', get(\App\Library\Paths\TitlePathResolver::class)),
            \App\Tasks\Batch\Processors\RunList::class      => autowire(),
            \App\Tasks\Batch\Processors\BatchFileDiscoverer::class => autowire()
                ->constructorParameter('listingReader', get(\App\Library\Files\LibraryListingReader::class)),
            OutputFileReconciler::class => autowire()
                ->constructorParameter('mediaFileReleaseRepository', get(MediaFileReleaseRepository::class))
                ->constructorParameter('renumberedFiles', get(\App\Tasks\Batch\Processors\RenumberedFilesFollowUp::class))
                ->constructorParameter('returningFiles', get(\App\Library\Services\ReturningFiles::class))
                ->constructorParameter('fileRecords', get(\App\MediaManager\FileRecords\KeptFileRecords::class)),
            DiscoveredFilesRecorder::class                    => autowire(),
            BatchProgressBridge::class                        => autowire(),
            \App\Tasks\Batch\Progress\RunStopWrites::class   => autowire(),
            WorkerBatchProgressListenerFactory::class         => autowire(),
            BatchTaskFinalizer::class                         => autowire(),
            SystemTaskCliExecutor::class                      => autowire(),
            BatchTaskCliExecutor::class                       => autowire()
                ->constructorParameter('taskNeeds', get(\App\Tasks\Execution\TaskNeeds::class))
                ->constructorParameter('deadline', get(\App\Tasks\Execution\TaskDeadline::class))
                ->constructorParameter('jobs', get(\App\Tasks\Jobs\TaskJobLifecycleRepository::class)),
            CliTaskRunner::class                              => autowire(),
            LibraryScanCliRunner::class                       => autowire(),
            TaskWorkerRunner::class                           => autowire(),
            TaskJobLifecycle::class                           => autowire(),
            \App\Tasks\User\Rename\MovedTitleFolder::class    => autowire()
                ->constructorParameter('moveNotice', get(\App\Core\Files\MoveNotice::class))
                ->constructorParameter('owedMoves', get(\App\Library\Rename\OwedTitleFolderMoveRepository::class)),
            \App\Tasks\User\Manage\MoveFiles::class           => autowire()->constructorParameter('moveBack', get(\App\Tasks\User\Rename\MoveBackPlan::class)),
            \App\Tasks\Jobs\RunFolderHold::class               => autowire()->constructorParameter('notifier', get(\App\MediaServer\Notify\MediaServerNotifier::class)),
            BatchTaskAdapter::class                           => autowire()
                ->constructorParameter('titleTagTaskScope', get(\App\Library\TitleTags\TitleTagTaskScope::class))
                ->constructorParameter('libraryChangeBroadcaster', get(\App\MediaServer\Notify\LibraryChangeBroadcaster::class))
                ->constructorParameter('taskNeeds', get(\App\Tasks\Execution\TaskNeeds::class))
                ->constructorParameter('taskFileHistory', get(\App\Tasks\Execution\History\TaskFileHistoryRepository::class))
                ->constructorParameter('jobs', get(\App\Tasks\Jobs\TaskJobRepository::class))
                ->constructorParameter('deadline', get(\App\Tasks\Execution\TaskDeadline::class)),
            SyncTitleTagsSystemTask::class                => autowire(),
            // Ask Connections to Rescan asks no media manager the run watch holds back, and PHP-DI
            // skips the optional parameter the tests leave out.
            \App\Tasks\User\Manage\AskConnectionsToRescan::class => autowire()
                ->constructorParameter('runWatch', get(\App\Connections\Registry\ConnectionRunWatch::class)),
            \App\Tasks\User\Manage\UpdateMediaManagerFileLanguages::class => autowire()
                ->constructorParameter('runWatch', get(\App\Connections\Registry\ConnectionRunWatch::class)),
            \App\Tasks\Facts\MediaManagerFiles::class => autowire()
                ->constructorParameter('runWatch', get(\App\Connections\Registry\ConnectionRunWatch::class)),
            // Install Update queues itself again behind a Mac app update that is underway.
            \App\Tasks\System\InstallUpdateSystemTask::class => autowire()
                ->constructorParameter('taskHandler', get(TaskHandler::class)),
            \App\Tasks\System\LibraryScanSystemTask::class => autowire()
                ->constructorParameter('runWatch', get(\App\Connections\Registry\ConnectionRunWatch::class))
                ->constructorParameter('stillWrittenScans', get(\App\Tasks\System\StillWrittenScanLauncher::class)),
            // The port the scan and the media server Sync task start a connection's tag sync through.
            \App\Library\TitleTags\Sync\TagSyncTrigger::class => get(\App\Tasks\System\TitleTagSyncLauncher::class),
            // The port a scan asks Sonarr or Radarr to rescan a title with a file it did not list through.
            \App\MediaManager\MediaManagerRescanRequest::class => get(\App\Tasks\System\MediaManagerRescanLauncher::class),
            // The same optional-parameter rule as TaskHandler above. Without this binding
            // the post-sync inbound tag-mapping reconcile never runs.
            \App\Tasks\System\MediaServerSyncSystemTask::class => autowire()
                ->constructorParameter('titleTagIntegrationSync', get(\App\Library\TitleTags\TitleTagInboundSync::class)),
            \App\Tasks\Execution\ExecutableTaskFactory::class => autowire(),
        ];
    }
}
