<?php

declare(strict_types=1);

namespace App\Web\Controllers;

use App\Config\SettingsRegistry;
use App\Core\Background\WorkPauseReason;
use App\Core\Http\RequestJson;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Models\ResultStatus;
use App\Core\Utils\Cast;
use App\Core\Utils\Json;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Library\Files\MediaFileRepository;
use App\Library\Libraries\LibraryRepository;
use App\Realtime\Mercure\Events\TaskJobsMutatedEvent;
use App\Realtime\Mercure\MercurePublisher;
use App\Realtime\Mercure\MercureSettings;
use App\Realtime\Mercure\MercureTopics;
use App\Tasks\Execution\DryRunFoundFiles;
use App\Tasks\Execution\EditDryRunOptions;
use App\Tasks\Execution\Models\TaskPreset;
use App\Tasks\Execution\TaskFirstScanGate;
use App\Tasks\Execution\TaskHandler;
use App\Tasks\Execution\TaskLifecycleService;
use App\Tasks\Execution\TaskPresetEditor;
use App\Tasks\Execution\TaskPresetRepository;
use App\Tasks\Execution\TaskPresetTransfer;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Jobs\JobFolderProgressRepository;
use App\Tasks\Jobs\ReviewSource;
use App\Tasks\Jobs\TaskDashboardKind;
use App\Tasks\Jobs\TaskJobRepository;
use App\Tasks\Staging\StagedOutputNotifier;
use App\Tasks\System\ViewExport\ViewCsvFile;
use App\Tasks\System\ViewExport\ViewCsvFileSweeper;
use App\Tasks\User\Convert\EditTracks;
use App\Tasks\User\Rename\RenameUndoLauncher;
use App\Web\Config\AppDestination;
use App\Web\Http\ApiResponder;
use App\Web\Http\Request;
use App\Web\Http\Response;
use App\Web\Models\TaskDashboardDateRange;
use App\Web\Presenters\StatusCallout;
use App\Web\Presenters\TaskDefinitionPresenter;
use App\Web\Runtime\SaveDuringCompactionGate;
use App\Web\Security\CsrfService;
use App\Web\Services\ExportedViewFiles;
use App\Web\Services\PinnedTasks\PinnedTaskService;
use App\Web\Services\TaskHistoryFilterResolver;
use App\Web\Templating\ViewRenderer;

class TasksController
{
    public function __construct(
        private readonly TaskHandler          $taskHandler,
        private readonly TaskLifecycleService $taskLifecycleService,
        private readonly TaskJobRepository    $taskJobRepository,
        private readonly TaskPresetRepository $taskPresetRepository,
        private readonly TaskRegistry         $taskRegistry,
        private readonly TaskDefinitionPresenter $taskDefinitionPresenter,
        private readonly ResultHandler        $resultHandler,
        private readonly CsrfService          $csrfService,
        private readonly ViewRenderer         $viewRenderer,
        private readonly LibraryRepository    $libraryRepository,
        private readonly LoggerInterface       $logger,
        private readonly MercurePublisher     $mercurePublisher,
        private readonly MercureSettings      $mercureSettings,
        private readonly PinnedTaskService    $pinnedTaskService,
        private readonly RenameUndoLauncher   $renameUndoLauncher,
        private readonly TaskHistoryFilterResolver $taskHistoryFilterResolver,
        private readonly JobFolderProgressRepository $jobFolderProgressRepository,
        private readonly TaskPresetEditor $taskPresetEditor,
        private readonly TaskPresetTransfer   $taskPresetTransfer,
        private readonly ExportedViewFiles    $exportedViewFiles,
        private readonly MediaFileRepository  $mediaFileRepository,
        private readonly ViewCsvFileSweeper   $viewCsvFileSweeper,
        private readonly EditDryRunOptions    $editDryRunOptions,
        private readonly StagedOutputNotifier $stagedOutputNotifier,
        private readonly ?DryRunFoundFiles    $dryRunFoundFiles = null,
    ) {}

    public function dashboard(Request $request): Response
    {
        $mercureUrl = $this->mercureSettings->subscribeUrl([MercureTopics::tasks(), MercureTopics::mem()]);

        $definitions = $this->taskDefinitionPresenter->pageSummaries($this->taskRegistry);

        $body = $this->viewRenderer->render('pages/tasks/dashboard.php', [
            'mercureUrl'      => $mercureUrl,
            'taskDefinitions' => $definitions,
            'pinnedTasks'     => $this->pinnedTaskService->current()->toArray(),
            'csrfToken'       => $this->csrfService->ensureSessionToken(),
            'dashboardStatus' => strtolower(trim($request->getStringInput('status'))),
            'dashboardJobId'  => max(0, $request->getIntInput('job', 0)),
            'dashboardRange'  => TaskDashboardDateRange::tryFrom(strtolower(trim($request->getStringInput('date_range')))),
            'dashboardKind'   => TaskDashboardKind::tryFrom(strtolower(trim($request->getStringInput('kind')))),
        ]);

        $html = $this->viewRenderer->render('layout.php', [
            'pageTitle'      => AppDestination::Tasks->label(),
            'contentHtml'        => $body,
            'activeNav'      => 'dashboard',
            'topSearchValue' => '',
            'csrfToken'      => $this->csrfService->ensureSessionToken(),
            'mercureUrl'     => $mercureUrl,
        ]);

        return Response::html($html);
    }

    /**
     * Sets the status of stuck runs by hand, to completed, failed or canceled. A finished run
     * and a run whose worker may be alive are left as they are, and the reply counts both.
     * The runs are the ids in `job_ids`, or every run the filter matches with `scope=matching`.
     * The new status is `set_status`, because `status` is the filter's own field.
     */
    public function bulkSetStatus(Request $request): Response
    {
        $idsResult = $this->requestedJobIds($request)->log($this->resultHandler, __METHOD__);
        if ($idsResult->isFailure()) {
            return $this->refuseJobIds($idsResult, 'bulkSetStatus');
        }
        $jobIds = $idsResult->getValue();
        $status = strtolower(trim($request->getStringInput('set_status')));

        $result = $this->taskJobRepository->bulkSetStatus($jobIds, $status)->log($this->resultHandler, __METHOD__);
        if ($result->isFailure()) {
            $this->logger->notice('bulkSetStatus failed error=' . $result->getMessage(), LogCategory::forClass(self::class));
            return Response::json(['ok' => false, 'error' => ReaderMessage::of($result)], 400);
        }

        // Tell every open dashboard, rather than the tab that clicked, that these rows
        // changed underneath it.
        $counts = $result->getValue();
        if ($counts['changed'] > 0) {
            $this->mercurePublisher->publishJobsMutated(TaskJobsMutatedEvent::statusSet($counts['changed'], $status))
                ->log($this->resultHandler, __METHOD__);
            $this->stagedOutputNotifier->runsEnded($jobIds);
        }

        return Response::json(['ok' => true, 'data' => $counts]);
    }

    /**
     * Permanently deletes history runs and their run data, named by `job_ids` or, with
     * `scope=matching`, every run the filter matches. A run that still holds staged output is
     * kept and counted under `kept`, and a queued or running run under `active`. The file a
     * deleted Export Table View as CSV run saved is deleted with it.
     */
    public function bulkDelete(Request $request): Response
    {
        $idsResult = $this->requestedJobIds($request)->log($this->resultHandler, __METHOD__);
        if ($idsResult->isFailure()) {
            return $this->refuseJobIds($idsResult, 'bulkDelete');
        }
        $jobIds = $idsResult->getValue();

        $result = $this->taskJobRepository->bulkDelete($jobIds)->log($this->resultHandler, __METHOD__);
        if ($result->isFailure()) {
            $this->logger->notice('bulkDelete failed error=' . $result->getMessage(), LogCategory::forClass(self::class));
            return Response::json(['ok' => false, 'error' => ReaderMessage::of($result)], 400);
        }

        $counts = $result->getValue();
        if ($counts['deleted'] > 0) {
            $this->viewCsvFileSweeper->removeFilesOfGoneRuns()->log($this->resultHandler, __METHOD__);
            $this->mercurePublisher->publishJobsMutated(TaskJobsMutatedEvent::deleted($counts['deleted']))
                ->log($this->resultHandler, __METHOD__);
        }

        return Response::json(['ok' => true, 'data' => $counts]);
    }

    /**
     * Marks failed runs reviewed, or clears the mark, on the runs named by `job_ids` or, with
     * `scope=matching`, on every run the history filter fields match. `reviewed` is 1 or 0.
     * Runs the mark does not apply to are left alone and the reply counts the ones changed.
     */
    public function bulkReview(Request $request): Response
    {
        $reviewedInput = trim($request->getStringInput('reviewed'));
        if ($reviewedInput !== '0' && $reviewedInput !== '1') {
            $this->logger->notice('bulkReview invalid reviewed value=' . $reviewedInput, LogCategory::forClass(self::class));
            return Response::json(['ok' => false, 'error' => 'Say whether the runs are reviewed.'], 400);
        }
        $reviewed = $reviewedInput === '1';

        $idsResult = $this->requestedJobIds($request)->log($this->resultHandler, __METHOD__);
        if ($idsResult->isFailure()) {
            return $this->refuseJobIds($idsResult, 'bulkReview');
        }
        $jobIds = $idsResult->getValue();

        $result = $this->taskJobRepository->setReviewed($jobIds, $reviewed, ReviewSource::Manual)
            ->log($this->resultHandler, __METHOD__);
        if ($result->isFailure()) {
            $this->logger->error('bulkReview failed error=' . $result->getMessage(), LogCategory::forClass(self::class));
            return Response::json(['ok' => false, 'error' => ReaderMessage::of($result)], 500);
        }

        $changed = $result->getValue();
        if ($changed > 0) {
            $this->mercurePublisher->publishJobsMutated(TaskJobsMutatedEvent::reviewed($changed, $reviewed))
                ->log($this->resultHandler, __METHOD__);
        }

        return Response::json(['ok' => true, 'data' => ['changed' => $changed, 'requested' => count($jobIds)]]);
    }

    /**
     * The runs a bulk action names. With `scope=matching` they are every run the history
     * filter fields match, resolved as the list resolves them. Otherwise they are the positive
     * ids in `job_ids`, or in the older `ids`, and an empty list is an invalid argument.
     *
     * @return Result<list<int>>
     */
    private function requestedJobIds(Request $request): Result
    {
        if ($request->getStringInput('scope') === 'matching') {
            return $this->taskJobRepository->historyJobIds($this->taskHistoryFilterResolver->resolve($request));
        }

        $rawIds = $request->getBodyParam('job_ids', $request->getBodyParam('ids', []));
        $jobIds = array_values(array_filter(
            array_map(static fn($v): int => Cast::toInt($v), (array) $rawIds),
            static fn(int $id): bool => $id > 0,
        ));
        if ($jobIds === []) {
            return Result::invalidArgumentFailure('No runs selected.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }

        return Result::successWithArray($jobIds, 'Bulk runs read.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The reply to a bulk request whose runs could not be read: a 400 for an empty selection,
     * and a 500 when the matching runs could not be resolved.
     *
     * @param Result<list<int>> $idsResult
     */
    private function refuseJobIds(Result $idsResult, string $action): Response
    {
        if ($idsResult->isInvalidArgumentFailure()) {
            $this->logger->notice($action . ' no job IDs', LogCategory::forClass(self::class));
            return Response::json(['ok' => false, 'error' => ReaderMessage::of($idsResult)], 400);
        }

        $this->logger->error($action . ' could not resolve the matching runs error=' . $idsResult->getMessage(), LogCategory::forClass(self::class));
        return Response::json(['ok' => false, 'error' => ReaderMessage::of($idsResult)], 500);
    }

    public function launch(Request $request): Response
    {
        $rawPresetIds = $request->getInputParam('preset_ids', []);
        $presetIds = [];
        foreach (is_array($rawPresetIds) ? $rawPresetIds : ($rawPresetIds === null ? [] : [$rawPresetIds]) as $rawPresetId) {
            $presetId = Cast::toInt($rawPresetId, 0);
            if ($presetId > 0 && !in_array($presetId, $presetIds, true)) {
                $presetIds[] = $presetId;
            }
        }
        $input = [
            'preset_ids'     => $presetIds,
            'task_key'        => $request->getInputParam('task_key'),
            'media_file_id'  => $request->getInputParam('media_file_id'),
            'media_file_ids' => array_values(array_filter(
                array_map(static fn($v): int => Cast::toInt($v), (array) $request->getBodyParam('media_file_ids', [])),
                static fn(int $i): bool => $i > 0,
            )),
            'target_paths'   => array_values(array_unique(array_merge(
                $this->normalizeTargetPathsInput($request->getBodyParam('target_paths', [])),
                $this->normalizeTargetPathsInput($request->getBodyParam('folder_paths', [])),
            ))),
            'trigger_source' => $request->getInputParam('trigger_source', 'manual'),
            // A person in the app launched it, whatever label the request names.
            'origin'         => 'manual',
            'options'        => $request->getBodyParam('options', $request->getBodyParam('config', [])),
            // A person launched this, so a library whose first scan has not finished answers
            // with a notice first, and Run Anyway posts the launch again acknowledged.
            TaskFirstScanGate::NOTICE_INPUT       => true,
            TaskFirstScanGate::ACKNOWLEDGED_INPUT => Cast::toBool($request->getBodyParam(TaskFirstScanGate::ACKNOWLEDGED_INPUT, false)),
        ];

        $result = $this->taskHandler->launch($input)->asAnswer()->log($this->resultHandler, __METHOD__);
        if ($result->isFailureOrNoOp()) {
            // A notice, because the Result logged above is the refusal's one Events row.
            $this->logger->notice(sprintf('launch failed error=%s status=%s', $result->getMessage(), $result->getStatus() === ResultStatus::NoOp ? 'skipped' : 'failed'), LogCategory::forClass(self::class));
            return Response::json([
                'ok'     => false,
                'status' => $result->getStatus() === ResultStatus::NoOp ? 'skipped' : 'failed',
                'error'  => ReaderMessage::of($result),
            ], 400);
        }

        return Response::json([
            'ok'   => true,
            'data' => $result->getValue(),
        ]);
    }

    public function getOne(Request $request): Response
    {
        $id = $request->getRouteId() ?? 0;
        if ($id < 1) {
            $this->logger->notice('getOne invalid task ID', LogCategory::forClass(self::class));
            return Response::json(['ok' => false, 'error' => 'Invalid task ID'], 400);
        }

        $jobResult = $this->taskJobRepository->getById($id)->log($this->resultHandler, __METHOD__);
        if ($jobResult->isFailure()) {
            $this->logger->notice('getOne job not found id=' . $id . ' error=' . $jobResult->getMessage(), LogCategory::forClass(self::class));
            return Response::json(['ok' => false, 'error' => ReaderMessage::of($jobResult)], 404);
        }

        $job = $jobResult->getValue();

        return Response::json([
            'ok'   => true,
            'data' => [
                'job' => $job,
            ],
        ]);
    }

    /**
     * GET /ui/tasks/{id}/paths
     *
     * A run's target paths for the Copy submenu of its row's menu, each marked a file or a
     * folder, so Folder Path copies a file's folder and a folder itself.
     */
    public function paths(Request $request): Response
    {
        $id = $request->getRouteId() ?? 0;
        if ($id < 1) {
            $this->logger->notice('paths invalid task ID', LogCategory::forClass(self::class));
            return Response::json(['ok' => false, 'error' => 'Invalid task ID'], 400);
        }

        $jobResult = $this->taskJobRepository->getById($id)->log($this->resultHandler, __METHOD__);
        if ($jobResult->isFailure()) {
            return Response::json(['ok' => false, 'error' => ReaderMessage::of($jobResult)], 404);
        }

        $targets = $jobResult->getValue()->targetPaths;
        $filesResult = $this->mediaFileRepository->findRecordedFilePaths($targets)->log($this->resultHandler, __METHOD__);
        if ($filesResult->isFailure()) {
            return Response::json(['ok' => false, 'error' => ReaderMessage::of($filesResult)], 500);
        }
        $files = array_flip($filesResult->getValue());

        return Response::json([
            'ok'   => true,
            'data' => [
                'paths' => array_map(
                    static fn(string $path): array => ['path' => $path, 'folder' => !isset($files[$path])],
                    $targets,
                ),
            ],
        ]);
    }

    /**
     * A run's task total in each folder row the media table draws, for the folder's header.
     * The body names the folders' paths and whether each counts its subfolders, as a tree row
     * does.
     */
    public function folderTotals(Request $request): Response
    {
        $id = $request->getRouteId();
        if ($id === null) {
            $this->logger->notice('folderTotals invalid task ID', LogCategory::forClass(self::class));
            return Response::json(['ok' => false, 'error' => 'Invalid task ID'], 400);
        }

        $folders = array_values(array_unique(array_filter(
            array_map(static fn(mixed $v): string => Cast::toString($v), (array) $request->getBodyParam('folders', [])),
            static fn(string $path): bool => $path !== '',
        )));
        if (count($folders) > SettingsRegistry::FOLDER_TASK_TOTAL_MAX_FOLDERS) {
            $this->logger->notice('folderTotals refused ' . count($folders) . ' folders', LogCategory::forClass(self::class));
            return Response::json(['ok' => false, 'error' => 'Too many folders.'], 422);
        }

        $totalsResult = $this->jobFolderProgressRepository
            ->folderTotals($id, $folders, Cast::toBool($request->getBodyParam('subtree', false)))
            ->log($this->resultHandler, __METHOD__);
        if ($totalsResult->isFailure()) {
            return Response::json(['ok' => false, 'error' => ReaderMessage::of($totalsResult)], $totalsResult->isFileNotFoundFailure() ? 404 : 500);
        }

        $totals = $totalsResult->getValue();

        return Response::json([
            'ok'   => true,
            'data' => [
                'task_label'  => $this->taskRegistry->labelFor($totals->taskKey),
                'active'      => $totals->active,
                'too_large'   => $totals->tooLarge,
                'holds_files' => $totals->holdsFiles,
                'folders'     => (object) $totals->byFolder,
            ],
        ]);
    }

    public function list(Request $request): Response
    {
        $status = trim($request->getStringQuery('status'));
        $triggerSource = trim($request->getStringQuery('trigger_source'));
        $limit = max((int) $request->getIntQuery('limit', 50), 1);
        $includeMeta = $request->getBoolQuery('include_meta', true);

        $jobsResult = $this->taskJobRepository->listJobs(
            $status !== '' ? $status : null,
            $limit,
            $triggerSource !== '' ? $triggerSource : null,
        )->log($this->resultHandler, __METHOD__);
        $presets = [];
        $statusSummary = [];
        $libraries = [];

        if ($includeMeta) {
            $presetsResult = $this->taskPresetRepository->listAll()->log($this->resultHandler, __METHOD__);
            $statusSummaryResult = $this->taskJobRepository->summarizeByStatus($triggerSource !== '' ? $triggerSource : null)->log($this->resultHandler, __METHOD__);
            $librariesResult = $this->libraryRepository->listLibraries()->log($this->resultHandler, __METHOD__);

            $presets = $presetsResult->isSuccess() ? $presetsResult->getValue() : [];
            $statusSummary = $statusSummaryResult->isSuccess() ? $statusSummaryResult->getValue() : [];
            $libraries = $librariesResult->isSuccess() ? $librariesResult->getValue() : [];
        }

        $definitions = array_values(array_map(static fn($def) => $def->toArray(), $this->taskRegistry->all()));

        if ($jobsResult->isFailure()) {
            $this->logger->warning('list jobs query failed error=' . $jobsResult->getMessage(), LogCategory::forClass(self::class));
            return Response::json(['ok' => false, 'error' => ReaderMessage::of($jobsResult)], 500);
        }

        return Response::json([
            'ok'   => true,
            'data' => [
                'jobs'           => $jobsResult->getValue(),
                'status_summary' => $statusSummary,
                'presets'        => $presets,
                'definitions'    => $definitions,
                'libraries'      => $libraries,
            ],
        ]);
    }

    public function listPresets(Request $request): Response
    {
        $taskKeyFilter = trim($request->getStringQuery('task_key'));
        $presetsResult = $this->taskPresetRepository->listAll()->log($this->resultHandler, __METHOD__);
        $librariesResult = $this->libraryRepository->listLibraries()->log($this->resultHandler, __METHOD__);
        if ($presetsResult->isFailure()) {
            $this->logger->warning('listPresets presets query failed error=' . $presetsResult->getMessage(), LogCategory::forClass(self::class));
            return Response::json(['ok' => false, 'error' => ReaderMessage::of($presetsResult)], 500);
        }

        /** @var list<TaskPreset> $allPresets */
        $allPresets = $presetsResult->getValue();
        $presets = $taskKeyFilter !== ''
            ? array_values(array_filter($allPresets, static fn(TaskPreset $p): bool => $p->taskKey === $taskKeyFilter))
            : $allPresets;

        return Response::json([
            'ok'   => true,
            'data' => [
                'presets'     => $presets,
                'definitions' => array_values(array_map(static fn($def) => $def->toArray(), $this->taskRegistry->all())),
                'libraries'   => $librariesResult->isSuccess()
                    ? $librariesResult->getValue()
                    : [],
            ],
        ]);
    }

    public function createPreset(Request $request): Response
    {
        $taskKey = trim($request->getStringInput('task_key'));
        $rawOptions = $request->getBodyParam('options', null);
        $createResult = $this->taskPresetEditor->create(
            $taskKey,
            $request->getStringInputOrNull('preset_name') ?? '',
            $request->getStringInputOrNull('description') ?? '',
            is_array($rawOptions) ? $rawOptions : null,
        )->log($this->resultHandler, __METHOD__);
        if ($createResult->isFailure()) {
            // A taken name is the user's refusal, which the dialog shows, so it logs at notice.
            $this->logRefusal($createResult, 'createPreset create failed taskKey=' . $taskKey . ' error=' . ReaderMessage::of($createResult));
            return Response::json(['ok' => false, 'error' => ReaderMessage::of($createResult)], 400);
        }

        return Response::json(['ok' => true, 'data' => ['preset_id' => $createResult->getValue()]]);
    }

    public function deletePreset(Request $request): Response
    {
        $presetId = $request->getIntInputOrNull('preset_id') ?? 0;
        if ($presetId < 1) {
            $this->logger->notice('deletePreset preset_id required', LogCategory::forClass(self::class));
            return Response::json(['ok' => false, 'error' => 'preset_id is required'], 400);
        }

        $deleteResult = $this->taskPresetRepository->deletePreset($presetId)->log($this->resultHandler, __METHOD__);
        if ($deleteResult->isFailureOrNoOp()) {
            // A preset in use or already gone is the user's refusal, which the dialog shows.
            $line = 'deletePreset delete failed presetId=' . $presetId . ' error=' . ReaderMessage::of($deleteResult);
            if ($deleteResult->isInvalidArgumentFailure() || $deleteResult->isFileNotFoundFailure()) {
                $this->logger->notice($line, LogCategory::forClass(self::class));
            } else {
                $this->logger->warning($line, LogCategory::forClass(self::class));
            }
            return Response::json(['ok' => false, 'error' => ReaderMessage::of($deleteResult)], 400);
        }

        return Response::json(['ok' => true]);
    }

    /**
     * Copies a preset under the first free "(Copy)" name, keeping its task and options. An
     * Edit Tracks preset is copied by its recipe builder, which gives the copy new rule ids.
     */
    public function duplicatePreset(Request $request): Response
    {
        $presetId = $request->getIntInputOrNull('preset_id') ?? 0;
        $loaded = $presetId > 0 ? $this->taskPresetRepository->getById($presetId)->log($this->resultHandler, __METHOD__) : null;
        if ($loaded === null || $loaded->isFailure()) {
            $this->logger->notice('duplicatePreset preset not found presetId=' . $presetId, LogCategory::forClass(self::class));
            return Response::json(['ok' => false, 'error' => 'Preset not found.'], 404);
        }
        $source = $loaded->getValue();
        if ($source->taskKey === $this->taskRegistry->keyFor(EditTracks::class)) {
            $this->logger->notice(NameMark::fromStars('duplicatePreset refused an *Edit Tracks* preset presetId=') . $presetId, LogCategory::forClass(self::class));
            return Response::json(['ok' => false, 'error' => NameMark::fromStars('An *Edit Tracks* preset is duplicated from its recipe builder.')], 400);
        }
        $name = $this->taskPresetRepository->copyName($source->presetName, $source->taskKey)->log($this->resultHandler, __METHOD__);
        if ($name->isFailure()) {
            return Response::json(['ok' => false, 'error' => ReaderMessage::of($name)], 500);
        }
        $created = $this->taskPresetRepository->createPreset(
            $name->getValue(),
            $source->taskKey,
            $source->description ?? '',
            $source->options,
        )->log($this->resultHandler, __METHOD__);
        if ($created->isFailure()) {
            $this->logger->notice('duplicatePreset create failed error=' . $created->getMessage(), LogCategory::forClass(self::class));
            return Response::json(['ok' => false, 'error' => ReaderMessage::of($created)], $created->isInvalidArgumentFailure() ? 400 : 500);
        }

        return Response::json(['ok' => true, 'data' => ['preset_id' => $created->getValue(), 'preset_name' => $name->getValue()]], 201);
    }

    /** Renames the stored preset without changing its id or options. */
    public function renamePreset(Request $request): Response
    {
        $presetId = $request->getIntInputOrNull('preset_id') ?? 0;
        $name = trim($request->getStringInput('preset_name'));
        if ($presetId < 1 || $name === '') {
            $this->logger->notice('renamePreset requires a preset ID and name.', LogCategory::forClass(self::class));
            return Response::json(['ok' => false, 'error' => 'A preset ID and name are required.'], 400);
        }
        $loaded = $this->taskPresetRepository->getById($presetId)->log($this->resultHandler, __METHOD__);
        if ($loaded->isFailure()) {
            return Response::json(['ok' => false, 'error' => ReaderMessage::of($loaded)], 404);
        }
        $preset = $loaded->getValue();
        $saved = $this->taskPresetRepository->updatePreset($presetId, [
            'preset_name' => $name,
            'task_key' => $preset->taskKey,
            'description' => $preset->description ?? '',
            'options' => $preset->options,
        ])->log($this->resultHandler, __METHOD__);
        if ($saved->isFailure()) {
            return Response::json(['ok' => false, 'error' => ReaderMessage::of($saved)], $saved->isInvalidArgumentFailure() ? 400 : 500);
        }
        return Response::json(['ok' => true, 'data' => ['preset_id' => $presetId]]);
    }

    /** The preset as the JSON string an import on another install reads. */
    public function exportPreset(Request $request): Response
    {
        $presetId = $request->getIntQuery('preset_id');
        $exported = $this->taskPresetTransfer->export($presetId)->log($this->resultHandler, __METHOD__);
        if ($exported->isFileNotFoundFailure()) {
            $this->logger->notice('exportPreset preset not found presetId=' . $presetId, LogCategory::forClass(self::class));
            return Response::json(['ok' => false, 'error' => 'Preset not found.'], 404);
        }
        if ($exported->isFailure()) {
            $this->logger->error('exportPreset failed presetId=' . $presetId . ' error=' . $exported->getMessage(), LogCategory::forClass(self::class));
            return Response::json(['ok' => false, 'error' => ReaderMessage::of($exported)], 500);
        }

        return Response::json(['ok' => true, 'data' => ['json' => $exported->getValue()]]);
    }

    public function savePreset(Request $request): Response
    {
        $presetId = $request->getIntInputOrNull('preset_id') ?? 0;
        if ($presetId < 1) {
            $this->logger->notice('savePreset preset_id required', LogCategory::forClass(self::class));
            return Response::json(['ok' => false, 'error' => 'preset_id is required'], 400);
        }

        $presetResult = $this->taskPresetRepository->getById($presetId)->log($this->resultHandler, __METHOD__);
        if ($presetResult->isFailure()) {
            $this->logger->notice('savePreset preset not found presetId=' . $presetId . ' error=' . $presetResult->getMessage(), LogCategory::forClass(self::class));
            return Response::json(['ok' => false, 'error' => ReaderMessage::of($presetResult)], 404);
        }

        /** @var TaskPreset $preset */
        $preset = $presetResult->getValue();
        // A preset keeps its task, because schedules and triggers bind it to that task.
        $taskKey = trim($request->getStringInputOrNull('task_key') ?? $preset->taskKey);
        if ($taskKey !== $preset->taskKey) {
            $this->logger->notice('savePreset refused a task change presetId=' . $presetId . ' taskKey=' . $taskKey, LogCategory::forClass(self::class));
            return Response::json(['ok' => false, 'error' => 'A preset cannot move to another task.'], 400);
        }

        $rawOptions = $request->getInputParam('options_json', null) !== null
            ? $this->decodeOptionsPayload($request->getInputParam('options_json', null), [])
            : $request->getBodyParam('options', $request->getBodyParam('config', []));
        // The dialog posts no options, or an empty set, when it leaves them as they are. It posts
        // the name and the description as they stand, so an emptied one is cleared or refused,
        // while the options bar posts neither and keeps both.
        $saveResult = $this->taskPresetEditor->update(
            $presetId,
            $request->getStringInputIfSent('preset_name'),
            $request->getStringInputIfSent('description'),
            is_array($rawOptions) && $rawOptions !== [] ? $rawOptions : null,
        )->log($this->resultHandler, __METHOD__);
        if ($saveResult->isFailure()) {
            // A taken name or a built-in preset is the user's refusal, which the dialog shows.
            $this->logRefusal($saveResult, 'savePreset update failed presetId=' . $presetId . ' error=' . ReaderMessage::of($saveResult));
            return Response::json(['ok' => false, 'error' => ReaderMessage::of($saveResult)], $saveResult->isInvalidArgumentFailure() ? 400 : 500);
        }

        return Response::json(['ok' => true]);
    }

    public function cancel(Request $request): Response
    {
        $id = $request->getRouteId() ?? 0;
        if ($id < 1) {
            $this->logger->notice('cancel invalid task ID', LogCategory::forClass(self::class));
            return Response::json(['ok' => false, 'error' => 'Invalid task ID'], 400);
        }

        $result = $this->taskLifecycleService->cancel($id)->asAnswer()->log($this->resultHandler, __METHOD__);
        if ($result->isFailure()) {
            if ($result->getFailureReason() === WorkPauseReason::DatabaseCompaction) {
                return SaveDuringCompactionGate::refusal($request, ReaderMessage::of($result), $this->logger, 'A task was not canceled, because *Optimize Databases* compacts a database.');
            }
            $this->logger->notice('cancel failed id=' . $id . ' error=' . $result->getMessage(), LogCategory::forClass(self::class));
            $status = $result->isFileNotFoundFailure() ? 404 : 500;
            return Response::json(['ok' => false, 'error' => ReaderMessage::of($result)], $status);
        }

        return Response::json([
            'ok'   => true,
            'data' => $result->getValue(),
        ]);
    }

    public function retry(Request $request): Response
    {
        $id = $request->getRouteId() ?? 0;
        if ($id < 1) {
            $this->logger->notice('retry invalid task ID', LogCategory::forClass(self::class));
            return ApiResponder::error('Invalid task ID', 400, 'validation_error');
        }

        // The task monitor's Retry buttons ask for the failed files alone: `failed=1` for
        // every one of them, or `media_file_ids` for the rows named. Without either, the
        // whole task runs again, which is the dashboard's Retry. `deferred=1` asks for the
        // deferred files, `blocked=1` for the blocked files, and `detailed=1` for Read Detailed
        // MediaInfo and Run Again, which takes the deferred files that wait for their Detailed
        // MediaInfo.
        $mediaFileIds = array_values(array_filter(
            array_map(
                static fn(mixed $value): int => Cast::toInt($value),
                Cast::toListFromJsonOrCsv($request->getBodyParam('media_file_ids')),
            ),
            static fn(int $value): bool => $value > 0,
        ));
        $failedOnly = Cast::toBool($request->getBodyParam('failed', false)) || $mediaFileIds !== [];

        $deferredOnly = Cast::toBool($request->getBodyParam('deferred', false));
        $readsDetailed = Cast::toBool($request->getBodyParam('detailed', false));
        $blockedOnly = Cast::toBool($request->getBodyParam('blocked', false));
        $result = ($readsDetailed
            ? $this->taskLifecycleService->readDetailedMediaInfoAndRetry($id, $mediaFileIds)
            : ($blockedOnly
            ? $this->taskLifecycleService->retryBlockedFiles($id, $mediaFileIds)
            : ($deferredOnly
            ? $this->taskLifecycleService->retryDeferredFiles($id, $mediaFileIds)
            : ($failedOnly
            ? $this->taskLifecycleService->retryFailedFiles($id, $mediaFileIds)
            : $this->taskLifecycleService->retry($id)))))->asAnswer()->log($this->resultHandler, __METHOD__);
        if ($result->isFailureOrNoOp()) {
            $notFound = $result->isFileNotFoundFailure();
            $this->logger->notice('retry failed id=' . $id . ' error=' . $result->getMessage(), LogCategory::forClass(self::class));
            return ApiResponder::error(
                ReaderMessage::of($result),
                $notFound ? 404 : 400,
                $notFound ? 'task_not_found' : 'task_retry_failed',
            );
        }

        /** @var array<string, mixed> $value */
        $value = $result->getValue();
        return ApiResponder::ok($value);
    }

    /**
     * GET /ui/tasks/{id}/export downloads the CSV file an Export Table View as CSV run saved. Only a
     * finished run of that task names a file, so the id reaches nothing else on the disk.
     */
    public function exportDownload(Request $request): Response
    {
        $id = $request->getRouteId() ?? 0;
        $path = $this->exportedViewFiles->pathOf($id);
        if ($path === null) {
            return $this->missingExport($request, $id);
        }

        return Response::serveFile($path, 'text/csv; charset=UTF-8', 0, $request->getHeader('range'))
            ->withHeader('Content-Disposition', 'attachment; filename="' . ViewCsvFile::name($id) . '"')
            ->withHeader('Cache-Control', 'no-store');
    }

    /**
     * Says a run has no export file, on a page of the app's own, because Download CSV is a link
     * the browser follows. A script that takes JSON gets the usual error body.
     */
    private function missingExport(Request $request, int $id): Response
    {
        $this->logger->notice('exportDownload: run ' . $id . ' has no export file.', LogCategory::forClass(self::class));
        $message = 'Run ' . $id . NameMark::fromStars(' saved no CSV file, or its file was deleted. Run *Export Table View as CSV* again to save a new one.');
        if ($request->wantsJson()) {
            return ApiResponder::error($message, 404, 'not_found');
        }

        return Response::html($this->viewRenderer->render('layout.php', [
            'pageTitle'   => 'Download CSV',
            'activeNav'   => 'dashboard',
            'contentHtml' => StatusCallout::error($message),
            'csrfToken'   => $this->csrfService->ensureSessionToken(),
            'mercureUrl'  => $this->mercureSettings->subscribeUrl([MercureTopics::tasks(), MercureTopics::mem()]),
        ]), 404);
    }

    /**
     * Launches a dry run with file changes enabled, and stops it first when it still waits or works.
     * `found_files=1` asks for the files a finished dry run found in place of its whole scope.
     */
    public function runForReal(Request $request): Response
    {
        $id = $request->getRouteId() ?? 0;
        $foundFiles = Cast::toBool($request->getBodyParam('found_files', false));
        $result = $this->taskLifecycleService->runForReal($id, $foundFiles)->asAnswer()->log($this->resultHandler, __METHOD__);
        if ($result->isFailureOrNoOp()) {
            $this->logger->notice(NameMark::fromStars('*Run for Real* failed id=') . $id . ' error=' . $result->getMessage(), LogCategory::forClass(self::class));
            return ApiResponder::error(
                ReaderMessage::of($result),
                $result->isFileNotFoundFailure() ? 404 : 400,
                'task_run_failed',
            );
        }

        /** @var array<string, mixed> $value */
        $value = $result->getValue();
        return ApiResponder::ok($value);
    }

    /**
     * POST /ui/tasks/{id}/found-files keeps one row of a finished dry run's list in its run for
     * real, or leaves it out, as its check box says: `row` names a file row by its place in the
     * run and `unit` a season or title row, and `checked` is 1 while the box is checked.
     */
    public function chooseFoundFile(Request $request): Response
    {
        $id = $request->getRouteId() ?? 0;
        $unitId = Cast::toInt($request->getBodyParam('unit', 0));
        $rowId = $unitId > 0 ? $unitId : Cast::toInt($request->getBodyParam('row', 0));
        $job = $this->taskJobRepository->getById($id)->log($this->resultHandler, __METHOD__);
        if ($job->isFailure() || $this->dryRunFoundFiles === null || $rowId < 1) {
            return ApiResponder::error('Task #' . $id . ' has no such row to choose.', 404, 'not_found');
        }
        $realRuns = $this->taskJobRepository->realRunIdsOf($id)->log($this->resultHandler, __METHOD__);
        $checked = Cast::toBool($request->getBodyParam('checked', false));
        $result = $this->dryRunFoundFiles->choose($job->getValue(), $realRuns->isFailure() || $realRuns->getValue() !== [], $rowId, $unitId > 0, !$checked)
            ->asAnswer()->log($this->resultHandler, __METHOD__);
        if ($result->isFailure()) {
            return ApiResponder::error(ReaderMessage::of($result), 400, 'task_choice_refused');
        }

        return ApiResponder::ok(['checked' => $checked]);
    }

    /**
     * GET /ui/tasks/{id}/edit-options answers what Edit Options opens the Run Task dialog with
     * for a dry run: its task, options, files and folders, and the lines the dialog shows.
     */
    public function editOptions(Request $request): Response
    {
        $id = $request->getRouteId() ?? 0;
        $result = $this->editDryRunOptions->form($id)->asAnswer()->log($this->resultHandler, __METHOD__);
        if ($result->isFailure()) {
            return ApiResponder::error(ReaderMessage::of($result), $result->isFileNotFoundFailure() ? 404 : 400, 'task_edit_refused');
        }

        return ApiResponder::ok($result->getValue());
    }

    /**
     * POST /ui/tasks/{id}/edit-options starts the run Edit Options launches from a dry run, with
     * the options the dialog posts, and for Edit Tracks the presets it chose. A library whose first
     * scan has not finished answers with a notice first, as a launch from Run Task does.
     */
    public function runEditedOptions(Request $request): Response
    {
        $id = $request->getRouteId() ?? 0;
        $options = $request->getBodyParam('options', []);
        $presetIds = array_values(array_unique(array_filter(
            array_map(static fn(mixed $value): int => Cast::toInt($value), (array) $request->getBodyParam('preset_ids', [])),
            static fn(int $value): bool => $value > 0,
        )));
        $result = $this->editDryRunOptions->launch(
            $id,
            is_array($options) ? array_filter($options, is_string(...), ARRAY_FILTER_USE_KEY) : [],
            $presetIds,
            Cast::toBool($request->getBodyParam(TaskFirstScanGate::ACKNOWLEDGED_INPUT, false)),
        )->asAnswer()->log($this->resultHandler, __METHOD__);
        if ($result->isFailureOrNoOp()) {
            $this->logger->notice(NameMark::fromStars('*Edit Options* launch failed id=') . $id . ' error=' . $result->getMessage(), LogCategory::forClass(self::class));
            return ApiResponder::error(ReaderMessage::of($result), $result->isFileNotFoundFailure() ? 404 : 400, 'task_run_failed');
        }

        /** @var array<string, mixed> $value */
        $value = $result->getValue();
        return ApiResponder::ok($value);
    }

    /**
     * GET /partials/task-picker-modal draws the Run Task dialog for a page that has none, which
     * Edit Options adds to the page when a dry run's Task Monitor is open there.
     */
    public function pickerModalPartial(): Response
    {
        return Response::html($this->viewRenderer->render('partials/task-picker-modal.php', []));
    }

    /** Launches the run that renames a finished rename job's files back. */
    public function undoRename(Request $request): Response
    {
        $id = $request->getRouteId() ?? 0;
        $result = $this->renameUndoLauncher->launch($id)->asAnswer()
            ->log($this->resultHandler, __METHOD__);
        if ($result->isFailureOrNoOp()) {
            $this->logger->notice(NameMark::fromStars('*Undo Rename* failed id=') . $id . ' error=' . $result->getMessage(), LogCategory::forClass(self::class));
            return ApiResponder::error(
                ReaderMessage::of($result),
                match (true) {
                    $result->isFileNotFoundFailure() => 404,
                    $result->isDatabaseFailure()     => 503,
                    default                          => 400,
                },
                'task_undo_failed',
            );
        }

        /** @var array<string, mixed> $value */
        $value = $result->getValue();
        return ApiResponder::ok($value);
    }

    /** @return array<string, mixed> */
    private function decodeOptionsPayload(mixed $raw, mixed $fallback): array
    {
        if (is_array($raw)) {
            /** @var array<string, mixed> $raw */
            return $raw;
        }

        if (is_string($raw) && trim($raw) !== '') {
            $decoded = RequestJson::decodeValue($raw, $jsonError);
            if (is_array($decoded)) {
                /** @var array<string, mixed> $decoded */
                return $decoded;
            }
        }

        /** @var array<string, mixed> $fallback */
        return is_array($fallback) ? $fallback : [];
    }

    /**
     * @return array<int, string>
     */
    private function normalizeTargetPathsInput(mixed $raw): array
    {
        if (!is_array($raw)) {
            if (is_string($raw) && trim($raw) !== '') {
                $decoded = RequestJson::decodeValue($raw, $jsonError);
                if (is_array($decoded)) {
                    $raw = $decoded;
                } else {
                    $raw = [trim($raw)];
                }
            } else {
                return [];
            }
        }

        return Cast::toUniqueTrimmedNonEmptyStringList($raw);
    }

    /**
     * Logs a failed preset write. A refusal the dialog shows logs at notice, because a
     * warning adds an Events row.
     *
     * @param Result<mixed> $result
     */
    private function logRefusal(Result $result, string $line): void
    {
        if ($result->isInvalidArgumentFailure()) {
            $this->logger->notice($line, LogCategory::forClass(self::class));
            return;
        }
        $this->logger->warning($line, LogCategory::forClass(self::class));
    }
}
