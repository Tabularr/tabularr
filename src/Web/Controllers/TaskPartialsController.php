<?php

declare(strict_types=1);

namespace App\Web\Controllers;

use App\Config\AppSettingsRepository;
use App\Config\SettingsRegistry;
use App\Core\Background\WorkPause;
use App\Core\Files\FileExtension;
use App\Core\Logging\LiveLogSink;
use App\Core\Logging\LogChannel;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogTailReader;
use App\Core\Models\LogLevel;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Models\ResultSubtype;
use App\Core\Process\ProcessPresence;
use App\Core\Progress\StageSnapshot;
use App\Core\Utils\Cast;
use App\Core\Utils\DbClock;
use App\Core\Utils\NameMark;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ProcessUtils;
use App\Core\Utils\ResultHandler;
use App\Library\Libraries\LibraryRepository;
use App\Library\References\ReferenceDirectory;
use App\Realtime\Mercure\MercureSettings;
use App\Realtime\Mercure\MercureTopics;
use App\Tasks\Batch\Processors\StoppedRunRecord;
use App\Tasks\Batch\Results\FileReport;
use App\Tasks\Batch\Results\ReportFormatNames;
use App\Tasks\Execution\DryRunFoundFiles;
use App\Tasks\Execution\FoundFilesOffer;
use App\Tasks\Execution\History\BlockedFileCounts;
use App\Tasks\Execution\History\JobReportUnitRepository;
use App\Tasks\Execution\History\JobSettingsRepository;
use App\Tasks\Execution\History\TaskFileHistoryRepository;
use App\Tasks\Execution\History\TaskMonitorTab;
use App\Tasks\Execution\Models\JobLifecycle;
use App\Tasks\Execution\Models\TaskDefinition;
use App\Tasks\Execution\Models\TaskPreset;
use App\Tasks\Execution\Models\TaskResultProfile;
use App\Tasks\Execution\Models\TaskResultSnapshot;
use App\Tasks\Execution\ScanRunSettings;
use App\Tasks\Execution\Support\BatchRunStages;
use App\Tasks\Execution\Support\TaskOptionApplier;
use App\Tasks\Execution\TaskPresetRepository;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Housekeeping\TaskResultRetention;
use App\Tasks\Jobs\RunningScanIntake;
use App\Tasks\Jobs\RunningScanIntakeReader;
use App\Tasks\Jobs\StartTimeWait;
use App\Tasks\Jobs\TaskHistorySummary;
use App\Tasks\Jobs\TaskJob;
use App\Tasks\Jobs\TaskJobRepository;
use App\Tasks\Jobs\TaskRunScope;
use App\Tasks\Jobs\WholeLibraryFolders;
use App\Tasks\Logging\TaskLogRepository;
use App\Tasks\Logging\TaskLogStitcher;
use App\Tasks\Results\TaskResultRepository;
use App\Tasks\Staging\StagedCopyVideos;
use App\Tasks\Staging\StagedOutputRepository;
use App\Tasks\TrackEdit\TrackPropertyReverter;
use App\Tasks\User\Convert\EditTracks;
use App\Tasks\User\Metadata\LockMetadataInPlex;
use App\Tasks\User\Rename\RenameMoveList;
use App\Tasks\User\Rename\RenameToEpisodeOrder;
use App\Tasks\User\Rename\SeriesRenameGroup;
use App\Web\Config\Icon;
use App\Web\Config\WebSettingsReader;
use App\Web\Http\ApiResponder;
use App\Web\Http\Request;
use App\Web\Http\Response;
use App\Web\Models\TaskFailureReasons;
use App\Web\Models\TaskJobActions;
use App\Web\Models\TaskMonitorMode;
use App\Web\Models\TaskRunLinks;
use App\Web\Presenters\ActiveNowCards;
use App\Web\Presenters\FinishedAfterStop;
use App\Web\Presenters\FoundFilesChoice;
use App\Web\Presenters\QueuedRunWaits;
use App\Web\Presenters\RenumberedNote;
use App\Web\Presenters\ScanSources;
use App\Web\Presenters\StagedCopyNames;
use App\Web\Presenters\TaskDashboardRowPresenter;
use App\Web\Presenters\TaskFileCard;
use App\Web\Presenters\TaskPresetMenuOption;
use App\Web\Repositories\RunInfoRecordNames;
use App\Web\Security\CsrfService;
use App\Web\Services\ExportedViewFiles;
use App\Web\Services\FileIconService;
use App\Web\Services\TaskHistoryFilterResolver;
use App\Web\Services\TaskJobActionResolver;
use App\Web\Services\TaskMonitorRowData;
use App\Web\Services\TaskTargetNotices;
use App\Web\Templating\ViewRenderer;

/**
 * HTMX partial / fragment renderers and JSON fragment feeds for the task dashboard,
 * scan activity sidebar, task picker, and the batch monitor / log modals.
 *
 * It is split out of {@see TasksController}, which keeps the task lifecycle and the CRUD
 * API surface, so each class owns one concern. Every method here is a GET fragment
 * renderer, so all of them are safe to exercise against the live database.
 */
class TaskPartialsController
{
    private const string PAGE_SIZE_SETTING_KEY = 'task_dashboard.page_size';

    public function __construct(
        private readonly TaskJobRepository         $taskJobRepository,
        private readonly TaskFileHistoryRepository $taskFileHistoryRepository,
        private readonly TaskPresetRepository      $taskPresetRepository,
        private readonly TaskRegistry              $taskRegistry,
        private readonly ResultHandler             $resultHandler,
        private readonly CsrfService               $csrfService,
        private readonly ViewRenderer              $viewRenderer,
        private readonly LoggerInterface            $logger,
        private readonly TaskLogRepository         $taskLogRepository,
        private readonly TaskLogStitcher           $taskLogStitcher,
        private readonly FileIconService           $fileIconService,
        private readonly AppSettingsRepository     $appSettingsRepository,
        private readonly WebSettingsReader $webSettings,
        private readonly MercureSettings           $mercureSettings,
        private readonly TaskJobActionResolver     $taskJobActionResolver,
        private readonly JobSettingsRepository     $jobSettingsRepository,
        private readonly TaskOptionApplier         $taskOptionApplier,
        private readonly StagedOutputRepository    $stagedOutputs,
        private readonly LogTailReader             $logTailReader,
        private readonly LibraryRepository         $libraryRepository,
        private readonly LiveLogSink               $liveLogSink,
        private readonly TaskHistoryFilterResolver $taskHistoryFilterResolver,
        private readonly ReferenceDirectory        $references,
        private readonly TaskResultRetention       $taskResultRetention,
        private readonly TrackPropertyReverter     $trackPropertyReverter,
        private readonly RunningScanIntakeReader   $runningScanIntake,
        private readonly ExportedViewFiles         $exportedViewFiles,
        private readonly TaskResultRepository      $taskResults,
        private readonly TaskTargetNotices         $targetNotices,
        private readonly WorkPause                 $workPause,
        private readonly ?JobReportUnitRepository  $reportUnits = null,
        private readonly ?DryRunFoundFiles         $dryRunFoundFiles = null,
        private readonly ?StagedCopyVideos         $stagedCopyVideos = null,
        /** The names Run info shows for the rows of this installation a run's options hold by their ids. */
        private readonly ?RunInfoRecordNames       $recordNames = null,
    ) {}

    /** Renders each task's newest result run with its earlier runs folded underneath. */
    public function taskResultsListPartial(Request $request): Response
    {
        $listResult = $this->taskJobRepository->listRecentCompletedWithResults(25)
            ->log($this->resultHandler, __METHOD__);
        if ($listResult->isFailure()) {
            // Render the (empty) partial anyway so the dropdown shows its empty
            // state rather than a broken fragment; the failure is already logged.
            $html = $this->viewRenderer->render('partials/task-results-list.php', ['jobs' => []]);
            return Response::html($html);
        }

        $librariesResult = $this->libraryRepository->snapshotConfig()->log($this->resultHandler, __METHOD__);
        $libraries = $librariesResult->isSuccess() ? $librariesResult->getValue() : [];
        $jobs = [];
        foreach ($listResult->getValue() as $job) {
            if ($job->id < 1) {
                continue;
            }
            $taskKey = $job->taskKey;
            $definition = $taskKey !== '' ? $this->taskRegistry->get($taskKey) : null;
            $resultSnapshot = TaskResultSnapshot::ofJob($job, $definition?->getResultSnapshot());
            $entry = [
                'job_id'      => $job->id,
                'task_key'     => $taskKey,
                'label'       => $definition !== null ? $definition->getLabel() : ($taskKey !== '' ? $this->taskRegistry->nameOf($taskKey) : 'Task'),
                'icon'        => $definition !== null ? $definition->getIcon() : Icon::Tasks->glyph(),
                // A run that reports by season or title counts the seasons or titles it found.
                'found'       => $job->inReportedUnits()->resultMatched,
                'found_word'  => $resultSnapshot->wording->changed,
                'none_word'   => $resultSnapshot->wording->noneClause(),
                'is_finder'   => $resultSnapshot->profile === TaskResultProfile::Finder,
                'scope'       => TaskRunScope::summary($job, $libraries),
                'scope_labels' => TaskRunScope::labels($job, $libraries),
                'total'       => $job->inReportedUnits()->resultTotal,
                'finished_at' => $job->finishedAt ?? '',
            ];
            if (isset($jobs[$taskKey])) {
                $jobs[$taskKey]['older_runs'][] = $entry;
                continue;
            }
            $jobs[$taskKey] = $entry + ['older_runs' => []];
        }

        $html = $this->viewRenderer->render('partials/task-results-list.php', ['jobs' => array_values($jobs)]);
        return Response::html($html);
    }

    /**
     * Returns the indexed active-task count displayed in the application shell, which leaves out
     * a run that waits for its start time.
     */
    public function topbarTaskCountPartial(Request $request): Response
    {
        $countResult = $this->taskJobRepository->countRunsDueNow()
            ->log($this->resultHandler, __METHOD__);
        if ($countResult->isFailure()) {
            return Response::html('', 500);
        }

        return Response::html($this->viewRenderer->render('partials/topbar-task-count.php', [
            'activeTaskCount' => max(0, $countResult->getValue()->count),
            'activeTaskNextStartMs' => $countResult->getValue()->msUntilNextStart(time()),
        ]));
    }

    /**
     * HTMX partial: the redesigned dashboard content (active cards + history).
     * Supports server-side search and persists the per-page setting.
     */
    public function taskDashboardPartial(Request $request): Response
    {
        $filter = $this->taskHistoryFilterResolver->resolve($request);
        $source = $filter->triggerSource ?? '';
        $search = trim($request->getStringInput('search'));
        $statusRaw = $filter->normalizedStatus();
        $page = max(1, $request->getIntInput('page', 1));
        $dateRange = $this->taskHistoryFilterResolver->dateRange($request);
        $kind = $filter->kind;

        // A supplied page size is saved only when it differs from the hydrated value.
        // An absent persisted value stays zero for this comparison, including on first save.
        $requestedPageSize = $request->getIntInput('page_size', 0);
        $persistedValue = Cast::toInt($this->webSettings->storedValue(self::PAGE_SIZE_SETTING_KEY));

        if ($requestedPageSize > 0) {
            $pageSize = max(SettingsRegistry::TASK_DASHBOARD_PAGE_SIZE_MIN, min(SettingsRegistry::TASK_DASHBOARD_PAGE_SIZE_MAX, $requestedPageSize));
            if ($pageSize !== $persistedValue) {
                $this->appSettingsRepository
                    ->upsertRaw(self::PAGE_SIZE_SETTING_KEY, (string) $pageSize)
                    ->log($this->resultHandler, __METHOD__);
            }
        } else {
            $pageSize = $persistedValue > 0
                ? max(SettingsRegistry::TASK_DASHBOARD_PAGE_SIZE_MIN, min(SettingsRegistry::TASK_DASHBOARD_PAGE_SIZE_MAX, $persistedValue))
                : Cast::toInt(SettingsRegistry::defaultFor(self::PAGE_SIZE_SETTING_KEY));
        }

        $taskLabels = [];
        $systemTasks = [];
        $scriptTasks = [];
        // A script that is switched off or gone keeps its label and its badge in the history.
        foreach ($this->taskRegistry->declaredScripts() as $definition) {
            $taskLabels[$definition->getKey()] = $definition->getLabel();
            $scriptTasks[$definition->getKey()] = true;
        }
        foreach (array_keys(TaskRegistry::RETIRED_KEYS) as $key) {
            $taskLabels[$key] = $this->taskRegistry->nameOf($key);
        }
        foreach ($this->taskRegistry->all() as $key => $definition) {
            $taskLabels[$key] = $definition->getLabel();
            if ($definition->isSystemTask()) {
                $systemTasks[$key] = true;
            }
            if ($definition->isScript()) {
                $scriptTasks[$key] = true;
            }
        }

        $countResult = $this->taskJobRepository->countHistory($filter)
            ->log($this->resultHandler, __METHOD__);
        $totalCount = $countResult->isSuccess() ? max(0, $countResult->getValue()) : 0;
        $totalPages = max(1, Cast::toInt(ceil($totalCount / $pageSize)));
        $page = min($page, $totalPages);

        $jobsResult = $this->taskJobRepository->listHistory($filter, $pageSize, max(0, ($page - 1) * $pageSize))
            ->log($this->resultHandler, __METHOD__);
        $pageJobs = $jobsResult->isSuccess() ? $jobsResult->getValue() : [];

        $summaryResult = $this->taskJobRepository->summarizeHistory($filter)
            ->log($this->resultHandler, __METHOD__);
        $summary = $summaryResult->isSuccess() ? $summaryResult->getValue() : new TaskHistorySummary();

        // Fetched independently of the paginated history query above, so the
        // "Active Now" section always reflects every active job rather than
        // whichever ones happen to land inside the current history page.
        $activeJobs = $this->runsShownNow(200);
        $scanIntake = $this->runningScanIntake->read(array_values($activeJobs));
        $scanSources = $this->scanSourcesOf(array_values($activeJobs), $scanIntake);

        // Active Now keeps the card of a run that ended a moment ago, and its switch, which this
        // browser remembers, can turn the section off. The history counts every run either way.
        $now = time();
        $activeNowOn = $request->getStringInput('active_now') !== 'off';
        $endedJobs = [];
        if ($activeNowOn) {
            $endedResult = $this->taskJobRepository->listJobsEndedSince(ActiveNowCards::endedSince($now))
                ->log($this->resultHandler, __METHOD__);
            $endedJobs = $endedResult->isSuccess() ? $endedResult->getValue() : [];
        }

        // This is which per-job actions would show something. It is resolved once for the
        // whole render, across both lists, so Monitor and Logs are dimmed where they are a
        // dead end rather than opening an empty modal.
        $jobActions = $this->taskJobActionResolver->forJobs($pageJobs, $activeJobs);

        // Files each listed run still has waiting in Staged Files, in one grouped read.
        $pageJobIds = array_values(array_map(static fn($job): int => $job->id, $pageJobs));
        $stagedResult = $this->stagedOutputs->countsByJob($pageJobIds)
            ->log($this->resultHandler, __METHOD__);

        // Each row's retries and an error row's later clean run, one read each for the page.
        $retriesResult = $this->taskJobRepository->retryIdsFor($pageJobIds)->log($this->resultHandler, __METHOD__);
        $laterResult = $this->taskJobRepository->laterSuccessesFor($pageJobIds)->log($this->resultHandler, __METHOD__);
        $ranAgainResult = $this->taskJobRepository->ranAgainIdsFor($pageJobIds)->log($this->resultHandler, __METHOD__);
        $runLinks = new TaskRunLinks(
            $retriesResult->isSuccess() ? $retriesResult->getValue() : [],
            $laterResult->isSuccess() ? $laterResult->getValue() : [],
            $ranAgainResult->isSuccess() ? $ranAgainResult->getValue() : [],
        );

        // Why each error row whose message only repeats its counts failed, one read for the page.
        $reasonJobIds = TaskFailureReasons::jobIdsNeedingReasons($pageJobs);
        $failureReasons = TaskFailureReasons::none();
        if ($reasonJobIds !== []) {
            $groupsResult = $this->taskFileHistoryRepository->getFailureGroupsForJobs($reasonJobIds)->log($this->resultHandler, __METHOD__);
            $failureReasons = TaskFailureReasons::fromGroups($groupsResult->isSuccess() ? $groupsResult->getValue() : []);
        }

        $html = $this->viewRenderer->render('partials/task-dashboard-content.php', [
            'stagedCopyNames' => $this->stagedCopyNames([...array_values($pageJobs), ...array_values($activeJobs), ...array_values($endedJobs)]),
            'jobs'            => $pageJobs,
            'activeJobs'      => $activeJobs,
            'endedJobs'       => $endedJobs,
            'now'             => $now,
            'activeNowOn'     => $activeNowOn,
            'scanIntake'      => $scanIntake,
            'scanSources'     => $scanSources,
            'queuedWaits'     => $this->waitsOf(array_values($activeJobs)),
            'systemTasks'     => $systemTasks,
            'jobActions'      => $jobActions,
            'runLinks'        => $runLinks,
            'failureReasons'  => $failureReasons,
            'stagedCounts'    => $stagedResult->isSuccess() ? $stagedResult->getValue() : [],
            'blockedCounts'   => $this->blockedCounts($pageJobs),
            'waitingCounts'   => $this->waitingInStagedFiles($pageJobs),
            'summary'         => $summary,
            'showReviewed'    => $filter->showReviewed,
            'page'            => $page,
            'pageSize'        => $pageSize,
            'totalCount'      => $totalCount,
            'totalPages'      => $totalPages,
            'status'          => $statusRaw,
            'source'          => $source,
            'search'          => $search,
            'taskLabels'      => $taskLabels,
            'scriptTasks'     => $scriptTasks,
            'dateRange'       => $dateRange->value,
            'kind'            => $kind,
            'resultSnapshots' => $this->resultSnapshotMap(),
            'writingTasks'    => $this->writingTaskMap(),
            'selfRetryingTasks' => $this->taskRegistry->keysThatRetryDeferredFiles(),
            'resultPresenter' => new \App\Web\Presenters\TaskResultPresenter(),
            'rowPresenter'    => new TaskDashboardRowPresenter(),
        ]);

        return Response::html($html);
    }

    /**
     * The video of each copy the runs take that waits in Staged Files, which a page names in the copy's place.
     *
     * @param list<TaskJob> $jobs
     */
    private function stagedCopyNames(array $jobs): StagedCopyNames
    {
        return $this->stagedCopyVideos === null ? StagedCopyNames::none() : StagedCopyNames::of($this->stagedCopyVideos->ofJobs($jobs));
    }

    /**
     * How many files each run could not do its work on, read once per task on the page.
     *
     * @param array<int, TaskJob> $jobs
     * @return array<int, BlockedFileCounts> keyed by job id, without the runs that have none
     */
    private function blockedCounts(array $jobs): array
    {
        $jobIdsByTask = [];
        foreach ($jobs as $job) {
            if (!JobLifecycle::isUnfinishedStatus($job->status) && $job->resultSkipped + $job->resultEvaluated - $job->resultChanged > 0) {
                $jobIdsByTask[$this->taskRegistry->get($job->taskKey)?->getClassName() ?? ''][] = $job->id;
            }
        }
        $counts = [];
        foreach ($jobIdsByTask as $taskClass => $jobIds) {
            $result = $this->taskFileHistoryRepository->blockedCountsForJobs($jobIds, (string) $taskClass)->log($this->resultHandler, __METHOD__);
            $counts += $result->isSuccess() ? $result->getValue() : [];
        }

        return $counts;
    }

    /**
     * How many files each finished run skipped because an output waited for them in Staged Files, by
     * the task that made it, in one read for the page.
     *
     * @param array<int, TaskJob> $jobs
     * @return array<int, array<string, int>> keyed by job id, without the runs that skipped none
     */
    private function waitingInStagedFiles(array $jobs): array
    {
        $jobIds = [];
        foreach ($jobs as $job) {
            if (!JobLifecycle::isUnfinishedStatus($job->status) && $job->resultSkipped > $job->resultDeferred) {
                $jobIds[] = $job->id;
            }
        }
        if ($jobIds === []) {
            return [];
        }
        $result = $this->taskFileHistoryRepository->waitingInStagedFilesForJobs($jobIds)->log($this->resultHandler, __METHOD__);

        return $result->isSuccess() ? $result->getValue() : [];
    }

    /**
     * A map of task key to the task's current result snapshot, which a job row reads when the
     * run stored none. A run of a deleted task reads the Mutation defaults through
     * {@see TaskResultSnapshot::ofJob()}.
     *
     * @return array<string, TaskResultSnapshot>
     */
    private function resultSnapshotMap(): array
    {
        $map = [];
        foreach ($this->taskRegistry->all() as $id => $definition) {
            $map[$id] = $definition->getResultSnapshot();
        }
        return $map;
    }

    /**
     * A map of task key to whether that task writes the user's files, which the row's Retry
     * button reads. A job knows its task key alone, and the answer decides whether a retry
     * would be refused while library access is read only.
     *
     * An unknown id, such as a deleted task with surviving history, is treated as writing
     * at the call site, which is the direction that offers no button the launch refuses.
     *
     * @return array<string, bool>
     */
    private function writingTaskMap(): array
    {
        $map = [];
        foreach ($this->taskRegistry->all() as $id => $definition) {
            $map[$id] = $definition->writesFiles();
        }
        return $map;
    }

    public function activeCards(Request $request): Response
    {
        try {
            $cards = [];
            $activeByStatus = [$this->runsShownNow(1)];
            $scanIntake = $this->runningScanIntake->read(array_merge(...$activeByStatus));
            $queuedWaits = $this->waitsOf(array_merge(...$activeByStatus));
            $titles = $this->activeTitles($activeByStatus);
            $copies = $this->stagedCopyNames(array_merge(...$activeByStatus));
            // A run that waits for its start time has no chip until that time, which the answer
            // names so the chips are read again then.
            $now = time();
            foreach ($activeByStatus as $activeJobs) {
                foreach ($activeJobs as $job) {
                    $jobId = $job->id;
                    if ($jobId < 1 || isset($cards[$jobId]) || StartTimeWait::holds($job, $now)) {
                        continue;
                    }

                    $taskKey = $job->taskKey;
                    $definition = $this->taskRegistry->get($taskKey);
                    $scope = $definition ? $definition->getScope() : 'user';
                    $status = $job->status;
                    $percent = max(0, min(100, $job->percent));
                    $path = $job->targetPaths !== [] ? $job->targetPaths[0] : '';
                    // A copy of a video that waits in Staged Files reads as the video's name, as the
                    // dashboard names it, because the card's path is only ever shown.
                    $copyLabel = $copies->label($jobId, $path);
                    $path = $copyLabel === null ? $path : NameMark::plain($copyLabel);
                    $logLine = $queuedWaits->lineFor($job, $job->latestLogLine ?? '');

                    $title = $definition ? $definition->getLabel() : $this->taskRegistry->nameOf($taskKey);

                    $cleanedLog = '';
                    if ($logLine !== '' && !preg_match('/^\s*\[(VERBOSE|DEBUG)\]/i', $logLine)) {
                        $cleaned = preg_replace('/^\s*(\[(VERBOSE|DEBUG|INFO|WARNING|ERROR|CRITICAL)\]\s*(\[[^\]]*\])?\s*)+/i', '', $logLine);
                        $cleanedLog = trim((string) $cleaned);
                    }

                    // A queued scan the running scan takes in says which scan it joins, because it
                    // never runs on its own and has no log line of its own yet.
                    $joinsLine = $scanIntake->joinsLine($jobId, $titles[$scanIntake->runningJobOf($jobId)] ?? '');

                    $cards[$jobId] = [
                        'id'      => $jobId,
                        'title'   => $title,
                        'scope'   => $scope === 'system' ? 'system' : 'user',
                        'status'  => ($job->cancelRequestedAt !== null && $status === 'running') ? 'cancel_requested' : $status,
                        'percent' => $percent,
                        'path'    => $path,
                        'log'     => $joinsLine !== '' ? $joinsLine : $cleanedLog,
                    ];
                }
            }

            usort($cards, static fn(array $a, array $b): int => ($a['id'] ?? 0) <=> ($b['id'] ?? 0));

            return Response::json([
                'ok'            => true,
                'cards'         => $cards,
                'next_start_ms' => StartTimeWait::msUntilNextStart(array_merge(...$activeByStatus), $now),
            ]);
        } catch (\Throwable $e) {
            $this->logger->error('failed: ' . $e->getMessage(), LogChannel::ACTIVE_CARDS);
            return Response::json(['ok' => false, 'cards' => []], 500);
        }
    }

    /**
     * The lines of the queued runs that another run holds back.
     *
     * @param list<TaskJob> $activeJobs
     */
    private function waitsOf(array $activeJobs): QueuedRunWaits
    {
        if (!array_any($activeJobs, static fn(TaskJob $job): bool => $job->status === JobLifecycle::Queued->value)) {
            return QueuedRunWaits::none();
        }
        $folders = $this->libraryRepository->listPathStrings()->log($this->resultHandler, __METHOD__);

        return QueuedRunWaits::of($activeJobs, $this->taskRegistry, WholeLibraryFolders::of($folders->isSuccess() ? $folders->getValue() : []), $this->workPause->reason());
    }

    /**
     * The runs a place that shows what runs now reads: every unfinished run that does not wait for
     * its start time, newest first and at most 200, and after them the runs that wait for their
     * start time, soonest first and at most `$waits`, which the place leaves out or draws hidden
     * and reads the first start of. The two are read apart, because hundreds of waiting runs, such
     * as a webhook's runs for a large import, would otherwise fill one limit and push a run that
     * works now out of the page. A read that fails is logged and leaves its part empty.
     *
     * @return list<TaskJob>
     */
    private function runsShownNow(int $waits): array
    {
        $due = $this->taskJobRepository->listRunsDueNow(200)->log($this->resultHandler, __METHOD__);
        $waiting = $this->taskJobRepository->listStartTimeWaits($waits)->log($this->resultHandler, __METHOD__);

        return array_merge($due->isSuccess() ? $due->getValue() : [], $waiting->isSuccess() ? $waiting->getValue() : []);
    }

    /**
     * The task label of each unfinished run, by job id, so the card of a queued scan that a running
     * scan takes in can name that scan.
     *
     * @param list<list<TaskJob>> $activeByStatus
     * @return array<int, string>
     */
    private function activeTitles(array $activeByStatus): array
    {
        $titles = [];
        foreach ($activeByStatus as $activeJobs) {
            foreach ($activeJobs as $job) {
                $titles[$job->id] = $this->taskRegistry->get($job->taskKey)?->getLabel() ?? $job->taskKey;
            }
        }

        return $titles;
    }

    public function scanActivityPartial(Request $request): Response
    {
        try {
            $cards = [];
            $activeByStatus = [$this->runsShownNow(1)];
            $scanIntake = $this->runningScanIntake->read(array_merge(...$activeByStatus));
            $queuedWaits = $this->waitsOf(array_merge(...$activeByStatus));
            $titles = $this->activeTitles($activeByStatus);
            $copies = $this->stagedCopyNames(array_merge(...$activeByStatus));
            // A run that waits for its start time has no card until that time, which the widget
            // names so it is read again then.
            $now = time();
            foreach ($activeByStatus as $activeJobs) {
                foreach ($activeJobs as $job) {
                    $jobId = $job->id;
                    if ($jobId < 1 || StartTimeWait::holds($job, $now)) {
                        continue;
                    }

                    $taskKey = $job->taskKey;
                    $definition = $this->taskRegistry->get($taskKey);
                    $scope = $definition ? $definition->getScope() : 'user';
                    $status = $job->status;
                    $percent = max(0, min(100, $job->percent));
                    $path = $job->targetPaths !== [] ? $job->targetPaths[0] : '';
                    // A copy of a video that waits in Staged Files reads as the video's name, as the
                    // dashboard names it, because the card's path is only ever shown.
                    $copyLabel = $copies->label($jobId, $path);
                    $path = $copyLabel === null ? $path : NameMark::plain($copyLabel);
                    $logLine = $queuedWaits->lineFor($job, $job->latestLogLine ?? '');

                    $title = $definition ? $definition->getLabel() : $this->taskRegistry->nameOf($taskKey);

                    $lines = [];
                    if ($path !== '') {
                        $lines[] = ['label' => 'Path', 'value' => $this->sidebarTruncateTail($path, 38)];
                    }
                    if ($logLine !== '') {
                        // Strip [LEVEL][ProcessName] prefixes, e.g. [INFO][LibraryScan]
                        $cleaned = preg_replace('/^\s*(\[(VERBOSE|DEBUG|INFO|WARNING|ERROR|CRITICAL)\]\s*(\[[^\]]*\])?\s*)+/i', '', $logLine);
                        $cleaned = trim(Cast::toString($cleaned));
                        // Skip VERBOSE and DEBUG lines entirely
                        if (preg_match('/^\s*\[(VERBOSE|DEBUG)\]/i', $logLine)) {
                            $cleaned = '';
                        }
                        if ($cleaned !== '') {
                            $lines[] = ['label' => 'Log', 'value' => $this->sidebarTruncate($cleaned, 38)];
                        }
                    }
                    $intakeLine = $scanIntake->lineForRunningJob($jobId);
                    if ($intakeLine !== '') {
                        $lines[] = ['label' => 'Changes', 'value' => $intakeLine];
                    }
                    $runningJobId = $scanIntake->runningJobOf($jobId);
                    if ($runningJobId !== 0) {
                        $lines[] = ['label' => 'Joins', 'value' => ($titles[$runningJobId] ?? '') . ' #' . $runningJobId];
                    }

                    $cards[$jobId] = [
                        'id'      => $jobId,
                        'title'   => $title,
                        'scope'   => $scope === 'system' ? 'system' : 'user',
                        'status'  => ($job->cancelRequestedAt !== null && $status === 'running') ? 'cancel_requested' : $status,
                        'percent' => $percent,
                        'lines'   => $lines,
                    ];
                }
            }

            usort($cards, static fn(array $a, array $b): int => ($a['id'] ?? 0) <=> ($b['id'] ?? 0));

            $html = $this->viewRenderer->render('partials/sidebar-scan-activity.php', [
                'cards'       => $cards,
                'nextStartMs' => StartTimeWait::msUntilNextStart(array_merge(...$activeByStatus), $now),
            ]);

            return Response::html($html);
        } catch (\Throwable $e) {
            $this->logger->error('scanActivityPartial failed: ' . $e->getMessage(), LogChannel::SCAN_ACTIVITY_DIAGNOSTICS);
            // The answer takes the widget's place, so it keeps what refreshes it, as the empty partial does.
            return Response::html('<div class="sidebar-scan-activity" id="sidebar-scan-activity" hx-get="/partials/scan-activity"'
                . ' hx-target="this" hx-disinherit="hx-target" hx-trigger="refresh, run-start-time-came" hx-swap="outerHTML" data-live-morph style="display:none"></div>');
        }
    }

    /**
     * GET /ui/tasks/scan-state
     *
     * Whether a scan is in flight, from the same state the Scan Libraries button is drawn from,
     * which the path bar's scan button and the slow fallback that keeps the button current while
     * live updates are down read. A queued scan that waits for its start time is not in flight,
     * because it is not supposed to run yet, so a scan scheduled for midnight never holds a button
     * busy all day. A read that fails answers false, as the button then draws itself idle.
     */
    public function scanState(Request $request): Response
    {
        try {
            $active = $this->collectScanState()['active'];
        } catch (\Throwable $e) {
            $this->logger->error('scanState failed: ' . $e->getMessage(), LogChannel::SCAN_BUTTON_DIAGNOSTICS);
            $active = false;
        }

        return Response::json(['ok' => true, 'active' => $active])->withHeader('Cache-Control', 'no-store');
    }

    /**
     * GET /partials/scan-button
     *
     * Returns the scan-libraries button HTML with aria-busy/spinner state
     * reflecting whether any scan-family job (Library Scan / Scan & Update /
     * Force Update Servarr …) is currently active, plus how many are waiting and
     * which preset each of them is. Re-fetched by the button wrapper whenever
     * `scan-state-changed` fires, so the button stays in sync regardless of who
     * started the scan.
     *
     * It reports state and does not gate. Returning the button `disabled` while a scan
     * runs stops a second scan action being lined up behind the first. The queue serializes
     * them, and a repeat is collapsed in TaskHandler::launch(), so nothing needs the button
     * switched off.
     */
    public function scanButtonPartial(Request $request): Response
    {
        $small = $request->getStringInput('size', '') === 'sm';
        try {
            $state = $this->collectScanState();

            $html = $this->viewRenderer->render('partials/scan-button.php', [
                'scanActive'           => $state['active'],
                'scanCount'            => $state['active_count'],
                'scanQueuedCount'      => $state['queued_count'],
                'scanPresetState'      => $state['presets'],
                'scanLastCompletedId'  => $state['last_completed_id'],
                'scanLastCompletedSkipped' => $state['last_completed_skipped'],
                'scanNextStartMs'      => $state['next_start_ms'],
                'scanSmall'            => $small,
            ]);

            return Response::html($html);
        } catch (\Throwable $e) {
            $this->logger->error('scanButtonPartial failed: ' . $e->getMessage(), LogChannel::SCAN_BUTTON_DIAGNOSTICS);
            // Return the button in its default (idle) state on error. Idle and not
            // "busy": a button that cannot read the state must still be pressable.
            $html = $this->viewRenderer->render('partials/scan-button.php', [
                'scanActive'           => false,
                'scanCount'            => 0,
                'scanQueuedCount'      => 0,
                'scanPresetState'      => [],
                'scanLastCompletedId'  => 0,
                'scanLastCompletedSkipped' => 0,
                'scanSmall'            => $small,
            ]);
            return Response::html($html);
        }
    }

    /**
     * Which scan-family work is in flight right now, keyed by the preset that
     * launched it so the caret menu can mark its own entries.
     *
     * The preset is read from the job's recorded `scan_gates` option, and falls back to
     * the one the task implies only when a job predates that being written. See
     * TaskHandler::launch(). The fallback cannot tell "Scan" from "Re-read MediaInfo",
     * because both run as Library Scan, so an old job shows as the plain scan. A
     * wrong badge is cosmetic, and guessing here and letting it gate anything would not
     * be.
     *
     * A scan that waits for its start time is not in flight, because it is not supposed to run yet,
     * so it is left out, and `next_start_ms` says how long until the first such scan starts.
     *
     * @return array{active: bool, active_count: int, queued_count: int, presets: array<string, string>,
     *         last_completed_id: int, last_completed_skipped: int, next_start_ms: int}
     */
    private function collectScanState(): array
    {
        $active = false;
        $activeCount = 0;
        $queuedCount = 0;
        /** @var array<string, string> $presets */
        $presets = [];

        // This is the last completed scan rather than the active ones, and it is what lets
        // the media table tell a library that has never scanned from one where a scan ran
        // and indexed nothing. Both are the same empty table. It is carried on this partial
        // because the partial re-fetches on every `scan-state-changed` push, which is when
        // a scan finishes, and a second endpoint would be a second stale answer.
        $lastCompleted = $this->taskJobRepository->latestCompletedScanJob()
            ->log($this->resultHandler, __METHOD__);
        $lastCompletedJob = $lastCompleted->isSuccess() ? $lastCompleted->getValue() : [];
        $lastCompletedId = Cast::toInt($lastCompletedJob['id'] ?? 0);
        $lastCompletedSkipped = Cast::toInt($lastCompletedJob['skipped'] ?? 0);

        $result = $this->taskJobRepository->listRunsDueNow(200)->log($this->resultHandler, __METHOD__);
        if ($result->isFailure()) {
            return [
                'active'                 => false,
                'active_count'           => 0,
                'queued_count'           => 0,
                'presets'                => [],
                'last_completed_id'      => $lastCompletedId,
                'last_completed_skipped' => $lastCompletedSkipped,
                'next_start_ms'          => 0,
            ];
        }

        $now = time();
        $waitingScans = [];
        $waits = $this->taskJobRepository->listStartTimeWaits()->log($this->resultHandler, __METHOD__);
        foreach (array_merge($result->getValue(), $waits->isSuccess() ? $waits->getValue() : []) as $job) {
            $scanPreset = $this->taskRegistry->get($job->taskKey)?->getScanPreset();
            if ($scanPreset === null) {
                continue;
            }
            if (StartTimeWait::holds($job, $now)) {
                $waitingScans[] = $job;
                continue;
            }
            $active = true;
            $activeCount++;
            $status = strtolower(trim($job->status));
            $isQueued = $status === 'queued';
            if ($isQueued) {
                $queuedCount++;
            }

            $preset = trim(Cast::toString($job->options['scan_gates'] ?? ''));
            if ($preset === '') {
                $preset = $scanPreset;
            }
            // Running wins over queued when both exist for one preset: it is the
            // stronger statement, and the queued one is already in the count.
            if ($isQueued && ($presets[$preset] ?? '') === 'running') {
                continue;
            }
            $presets[$preset] = $isQueued ? 'queued' : 'running';
        }

        return [
            'active'                 => $active,
            'active_count'           => $activeCount,
            'queued_count'           => $queuedCount,
            'presets'                => $presets,
            'last_completed_id'      => $lastCompletedId,
            'last_completed_skipped' => $lastCompletedSkipped,
            'next_start_ms'          => StartTimeWait::msUntilNextStart($waitingScans, $now),
        ];
    }

    // HTMX Partials

    /**
     * GET /partials/task-picker-preset-bar?task_key=X[&selected_preset_id=Y][&selected_preset_ids=1,2]
     * Returns the preset bar inner HTML for the task picker configure panel. Edit Tracks' bar
     * opens with `selected_preset_ids` chosen in that order, as Edit Options opens a dry run's.
     */
    public function pickerPresetBarPartial(Request $request): Response
    {
        $taskKey = trim($request->getStringQuery('task_key'));
        $selectedPresetId = $request->getIntQueryOrNull('selected_preset_id');
        $selectedPresetIds = array_values(array_unique(array_filter(
            array_map(static fn(string $value): int => Cast::toInt(trim($value)), explode(',', $request->getStringQuery('selected_preset_ids'))),
            static fn(int $value): bool => $value > 0,
        )));

        $presetsResult = $this->taskPresetRepository->listAll()->log($this->resultHandler, __METHOD__);
        /** @var list<TaskPreset> $allPresets */
        $allPresets = $presetsResult->isSuccess() ? $presetsResult->getValue() : [];

        // The partial reads each preset in its frontend JSON shape, and embeds that list as data-presets.
        $presets = [];
        $menuOptions = [];
        if ($taskKey !== '') {
            foreach ($allPresets as $preset) {
                if ($preset->taskKey === $taskKey) {
                    $presets[] = $preset->jsonSerialize();
                    $menuOptions[] = TaskPresetMenuOption::of($preset);
                }
            }
        }

        $html = $this->viewRenderer->render('partials/task-picker-preset-bar.php', [
            'presets'          => $presets,
            'menuOptions'      => $menuOptions,
            'taskKey'           => $taskKey,
            'isEditTracks'     => $taskKey !== '' && $taskKey === $this->taskRegistry->keyFor(EditTracks::class),
            'selectedPresetId' => $selectedPresetId,
            'selectedPresetIds' => $selectedPresetIds,
            'csrfToken'        => $this->csrfService->ensureSessionToken(),
        ]);

        return Response::html($html);
    }

    /**
     * The card a click on a file's status chip opens in the media table: what the run did to the
     * file, in plain words, with Open the Task Log at its foot. `lane` names the state the chip
     * draws, which colors the card's own chip.
     */
    public function taskFileCardPartial(Request $request): Response
    {
        $id = $request->getRouteId() ?? 0;
        $mediaFileId = $request->getIntQuery('media_file_id', 0);
        $job = $id > 0 ? $this->taskJobRepository->getById($id)->log($this->resultHandler, __METHOD__) : null;
        if ($job === null || $job->isFailure() || !$job->getValue() instanceof TaskJob || $mediaFileId < 1) {
            return Response::html($this->viewRenderer->render('partials/task-file-card.php', ['card' => null]));
        }
        $run = $job->getValue();
        $row = $this->taskFileHistoryRepository->getLatestFileHistoryForJobAndMediaFile($id, $mediaFileId)->log($this->resultHandler, __METHOD__);
        $card = TaskFileCard::of(
            $run,
            $this->taskRegistry->get($run->taskKey),
            $row->isSuccess() ? $row->getValue() : [],
            $request->getStringQuery('lane'),
        );

        return Response::html($this->viewRenderer->render('partials/task-file-card.php', ['card' => $card]));
    }

    public function taskLogPartial(Request $request): Response
    {
        $id = $request->getRouteId() ?? 0;
        $mediaFileId = $request->getIntQuery('media_file_id', 0);
        $fileHistoryId = $request->getIntQuery('file_history_id', 0);
        if ($id < 1) {
            $html = $this->viewRenderer->render('partials/task-log-modal.php', [
                'jobId'               => 0,
                'job'                 => [],
                'events'              => [],
                'error'               => 'Invalid task ID.',
                'selectedMediaFileId' => 0,
                'selectedFileHistory' => [],
            ]);
            return Response::html($html);
        }

        $jobResult = $this->taskJobRepository->getById($id)->log($this->resultHandler, __METHOD__);
        $selectedFileHistory = [];
        $fileRawOutput = null;
        $jobRawOutput = null;

        if ($fileHistoryId > 0) {
            $fileResult = $this->taskFileHistoryRepository
                ->getFileHistoryByIdForJob($id, $fileHistoryId)
                ->log($this->resultHandler, __METHOD__);
            $selectedFileHistory = $fileResult->isSuccess() ? $fileResult->getValue() : [];
        }

        if ($selectedFileHistory === [] && $mediaFileId > 0) {
            $fileResult = $this->taskFileHistoryRepository
                ->getLatestFileHistoryForJobAndMediaFile($id, $mediaFileId)
                ->log($this->resultHandler, __METHOD__);
            $selectedFileHistory = $fileResult->isSuccess() ? $fileResult->getValue() : [];
        }

        // Load per-file log from task_logs DB if we have a history row ID.
        $resolvedFileHistoryId = Cast::toInt($selectedFileHistory['id'] ?? 0);
        if ($resolvedFileHistoryId > 0) {
            $result = $this->taskLogRepository->getFileLog($resolvedFileHistoryId);
            $fileRawOutput = $result->isSuccess() ? $result->getValue() : '';
        }

        // Load job-level log exclusively from task_logs DB, then expand any
        // per-file log markers so the job view reads as one seamless log.
        $jobData = $jobResult->isSuccess() ? $jobResult->getValue() : [];
        $rawResult = $this->taskLogRepository->getJobLog($id)->log($this->resultHandler, __METHOD__);
        $jobRawOutput = $rawResult->isSuccess() ? $this->taskLogStitcher->stitch($rawResult->getValue()) : '';
        $live = $jobData instanceof \App\Tasks\Jobs\TaskJob
            && JobLifecycle::tryFrom($jobData->status)?->isActive() === true
            && $mediaFileId === 0 && $fileHistoryId === 0;
        if ($live && trim($jobRawOutput) === '') {
            $available = $this->taskLogRepository->getAvailableFileLogs($id)->log($this->resultHandler, __METHOD__);
            $jobRawOutput = $available->isSuccess() ? $available->getValue() : '';
        }
        $resolvedMediaFileId = $mediaFileId > 0
            ? $mediaFileId
            : Cast::toInt($selectedFileHistory['media_file_id'] ?? ($selectedFileHistory['new_media_file_id'] ?? 0));

        $fallbackMediaIds = array_values(array_unique(array_filter([
            $mediaFileId,
            $resolvedMediaFileId,
            Cast::toInt($selectedFileHistory['media_file_id'] ?? 0),
            Cast::toInt($selectedFileHistory['new_media_file_id'] ?? 0),
        ], static fn(int $v): bool => $v > 0)));
        if (($mediaFileId > 0 || $resolvedFileHistoryId > 0) && trim(Cast::toString($fileRawOutput)) === '') {
            foreach ($fallbackMediaIds as $candidateMediaId) {
                $candidateResult = $this->taskLogRepository->getLatestFileLogForJobAndMediaFile($id, $candidateMediaId);
                $candidateLog = $candidateResult->isSuccess() ? $candidateResult->getValue() : '';
                if ($candidateLog !== '') {
                    $fileRawOutput = $candidateLog;
                    break;
                }
            }
        }

        $html = $this->viewRenderer->render('partials/task-log-modal.php', [
            'jobId'               => $id,
            'job'                 => $jobData,
            'error'               => $jobResult->isFailure() ? ReaderMessage::of($jobResult) : '',
            'selectedMediaFileId' => $resolvedMediaFileId,
            'selectedFileHistory' => $selectedFileHistory,
            'fileRawOutput'       => $fileRawOutput,
            'jobRawOutput'        => $jobRawOutput,
            'liveLog'             => $live,
        ]);

        return Response::html($html);
    }

    /**
     * Returns new bytes of the job's live file and the lifecycle, without rereading saved
     * file logs.
     *
     * `detail=1` asks the running job for debug records for the next few seconds. `ended`
     * says the run removed its live file, so the saved log is complete. `progress` is the
     * job's latest progress line and `lastActiveAge` the seconds since the run last showed it
     * was working, by the newest line it logged, debug lines included, or the newest change to
     * its card's line, as {@see LiveLogSink::lastActiveAt()} reads it.
     */
    public function taskLogTail(Request $request): Response
    {
        $id = $request->getRouteId() ?? 0;
        $jobResult = $this->taskJobRepository->getById($id)->log($this->resultHandler, __METHOD__);
        if ($jobResult->isFailure()) {
            if ($jobResult->getSubtype() !== ResultSubtype::FileNotFoundFailure) {
                return ApiResponder::error('Task state unavailable', 503, 'task_unavailable');
            }
            return ApiResponder::error('Task not found', 404, 'not_found');
        }
        $job = $jobResult->getValue();
        $terminal = JobLifecycle::tryFrom($job->status)?->isTerminal() === true;
        // A pid another process has since is a stopped worker too, which its start mark tells.
        $workerStopped = $terminal && ($job->workerPid === null
            || $job->worker()->presence(ProcessUtils::isAliveWithoutSpawning(...)) === ProcessPresence::Gone);
        if ($request->getIntQuery('saved', 0) === 1 && $terminal) {
            $raw = $this->taskLogRepository->getJobLog($id)->log($this->resultHandler, __METHOD__);
            if ($raw->isFailure()) {
                return ApiResponder::error('Saved task log unavailable', 503, 'log_unavailable');
            }
            $saved = $this->taskLogStitcher->stitch($raw->getValue());
            if (trim($saved) === '') {
                $files = $this->taskLogRepository->getAvailableFileLogs($id)->log($this->resultHandler, __METHOD__);
                if ($files->isFailure()) {
                    return ApiResponder::error('Saved file logs unavailable', 503, 'log_unavailable');
                }
                $saved = $files->getValue();
            }
            return ApiResponder::ok(['saved' => $saved, 'terminal' => true]);
        }
        if (!$terminal && $request->getIntQuery('detail', 0) === 1) {
            $this->liveLogSink->watch($id);
        }
        $progress = $terminal ? '' : Cast::toString($job->latestLogLine ?? '');
        $path = $this->liveLogSink->logFile($id);
        if (!is_file($path)) {
            return ApiResponder::ok([
                'chunk' => '', 'nextOffset' => -1, 'reset' => false, 'truncated' => false,
                'terminal' => $terminal, 'waiting' => !$terminal, 'ended' => $terminal,
                'workerStopped' => $workerStopped,
                'progress' => $progress, 'lastActiveAge' => $terminal ? null : $this->lastActiveAge($id, $job),
            ]);
        }
        $result = $this->logTailReader->read($path, $request->getIntQuery('offset', -1), $request->getStringQuery('identity'))
            ->log($this->resultHandler, __METHOD__);
        if ($result->isFailure()) {
            return ApiResponder::error('Task log unavailable', 503, 'log_unavailable');
        }
        $chunk = $result->getValue();
        return ApiResponder::ok([
            'chunk' => $chunk->chunk, 'nextOffset' => $chunk->nextOffset,
            'reset' => $chunk->reset, 'truncated' => $chunk->truncated,
            'terminal' => $terminal, 'waiting' => false, 'ended' => false,
            'identity' => $chunk->identity,
            'workerStopped' => $workerStopped,
            'progress' => $progress,
            'lastActiveAge' => $this->lastActiveAge($id, $job),
        ]);
    }

    /** The seconds since the run last showed it was working, or null when nothing says when. */
    private function lastActiveAge(int $jobId, TaskJob $job): ?int
    {
        $active = $this->liveLogSink->lastActiveAt($jobId, $job->updatedAt);

        return $active === 0 ? null : max(0, time() - $active);
    }

    /**
     * GET /partials/task-monitor/{id}
     *
     * Renders the task monitor. Both kinds of run get the same shell, and the resolver the
     * dashboard's Monitor button asks decides whether its main column is the file list or
     * the stage checklist, so the panel that opens is the one the button promised.
     */
    public function taskMonitorPartial(Request $request): Response
    {
        $id = $request->getRouteId() ?? 0;
        if ($id < 1) {
            return Response::html('<div class="modal-backdrop" data-modal-dismiss="taskMonitorCloseModal"><div class="modal-content task-monitor-inner-error">Invalid task ID.</div></div>');
        }

        $jobResult = $this->taskJobRepository->getById($id)->log($this->resultHandler, __METHOD__);
        $job = $jobResult->isSuccess() ? $jobResult->getValue() : null;

        $taskKey = $job !== null ? $job->taskKey : '';
        $definition = $this->taskRegistry->get($taskKey);
        $definitionArray = $definition ? $definition->toArray() : [];
        if ($definition !== null) {
            // The side panel lists the master options the run could set as its Run Options.
            $definitionArray['options_schema'] = array_merge(
                array_values($definition->getOptionsSchema()),
                $definition->getMasterOptionsSchema(),
            );
        }
        if ($definition === null && $taskKey !== '') {
            $definitionArray['label'] = $this->taskRegistry->nameOf($taskKey);
        }
        if ($job !== null) {
            $definitionArray = TaskResultSnapshot::ofJob($job, $definition?->getResultSnapshot())->overDefinitionArray($definitionArray);
        }

        $jobActions = $this->taskJobActionResolver->forJobs($job !== null ? [$job] : []);
        $mode = $jobActions->monitorMode($id);
        $isActive = $job !== null && JobLifecycle::isUnfinishedStatus($job->status);

        $stagesResult = $this->taskJobRepository->progressStages($id)->log($this->resultHandler, __METHOD__);
        $snapshot = $stagesResult->isSuccess() ? $stagesResult->getValue() : StageSnapshot::empty();

        // The Run Info panel tells a changed option from a default by the run's recorded
        // defaults, and by today's for a key the record lacks. Either read failing leaves
        // the panel on today's defaults.
        $recordedResult = $this->jobSettingsRepository->forJob($id)->log($this->resultHandler, __METHOD__);
        $presetResult = $this->taskJobRepository->presetSnapshotOptions($id)->log($this->resultHandler, __METHOD__);
        $scanScope = '';
        $recordedSettings = $recordedResult->isSuccess() ? $recordedResult->getValue() : [];
        if ($job !== null && $this->taskRegistry->isScanFamily($job->taskKey) && !isset($recordedSettings[ScanRunSettings::SCOPE_KEY])) {
            $paths = $this->libraryRepository->listActivePaths()->log($this->resultHandler, __METHOD__);
            $scanScope = ScanRunSettings::scope($job->options, $job->targetPaths, $paths->isSuccess() ? $paths->getValue() : []);
        }

        $references = $this->references->index()->log($this->resultHandler, __METHOD__);

        $intakeLine = '';
        $intakeJobId = 0;
        $waitLine = '';
        if ($job !== null && $job->status === 'queued') {
            $active = $this->taskJobRepository->listActiveJobs()->log($this->resultHandler, __METHOD__);
            $scanIntake = $active->isSuccess() ? $this->runningScanIntake->read(array_values($active->getValue())) : new RunningScanIntake();
            $intakeLine = $scanIntake->lineForQueuedJob($id);
            $intakeJobId = $scanIntake->runningJobOf($id);
            $waitLine = $active->isSuccess() ? $this->waitsOf(array_values($active->getValue()))->lineFor($job, '') : '';
        }

        $realRunIds = $this->realRunIdsOf($job);
        [$foundOffer] = $this->foundFilesOf($job, $realRunIds);
        $data = [
            'jobId'        => $id,
            'job'          => $job,
            'definition'   => $definitionArray,
            'mode'         => $mode,
            'intakeLine'   => $intakeLine,
            'intakeJobId'  => $intakeJobId,
            'waitLine'     => $waitLine,
            'snapshot'     => $snapshot,
            'startedAtIso' => $this->startedAtIso($job),
            'finishedAtIso' => $this->finishedAtIso($job),
            'dryRun'       => $job !== null && $job->isDryRun(),
            'recordedSettings' => $recordedSettings,
            'scanScope' => $scanScope,
            'references' => $references->isSuccess() ? $references->getValue() : null,
            'recordNames'  => $job !== null && $definition !== null ? ($this->recordNames?->of($definition->getOptionsSchema(), $job->options) ?? []) : [],
            'presetOptions'    => $presetResult->isSuccess() ? $presetResult->getValue() : [],
            'currentDefaults'  => $definition !== null ? $this->taskOptionApplier->defaultsInEffect($definition->getDefaultOptions()) : [],
            'undoCount'        => $jobActions->undoRenameCount($id),
            'undoPruned'       => $jobActions->undoRenamePruned($id),
            'undoDetail'       => $jobActions->undoRenameDetail($id),
            'undoMoves'        => $jobActions->undoMoves($id),
            'finishedAfter'    => $this->finishedAfter($id),
            'renumbered'       => self::renumberedNote($this->seriesRenames($id, $job->taskKey ?? '')),
            'undoLocks'        => $jobActions->undoLocks($id),
            'staysOpen'        => $definition?->getClassName() === LockMetadataInPlex::class ? LockMetadataInPlex::STAYS_OPEN : '',
            'retryIds'         => $this->retryIdsOf($id),
            'ranAgainIds'      => $this->ranAgainIdsOf($id),
            'realRunIds'       => $realRunIds,
            'foundOffer'       => $foundOffer,
            'detailedWaits'    => $jobActions->detailedMediaInfoWaits($id),
            'retriesDeferredItself' => $job !== null && in_array($job->taskKey, $this->taskRegistry->keysThatRetryDeferredFiles(), true),
            'scanSources'      => $job !== null ? ($this->scanSourcesOf([$job])[$job->id] ?? '') : '',
            'exportDownloadUrl' => $this->exportedViewFiles->downloadUrl($id),
            'stagedCopyNames'  => $this->stagedCopyNames($job !== null ? [$job] : []),
        ];

        if ($mode === TaskMonitorMode::Stages) {
            // A finished run gets no hub URL, so the stage monitor opens no subscription to
            // deliver nothing. There is no /tasks/{id}/files topic in this mode, because no
            // per-file stream exists to consume.
            $data['liveUrl'] = $isActive
                ? $this->mercureSettings->subscribeUrl([MercureTopics::task($id), MercureTopics::tasks(), MercureTopics::mem()])
                : '';
            return Response::html($this->viewRenderer->render('partials/task-monitor-modal.php', $data));
        }

        $data['mercureUrl'] = $this->mercureSettings->subscribeUrl([MercureTopics::task($id), MercureTopics::taskFiles($id), MercureTopics::tasks(), MercureTopics::mem()]);
        if ($job !== null && $job->reportUnit->groupsFiles()) {
            $data['tabCounts'] = $this->unitTabCounts($job);
        } else {
            $countsResult = $this->taskFileHistoryRepository->getTabCountsForJob($id, $definition?->getClassName() ?? '', self::keepsRelatedApart($definition))->log($this->resultHandler, __METHOD__);
            $tabCounts = $countsResult->isSuccess() ? $countsResult->getValue() : [];
            $data['tabCounts'] = $job !== null ? $this->countsAfterRetention($job, $tabCounts)[0] : $tabCounts;
        }
        $data['notReached'] = $this->notReachedOf($job);
        $data['canceledWhileWorking'] = $this->canceledWhileWorkingOf($job);

        return Response::html($this->viewRenderer->render('partials/task-monitor-modal.php', $data));
    }

    /**
     * GET /partials/task-monitor/{id}/files
     *
     * One page of the file list for the tab and search the monitor asks for, with the
     * progress band and the tabs out of band. The monitor pulls it on open, on a tab, search
     * or page change, and, coalesced, on the run's live events.
     */
    public function taskMonitorFilesPartial(Request $request): Response
    {
        $id = $request->getRouteId();
        if ($id === null) {
            return Response::html('<div class="task-monitor-inner-error">Invalid task ID.</div>');
        }

        $page = max(1, $request->getIntQuery('page', 1));
        $pageSize = max(1, min(SettingsRegistry::TASK_MONITOR_FILES_MAX_PAGE_SIZE, $request->getIntQuery('page_size', SettingsRegistry::TASK_MONITOR_FILES_PAGE_SIZE)));
        $query = trim($request->getStringQuery('q', ''));
        $tab = TaskMonitorTab::fromQuery($request->getStringQuery('tab', ''));

        // getById() reports a missing job as a failure Result, which ->log() above has
        // already logged, so bail before running the file and summary queries. Rendering
        // the full partial for an unknown job produces a false running state with a
        // spinner that waits for file results forever.
        $jobResult = $this->taskJobRepository->getById($id)->log($this->resultHandler, __METHOD__);
        if ($jobResult->isFailure()) {
            return Response::html('<div class="task-monitor-inner-error">Task not found.</div>');
        }
        $job = $jobResult->getValue();

        $definition = $this->taskRegistry->get($job->taskKey);
        $reportUnits = $this->reportUnits;
        $byUnit = $reportUnits !== null && $job->reportUnit->groupsFiles();
        // A batch run writes its list while it is still finding files, and the list is shown once
        // it is whole, so a count that is only how far the listing got is never read as the run's.
        // Only a running run that has not counted its files or started its work can still be
        // finding them, because a run sent back to the queue starts again at none done, so the pull
        // of a run that works its files reads no stage list, which the live updates keep current.
        $unfinished = JobLifecycle::isUnfinishedStatus($job->status);
        $sendsStages = !$unfinished || $request->getIntQuery('stages', 0) === 1;
        $stages = null;
        if ($sendsStages || $job->scopeFileCount < 1 || $job->percent < 1) {
            $stagesResult = $this->taskJobRepository->progressStages($id)->log($this->resultHandler, __METHOD__);
            $stages = $stagesResult->isSuccess() ? $stagesResult->getValue() : null;
        }
        $findingFiles = $stages !== null && BatchRunStages::stillFindingFiles($stages);
        // An ended run that was still finding its files keeps only the rows a first look worked
        // on, when it was a run that waited and looked again, so its list is read as any ended
        // run's, and the rows its listing wrote are already gone.
        $holdsListBack = $findingFiles && $unfinished;
        $followMediaFileId = !$byUnit && $request->getIntQuery('follow_live', 0) === 1 && JobLifecycle::isUnfinishedStatus($job->status)
            ? ($job->currentMediaFileId ?? 0)
            : 0;
        // A run that reports by season or title lists its units, each with the files of the units
        // the reader opened, which the pull names, so a live pull keeps them open.
        $units = [];
        if ($holdsListBack) {
            $filesResult = Result::successWithArray(['rows' => [], 'page' => 1, 'page_size' => $pageSize, 'total' => 0, 'total_pages' => 1], 'The run is still finding its files.', LogLevel::Debug);
        } elseif ($reportUnits !== null && $byUnit) {
            $filesResult = $reportUnits->unitPage($id, $page, $pageSize, $query, $tab)->log($this->resultHandler, __METHOD__);
            $units = $this->unitRows($job, $filesResult->isSuccess() ? $filesResult->getValue()['rows'] : [], self::openUnits($request->getStringQuery('open', '')), $definition?->getClassName() ?? '');
        } else {
            $filesResult = $this->taskFileHistoryRepository->getFileHistoryPageForJob($id, $page, $pageSize, $query, $tab, $followMediaFileId, $definition?->getClassName() ?? '', 0, self::keepsRelatedApart($definition))
                ->log($this->resultHandler, __METHOD__);
        }

        $filesPayload = $filesResult->isSuccess() ? $filesResult->getValue() : [];
        /** @var array<int, array<string, mixed>> $files */
        $files = !$byUnit && is_array($filesPayload['rows'] ?? null) ? $filesPayload['rows'] : [];
        $paging = [
            'page'        => Cast::toInt($filesPayload['page'] ?? $page),
            'page_size'   => Cast::toInt($filesPayload['page_size'] ?? $pageSize),
            'total'       => Cast::toInt($filesPayload['total'] ?? 0),
            'total_pages' => Cast::toInt($filesPayload['total_pages'] ?? 1),
            'q'           => $query,
        ];

        if ($holdsListBack) {
            $tabCounts = [];
            $noopsClearedDays = 0;
        } elseif ($byUnit) {
            $tabCounts = $this->unitTabCounts($job);
            $noopsClearedDays = 0;
        } else {
            $countsResult = $this->taskFileHistoryRepository->getTabCountsForJob($id, $definition?->getClassName() ?? '', self::keepsRelatedApart($definition))->log($this->resultHandler, __METHOD__);
            [$tabCounts, $noopsClearedDays] = $this->countsAfterRetention($job, $countsResult->isSuccess() ? $countsResult->getValue() : []);
        }

        // The failures box groups by cause, which only a run with failures pays for.
        $failureGroups = [];
        if (($tabCounts[TaskMonitorTab::Failed->value] ?? 0) > 0) {
            $groupsResult = $this->taskFileHistoryRepository->getFailureGroupsForJob($id)->log($this->resultHandler, __METHOD__);
            $failureGroups = $groupsResult->isSuccess() ? $groupsResult->getValue() : [];
        }

        $this->decorateRows($files, $job);
        // Only a rename can offer Undo, so the other tasks' pulls skip the lookups.
        $jobActions = in_array($this->taskRegistry->get($job->taskKey)?->getClassName(), RenameMoveList::TASK_CLASSES, true)
            ? $this->taskJobActionResolver->forJobs([$job])
            : TaskJobActions::none();

        // A finished run's Stages card is sent in its final states. A running one keeps the
        // rows the stage monitor updates live, unless the pull asks for the card, as the
        // browser's pull does while push is down and no live update reaches the card. The Run
        // card rides every pull with its retries.
        $sideStages = $sendsStages ? $stages : null;

        $renames = $this->seriesRenames($id, $job->taskKey);
        $realRunIds = $this->realRunIdsOf($job);
        [$foundOffer, $foundChoice] = $this->foundFilesOf($job, $realRunIds);
        $html = $this->viewRenderer->render('partials/task-monitor-files.php', [
            'jobId'         => $id,
            'job'           => $job,
            'files'         => $files,
            'units'         => $units,
            'paging'        => $paging,
            'tabCounts'     => $tabCounts,
            'failureGroups' => $failureGroups,
            'tab'           => $tab,
            'dryRun'        => $job->isDryRun(),
            'definition'    => TaskResultSnapshot::ofJob($job, $definition?->getResultSnapshot())->overDefinitionArray($definition?->toArray() ?? []),
            'startedAtIso'  => $this->startedAtIso($job),
            'finishedAtIso' => $this->finishedAtIso($job),
            'undoCount'     => $jobActions->undoRenameCount($id),
            'undoPruned'    => $jobActions->undoRenamePruned($id),
            'undoDetail'    => $jobActions->undoRenameDetail($id),
            'undoMoves'     => $jobActions->undoMoves($id),
            'seriesGroups'  => self::seriesGroups($renames),
            'renumbered'    => self::renumberedNote($renames),
            'undoLocks'     => $jobActions->undoLocks($id),
            'sideStages'    => $sideStages,
            'retryIds'      => $this->retryIdsOf($id),
            'ranAgainIds'   => $this->ranAgainIdsOf($id),
            'realRunIds'    => $realRunIds,
            'foundOffer'    => $foundOffer,
            'foundChoice'   => $foundChoice,
            'detailedWaits' => $jobActions->detailedMediaInfoWaits($id),
            'retriesDeferredItself' => in_array($job->taskKey, $this->taskRegistry->keysThatRetryDeferredFiles(), true),
            'scanSources'   => $this->scanSourcesOf([$job])[$job->id] ?? '',
            'noopsClearedDays' => $noopsClearedDays,
            'notReached'    => $this->notReachedOf($job),
            'canceledWhileWorking' => $this->canceledWhileWorkingOf($job),
            'findingFiles'  => $findingFiles,
        ]);

        return Response::html($html);
    }

    /** The lines the Run Task panel shows above a task's options because of the files chosen. */
    public function targetNotices(Request $request): Response
    {
        $definition = $this->taskRegistry->get($request->getStringQuery('task_key', ''));
        if ($definition === null || !$definition->hasTargetNotices()) {
            return ApiResponder::ok(['notices' => []]);
        }
        $notices = $this->targetNotices->of(
            $definition->getClassName(),
            Cast::toUniquePositiveIntList(Cast::toListFromJsonOrCsv($request->getQueryParam('file_ids', []))),
            Cast::toNonEmptyStringList(Cast::toListFromJsonOrCsv($request->getQueryParam('folders', []))),
        )->log($this->resultHandler, __METHOD__);

        return ApiResponder::ok(['notices' => $notices->isSuccess() ? $notices->getValue() : []]);
    }

    /** The files Tabularr finished after the run was stopped in the middle of a rename. */
    private function finishedAfter(int $jobId): ?FinishedAfterStop
    {
        $group = $this->taskResults->findGroupValues($jobId, StoppedRunRecord::GROUP_KEY)->log($this->resultHandler, __METHOD__);

        return $group->isSuccess() ? FinishedAfterStop::of($group->getValue()) : null;
    }

    /**
     * What a rename to an episode order kept of its series, empty for any other task's job.
     *
     * @return list<array{key: string, label: string, values: array<string, mixed>}>
     */
    private function seriesRenames(int $jobId, string $taskKey): array
    {
        if ($this->taskRegistry->get($taskKey)?->getClassName() !== RenameToEpisodeOrder::class) {
            return [];
        }
        $groups = $this->taskResults->groupsOf($jobId, SeriesRenameGroup::KEY_PREFIX, SeriesRenameGroup::SERVER_KEY)->log($this->resultHandler, __METHOD__);

        return $groups->isSuccess() ? $groups->getValue() : [];
    }

    /**
     * @param list<array{key: string, label: string, values: array<string, mixed>}> $groups
     * @return list<SeriesRenameGroup>
     */
    private static function seriesGroups(array $groups): array
    {
        $series = [];
        foreach ($groups as ['key' => $key, 'label' => $label, 'values' => $values]) {
            if ($key !== SeriesRenameGroup::SERVER_KEY) {
                $series[] = SeriesRenameGroup::fromGroup($key, $label, $values);
            }
        }

        return $series;
    }

    /** @param list<array{key: string, label: string, values: array<string, mixed>}> $groups */
    private static function renumberedNote(array $groups): ?RenumberedNote
    {
        $group = array_find($groups, static fn(array $group): bool => $group['key'] === SeriesRenameGroup::SERVER_KEY);

        return $group === null ? null : RenumberedNote::fromGroup($group['label'], $group['values']);
    }

    /**
     * The count of a season or title run's units behind each tab, from its unit rows, or from the
     * counts its job keeps once the rows are pruned.
     *
     * @return array<string, int>
     */
    private function unitTabCounts(TaskJob $job): array
    {
        $counts = $this->reportUnits?->tabCounts($job->id)->log($this->resultHandler, __METHOD__);
        $listed = $counts !== null && $counts->isSuccess() ? $counts->getValue() : [];

        return ($listed[TaskMonitorTab::All->value] ?? 0) > 0 ? $listed : $job->unitCounts->tabCounts();
    }

    /**
     * The ids of the unit rows the reader opened, from the pull's `open`, as "12,15".
     *
     * @return list<int>
     */
    private static function openUnits(string $open): array
    {
        $ids = array_map(Cast::toInt(...), explode(',', $open));

        return array_slice(array_values(array_unique(array_filter($ids, static fn(int $id): bool => $id > 0))), 0, SettingsRegistry::TASK_MONITOR_FILES_MAX_PAGE_SIZE);
    }

    /**
     * A page of unit rows with their decoded counts and report, and the files of each unit the
     * reader opened, decorated as the file rows of a file run are.
     *
     * @param list<array<string, mixed>> $rows
     * @param list<int> $open
     * @return list<array<string, mixed>>
     */
    private function unitRows(TaskJob $job, array $rows, array $open, string $taskClass): array
    {
        $units = [];
        foreach ($rows as $row) {
            $unitId = Cast::toInt($row['id'] ?? 0);
            $row['open'] = in_array($unitId, $open, true);
            $row['files'] = [];
            if ($row['open']) {
                $files = $this->taskFileHistoryRepository->getFileHistoryPageForJob($job->id, 1, SettingsRegistry::TASK_MONITOR_FILES_MAX_PAGE_SIZE, '', TaskMonitorTab::All, 0, $taskClass, $unitId)
                    ->log($this->resultHandler, __METHOD__);
                $fileRows = $files->isSuccess() ? $files->getValue()['rows'] : [];
                /** @var array<int, array<string, mixed>> $fileRows */
                $this->decorateRows($fileRows, $job);
                $row['files'] = $fileRows;
                $row['file_total'] = $files->isSuccess() ? Cast::toInt($files->getValue()['total'] ?? 0) : 0;
            }
            $units[] = $row;
        }

        return $units;
    }

    /**
     * The run's tab counts, read from the job's own counts for the files the no-op prune
     * cleared, with the days after which it cleared them, or 0 when it has not.
     *
     * @param array<string, int> $listed Keyed by TaskMonitorTab value.
     * @return array{array<string, int>, int}
     */
    private function countsAfterRetention(TaskJob $job, array $listed): array
    {
        if (!$this->taskResultRetention->noopsCleared($job, time())) {
            return [$listed, 0];
        }

        return [TaskResultRetention::countsAfterNoopPrune($job, $listed), $this->taskResultRetention->noopDays()];
    }

    /**
     * Whether the run's task is a Finder, whose files it recorded as context, such as a season
     * peer, the monitor counts and lists under their own tab rather than its not-match tab.
     */
    private static function keepsRelatedApart(?TaskDefinition $definition): bool
    {
        return $definition?->getResultSnapshot()->profile === TaskResultProfile::Finder;
    }

    /**
     * How many files a canceled run never reached, or seasons or titles in a run that reports by
     * them, which the progress band leaves out of what it counts as done and names on their own. Any
     * other run, and a failed read, count none, so no other monitor pays for the read.
     */
    private function notReachedOf(?TaskJob $job): int
    {
        if ($job === null || $job->status !== JobLifecycle::Canceled->value) {
            return 0;
        }
        if ($job->reportUnit->groupsFiles() && $this->reportUnits === null) {
            return 0;
        }
        $count = $job->reportUnit->groupsFiles() && $this->reportUnits !== null
            ? $this->reportUnits->notReachedCount($job->id)->log($this->resultHandler, __METHOD__)
            : $this->taskFileHistoryRepository->notReachedCountForJob($job->id)->log($this->resultHandler, __METHOD__);

        return $count->isSuccess() ? $count->getValue() : 0;
    }

    /**
     * How many files a canceled run was working on when it was canceled, or seasons or titles in a
     * run that reports by them, which the progress band leaves out of what it counts as done and
     * names apart from those the run never reached. Any other run, and a failed read, count none.
     */
    private function canceledWhileWorkingOf(?TaskJob $job): int
    {
        if ($job === null || $job->status !== JobLifecycle::Canceled->value) {
            return 0;
        }
        if ($job->reportUnit->groupsFiles() && $this->reportUnits === null) {
            return 0;
        }
        $count = $job->reportUnit->groupsFiles() && $this->reportUnits !== null
            ? $this->reportUnits->canceledWhileWorkingCount($job->id)->log($this->resultHandler, __METHOD__)
            : $this->taskFileHistoryRepository->canceledWhileWorkingCountForJob($job->id)->log($this->resultHandler, __METHOD__);

        return $count->isSuccess() ? $count->getValue() : 0;
    }

    /**
     * The retries of one run, newest first, for the monitor's Run card. A failed read lists
     * none.
     *
     * @return list<int>
     */
    private function retryIdsOf(int $jobId): array
    {
        $result = $this->taskJobRepository->retryIdsFor([$jobId])->log($this->resultHandler, __METHOD__);

        return $result->isSuccess() ? ($result->getValue()[$jobId] ?? []) : [];
    }

    /**
     * The retries of a run that Run Again started, which its Run card lists under "Ran again as",
     * or none.
     *
     * @return list<int>
     */
    private function ranAgainIdsOf(int $jobId): array
    {
        $result = $this->taskJobRepository->ranAgainIdsFor([$jobId])->log($this->resultHandler, __METHOD__);

        return $result->isSuccess() ? $result->getValue() : [];
    }

    /**
     * What a finished dry run offers as Run for Real on the files it found, and, while a person
     * can still choose them, the rows they left out, which the list's check boxes draw cleared.
     * Any other run, and a dry run whose list the task history cleared, offers no check boxes.
     *
     * @param list<int> $realRunIds
     * @return array{?FoundFilesOffer, ?FoundFilesChoice}
     */
    private function foundFilesOf(?TaskJob $job, array $realRunIds): array
    {
        if ($job === null || $this->dryRunFoundFiles === null) {
            return [null, null];
        }
        $offer = $this->dryRunFoundFiles->offerFor($job, $realRunIds !== [], time());
        if ($offer === null || $offer->clearedDays > 0) {
            return [$offer, null];
        }

        return [$offer, FoundFilesChoice::of($job->id, $this->dryRunFoundFiles->leftOutOf($job))];
    }

    /**
     * The real runs of a dry run that Run for Real stopped or that finished, newest first, which
     * its footer opens in place of Run for Real. Any other run, and a failed read, list none, so
     * no other monitor pays for the read.
     *
     * @return list<int>
     */
    private function realRunIdsOf(?TaskJob $job): array
    {
        if ($job === null || !$job->isDryRun() || !in_array($job->status, ['canceled', 'completed', 'completed_with_errors'], true)) {
            return [];
        }
        $result = $this->taskJobRepository->realRunIdsOf($job->id)->log($this->resultHandler, __METHOD__);

        return $result->isSuccess() ? $result->getValue() : [];
    }

    /**
     * The sources of each unfinished scan that later launches joined, as {@see ScanSources::line()}
     * words them, keyed by job id. A running scan gets the sources of the queued scans it takes in.
     * A scan one launch queued has no line.
     *
     * @param list<TaskJob> $jobs
     * @return array<int, string>
     */
    private function scanSourcesOf(array $jobs, ?RunningScanIntake $intake = null): array
    {
        $unfinished = [];
        foreach ($jobs as $job) {
            if (JobLifecycle::isUnfinishedStatus($job->status)) {
                $unfinished[$job->id] = $job;
            }
        }
        $lines = [];
        foreach ($unfinished as $job) {
            $takenIn = $intake?->queuedJobsOf($job->id) ?? [];
            if ($takenIn === []) {
                $line = ScanSources::line($job, $job->scanRequests());
            } else {
                $counts = [];
                foreach ($takenIn as $queuedId) {
                    $queued = $unfinished[$queuedId] ?? null;
                    foreach ($queued === null ? [] : ScanSources::counts($queued, $queued->scanRequests()) as $source => $launches) {
                        $counts[$source] = ($counts[$source] ?? 0) + $launches;
                    }
                }
                $line = ScanSources::words($counts, ScanSources::THOSE_FOLDERS);
            }
            if ($line !== '') {
                $lines[$job->id] = $line;
            }
        }

        return $lines;
    }

    /**
     * Adds what each row's view needs beyond its columns: its decoded report, trash entries
     * and outputs, whether it has a log, and its file-type icon.
     *
     * @param array<int, array<string, mixed>> $files
     */
    private function decorateRows(array &$files, ?TaskJob $job = null): void
    {
        $copies = $job === null ? StagedCopyNames::none() : $this->stagedCopyNames([$job]);
        $fileIds = array_values(array_filter(
            array_map(static fn(array $f): int => Cast::toInt($f['id'] ?? 0), $files),
            static fn(int $fid): bool => $fid > 0,
        ));
        $idsWithLogs = [];
        if ($fileIds !== []) {
            $logsResult = $this->taskLogRepository->getFileHistoryIdsWithLogs($fileIds);
            if ($logsResult->isSuccess()) {
                $idsWithLogs = array_flip($logsResult->getValue());
            }
        }

        $fileIconMap = $this->fileIconService->buildExtensionMap();
        $friendlyLabels = $this->webSettings->bool('ui.mediainfo_friendly_labels');
        foreach ($files as &$file) {
            $decoded = TaskMonitorRowData::fromRow($file)->log($this->resultHandler, __METHOD__);
            if ($decoded->isSuccess()) {
                $file = $decoded->getValue();
            }
            // The report keeps MediaInfo's formats, and the row shows the media table's names for them.
            if (($file['report'] ?? null) instanceof FileReport) {
                $file['report'] = ReportFormatNames::shown($file['report'], $friendlyLabels);
            }
            $file['has_file_log'] = isset($idsWithLogs[Cast::toInt($file['id'] ?? 0)]);
            // File History's own check, so the monitor's Restore is enabled only where its
            // job can write the record back, and otherwise names why not.
            if (Cast::toInt($file['has_track_revert'] ?? 0) === 1) {
                $file['track_revert_refusal'] = $this->trackPropertyReverter
                    ->check(Cast::toInt($file['media_file_id'] ?? 0))->blocker() ?? '';
            }

            // A copy of a video that waits in Staged Files is named by the video, and its path line
            // says where the copy waits, because the copy's own name is one Tabularr gave it.
            $copyVideo = $job === null ? null : $copies->videoOf($job->id, Cast::toString($file['file_path'] ?? ''));
            if ($copyVideo !== null && Cast::toInt($file['media_file_id'] ?? 0) < 1) {
                $file['filename'] = basename(PathNormalizer::toUnix($copyVideo));
                $file['staged_copy_label'] = StagedCopyNames::labelFor($copyVideo);
            }

            $fileExt = strtolower(trim(Cast::toString($file['file_extension'] ?? '')));
            if ($fileExt === '') {
                $filePath = Cast::toString($file['file_path'] ?? '');
                if ($filePath !== '') {
                    $fileExt = strtolower(Cast::toString(FileExtension::of($filePath)));
                }
            }
            $file['file_icon_html'] = $this->fileIconService->renderIconHtml(
                $this->fileIconService->resolveIconSpec($fileExt, $fileIconMap),
            );
        }
        unset($file);
    }

    /**
     * The job's start as an explicit-UTC ISO string, or '' when it has not started.
     *
     * The database stores instants as naive UTC, which Date.parse() in the browser reads
     * as local time and would skew the client-side estimate by the viewer's UTC offset.
     * Machine-facing output uses gmdate(DATE_ATOM), and it lives here rather than in a view
     * because DateDisplayMustUseFormatterRule forbids date functions in App\Web\Views.
     */
    private function startedAtIso(?TaskJob $job): string
    {
        if ($job === null || $job->startedAt === null || $job->startedAt === '') {
            return '';
        }
        $startedTs = DbClock::parse($job->startedAt);

        return $startedTs !== null ? gmdate(DATE_ATOM, $startedTs) : '';
    }

    /** The job's finish as an explicit UTC instant for the monitor's duration. */
    private function finishedAtIso(?TaskJob $job): string
    {
        if ($job === null || $job->finishedAt === null || $job->finishedAt === '') {
            return '';
        }
        $finishedTs = DbClock::parse($job->finishedAt);

        return $finishedTs !== null ? gmdate(DATE_ATOM, $finishedTs) : '';
    }

    /**
     * GET /partials/task-monitor/{jobId}/row/{mediaFileId}
     * Returns a single <tr> partial for one file row.
     * Triggered by Mercure task.file.updated events for per-row swaps.
     *
     * The row carries the result badge, the Actions column, the trash-preview buttons and
     * the trash sub-file indicators, matching the rows the full-page
     * task-monitor-files.php refresh produces.
     */
    public function taskMonitorRowPartial(Request $request): Response
    {
        $jobId = $request->getIntRoute('jobId', 0);
        $mediaFileId = $request->getIntRoute('mediaFileId', 0);
        if ($jobId < 1 || $mediaFileId < 1) {
            return Response::html('');
        }

        $rowResult = $this->taskFileHistoryRepository->getLatestFileHistoryForJobAndMediaFile($jobId, $mediaFileId)
            ->log($this->resultHandler, __METHOD__);
        if ($rowResult->isFailure()) {
            return Response::html('');
        }
        $row = $rowResult->getValue();
        if ($row === []) {
            return Response::html('');
        }

        // Load task definition so the row knows whether to show Diff / Rollback.
        $jobResult = $this->taskJobRepository->getById($jobId)->log($this->resultHandler, __METHOD__);
        $job = $jobResult->isSuccess() ? $jobResult->getValue() : null;

        // The same decoration the page's rows get, so a live row matches a pulled one.
        /** @var array<string, mixed> $row */
        $rows = [$row];
        $this->decorateRows($rows, $job);
        $row = $rows[0];
        $inFlightMediaFileId = $job !== null && JobLifecycle::isUnfinishedStatus($job->status) ? $job->currentMediaFileId ?? 0 : 0;
        $definition = $this->taskRegistry->get($job->taskKey ?? '');
        $definitionArray = $definition?->toArray() ?? [];
        if ($job !== null) {
            $definitionArray = TaskResultSnapshot::ofJob($job, $definition?->getResultSnapshot())->overDefinitionArray($definitionArray);
        }

        $html = $this->viewRenderer->render('partials/task-monitor-row.php', [
            'row'        => $row,
            'jobId'      => $jobId,
            'inFlightMediaFileId' => $inFlightMediaFileId,
            'definition' => $definitionArray,
            'foundChoice' => $this->foundFilesOf($job, $this->realRunIdsOf($job))[1],
        ]);

        return Response::html($html);
    }

    /**
     * GET /partials/task-paths/{id}[?expanded=1]
     *
     * Both halves of the dashboard's path disclosure: `expanded=1` returns the
     * target paths beyond the 3-path preview plus a "Show Fewer Paths" control;
     * without it, the collapsed "Show All paths (N more)" control. Each response
     * replaces the whole `.td-path-extra` container, so the toggle works in both
     * directions instead of the expand being a one-way swap.
     */
    public function taskPathsPartial(Request $request): Response
    {
        $id = $request->getRouteId() ?? 0;
        if ($id < 1) {
            return Response::html('');
        }

        $jobResult = $this->taskJobRepository->getById($id)->log($this->resultHandler, __METHOD__);
        if ($jobResult->isFailure()) {
            return Response::html('');
        }

        $html = $this->viewRenderer->render('partials/task-paths-more.php', [
            'pathsJobId'    => $id,
            'pathsExpanded' => $request->getStringInput('expanded') === '1',
            'paths'         => array_slice($jobResult->getValue()->targetPaths, 3),
            'stagedCopyNames' => $this->stagedCopyNames([$jobResult->getValue()]),
        ]);

        return Response::html($html);
    }

    // Helpers

    private function sidebarTruncate(string $str, int $max): string
    {
        return mb_strlen($str) > $max ? mb_substr($str, 0, $max) . '…' : $str;
    }

    private function sidebarTruncateTail(string $str, int $max): string
    {
        return mb_strlen($str) > $max ? '…' . mb_substr($str, -$max) : $str;
    }
}
