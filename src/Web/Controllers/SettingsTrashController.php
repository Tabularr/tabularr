<?php

declare(strict_types=1);

namespace App\Web\Controllers;

use App\Config\Config;
use App\Config\SettingsRegistry;
use App\Config\SettingsStoreReader;
use App\Core\Http\RequestJson;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Library\Cleanup\TrashLocations;
use App\Library\Cleanup\TrashSurvey;
use App\Library\Files\DeleteReason;
use App\Library\Files\MediaFileEventRepository;
use App\Library\Files\TrashCopy;
use App\Library\Files\TrashCopyRepository;
use App\Library\Files\TrashLedgerSource;
use App\Library\Files\TrashLedgerState;
use App\Realtime\Mercure\MercureSettings;
use App\Realtime\Mercure\MercureTopics;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\System\BackupCopyAction;
use App\Tasks\System\BackupCopyActionKind;
use App\Tasks\System\BackupCopyActions;
use App\Tasks\System\BackupCopyRestoreLauncher;
use App\Tasks\System\FileRestoreLauncher;
use App\Tasks\System\FindUnrecordedTrashLauncher;
use App\Tasks\System\TrashEmptyLauncher;
use App\Web\Config\SettingsPage;
use App\Web\Config\TrashLedgerSort;
use App\Web\Http\ApiResponder;
use App\Web\Http\Request;
use App\Web\Http\Response;
use App\Web\Models\TrashLedgerEntry;
use App\Web\Repositories\TrashLedgerRepository;
use App\Web\Security\CsrfService;
use App\Web\Services\TrashEmptyService;
use App\Web\Templating\ViewRenderer;

/**
 * The Trash settings page, which shows everything the app placed in the trash directory
 * and the three knobs that govern it.
 *
 * It is modeled on {@see SettingsEventsController}, with a page action that renders the
 * settings form plus the first page of the table, and a table action that re-renders only
 * the table for HTMX paging and filtering.
 *
 * It does not do three things.
 *
 * - It opens no trash path. The trash root is shared with Sonarr, Radarr and whatever a user
 *   parked beside them, so every row comes from the ledger, and {@see TrashSurvey} asks each
 *   trash folder on the page about its copies in a child of its own. A share that went silent
 *   costs the request the survey's patience, never the mount's timeout.
 * - GET actions do not write markings. A row whose pointer is live and whose file is gone
 *   renders as a missing copy and stays that way until a deletion pass marks it. A read
 *   path that marked rows would write history from a page render against a temporarily
 *   unavailable trash directory.
 * - It deletes nothing itself. Delete queues Empty Trash, which deletes only tracked copies
 *   in a task worker, and the page follows the job to its end.
 *
 * A row is a deleted file or a backup copy, keyed `file:123` or `copy:45`, because the two
 * ledgers' id spaces overlap.
 */
final class SettingsTrashController
{
    public function __construct(
        private readonly TrashLedgerRepository $repository,
        private readonly ViewRenderer $viewRenderer,
        private readonly CsrfService $csrfService,
        private readonly MercureSettings $mercureSettings,
        private readonly ResultHandler $resultHandler,
        private readonly LoggerInterface $logger,
        private readonly Config $config,
        private readonly SettingsStoreReader $settingsStoreReader,
        private readonly TrashEmptyService $trashEmptyService,
        private readonly TaskRegistry $taskRegistry,
        private readonly TrashCopyRepository $trashCopies,
        private readonly BackupCopyActions $backupCopyActions,
        private readonly BackupCopyRestoreLauncher $backupCopyLauncher,
        private readonly FileRestoreLauncher $fileRestoreLauncher,
        private readonly TrashLocations $trashLocations,
        private readonly TrashSurvey $trashSurvey,
        private readonly TrashEmptyLauncher $trashEmptyLauncher,
        private readonly FindUnrecordedTrashLauncher $findUnrecordedLauncher,
        private readonly MediaFileEventRepository $mediaFileEvents,
    ) {}

    public function index(Request $request): Response
    {
        $state = $this->tableState($request);
        $content = $this->viewRenderer->render('pages/settings/trash.php', array_merge($state, [
            'values' => $this->settingsStoreReader->loadForPage(SettingsPage::Trash->keys()),
            'defaults' => SettingsRegistry::SETTING_DEFAULTS,
            'showAdvancedSettings' => $this->config->settingBool('ui.show_advanced_settings'),
            // The RAW configured value: the view renders it through $showHostPath, which
            // is the single authority for how a path is shown. A controller that
            // pre-formats one takes that decision away from the place that owns it.
            'trashDir' => trim($this->config->getTrashDir()),
        ]));

        $html = $this->viewRenderer->render('layout.php', [
            'pageTitle'  => 'Trash',
            'activeNav'  => 'trash',
            'contentHtml'    => $content,
            'csrfToken'  => $this->csrfService->ensureSessionToken(),
            'mercureUrl' => $this->mercureSettings->subscribeUrl([
                MercureTopics::tasks(),
                MercureTopics::mem(),
            ]),
        ]);

        return Response::html($html);
    }

    /**
     * POST /ui/trash-copies/{id}/restore
     *
     * Queues Restore Backup Copy for one copy and answers the job id, and the page follows the
     * job to its end. A refusal answers 409 with the sentence the button shows, because the state
     * the row was rendered from may have moved on. It reads the copy's record and no path, and
     * the task refuses with its reason when the disk disagrees.
     */
    public function restoreCopy(Request $request): Response
    {
        $copyId = $request->getIntRoute('id', 0);
        $found = $this->trashCopies->find($copyId)->log($this->resultHandler, __METHOD__);
        if ($found->isFailure()) {
            return ApiResponder::error(ReaderMessage::of($found), 500, 'db_error');
        }
        $copy = $found->getValue();
        if (!$copy instanceof TrashCopy) {
            return ApiResponder::error('This backup copy is no longer recorded.', 404, 'restore_failed');
        }

        $action = $this->backupCopyActions->fromRecord($copy);
        if ($action->isRefused()) {
            return ApiResponder::error($action->refusal, 409, 'restore_failed');
        }

        $launched = $action->kind === BackupCopyActionKind::RestoreVersion
            ? $this->fileRestoreLauncher->launch($copy->mediaFileId, $action->path, 'manual')
            : $this->backupCopyLauncher->launch($copy->id, $action->path, 'manual');
        if ($launched->isFailureOrNoOp()) {
            return ApiResponder::error(ReaderMessage::of($launched), 409, 'restore_failed');
        }

        /** @var array<string, mixed> $payload */
        $payload = $launched->getValue();

        return ApiResponder::ok($payload);
    }

    public function table(Request $request): Response
    {
        return Response::html($this->viewRenderer->render(
            'partials/trash-table.php',
            $this->tableState($request),
        ));
    }

    public function emptyCount(Request $request): Response
    {
        $selection = $this->selectedKeys($request->getQueryParam('selected_ids'));
        $this->resultHandler->log($selection, __METHOD__);
        if ($selection->isFailure()) {
            return Response::json(['error' => ReaderMessage::of($selection)], 400);
        }
        $state = TrashLedgerState::tryFrom($request->getStringQuery('state')) ?? TrashLedgerState::All;
        if ($state === TrashLedgerState::Removed) {
            return Response::json(['count' => 0, 'bytes' => 0]);
        }
        $source = TrashLedgerSource::tryFrom($request->getStringQuery('source')) ?? TrashLedgerSource::All;
        $taskKey = $this->taskKey($request->getStringQuery('task'));
        $search = $request->getStringQuery('q');
        $count = $this->trashEmptyService->count($search, $source, $taskKey, $selection->getValue());
        $this->resultHandler->log($count, __METHOD__);

        return $count->isFailure()
            ? Response::json(['error' => ReaderMessage::of($count)], 500)
            : Response::json($count->getValue());
    }

    /**
     * POST /settings/trash/empty
     *
     * Queues Empty Trash for the selection or the filters and answers the job id. The page
     * follows the job, and asks {@see emptyOffline()} once it ends with copies left.
     */
    public function empty(Request $request): Response
    {
        $selection = $this->selectedKeys($request->getInputParam('selected_ids'));
        $this->resultHandler->log($selection, __METHOD__);
        if ($selection->isFailure()) {
            return Response::json(['error' => ReaderMessage::of($selection)], 400);
        }
        $state = TrashLedgerState::tryFrom($request->getStringInput('state')) ?? TrashLedgerState::All;
        if ($state === TrashLedgerState::Removed) {
            return Response::json(['error' => 'Removed files are no longer in the trash.'], 400);
        }
        $source = TrashLedgerSource::tryFrom($request->getStringInput('source')) ?? TrashLedgerSource::All;
        $taskKey = $this->taskKey($request->getStringInput('task'));
        $launched = $this->trashEmptyLauncher->launch(
            $request->getStringInput('q'),
            $source,
            $taskKey,
            $selection->getValue(),
        );
        if ($launched->isFailureOrNoOp()) {
            return Response::json(['error' => ReaderMessage::of($launched)], 409);
        }
        $payload = $launched->getValue();

        return Response::json(['job_id' => is_array($payload) ? Cast::toInt($payload['job_id'] ?? 0) : 0]);
    }

    /**
     * POST /settings/trash/find-unrecorded
     *
     * Queues Find Unrecorded Trash Files with the page's Found Files choice and answers the job
     * id. The button lists, and Record in Trash or Delete follows only once the page has said
     * what the listing found.
     */
    public function findUnrecorded(Request $request): Response
    {
        $launched = $this->findUnrecordedLauncher->launch($request->getStringInput('found_files'))->log($this->resultHandler, __METHOD__);
        if ($launched->isFailureOrNoOp()) {
            return Response::json(['error' => ReaderMessage::of($launched)], 409);
        }
        $payload = $launched->getValue();

        return Response::json(['job_id' => is_array($payload) ? Cast::toInt($payload['job_id'] ?? 0) : 0]);
    }

    /**
     * GET /settings/trash/empty-offline
     *
     * The selected or matching copies whose trash folder is not reachable now, and those
     * folders. The page asks once Empty Trash ends with copies left, and offers to forget them.
     */
    public function emptyOffline(Request $request): Response
    {
        $selection = $this->selectedKeys($request->getQueryParam('selected_ids'));
        $this->resultHandler->log($selection, __METHOD__);
        if ($selection->isFailure()) {
            return Response::json(['error' => ReaderMessage::of($selection)], 400);
        }
        $source = TrashLedgerSource::tryFrom($request->getStringQuery('source')) ?? TrashLedgerSource::All;
        $result = $this->trashEmptyService->offline($request->getStringQuery('q'), $source, $this->taskKey($request->getStringQuery('task')), $selection->getValue());
        $this->resultHandler->log($result, __METHOD__);

        return $result->isFailure()
            ? Response::json(['error' => ReaderMessage::of($result)], 500)
            : Response::json($result->getValue());
    }

    /**
     * POST /settings/trash/forget
     *
     * Forgets the selected copies whose trash folder is not reachable, as Settings, Trash offers
     * once Delete has left them offline. It takes the same selection as {@see empty()} and
     * deletes nothing on any disk.
     */
    public function forget(Request $request): Response
    {
        $selection = $this->selectedKeys($request->getInputParam('selected_ids'));
        $this->resultHandler->log($selection, __METHOD__);
        if ($selection->isFailure()) {
            return Response::json(['error' => ReaderMessage::of($selection)], 400);
        }
        $state = TrashLedgerState::tryFrom($request->getStringInput('state')) ?? TrashLedgerState::All;
        if ($state === TrashLedgerState::Removed) {
            return Response::json(['forgotten' => 0, 'reachable' => 0]);
        }
        $source = TrashLedgerSource::tryFrom($request->getStringInput('source')) ?? TrashLedgerSource::All;
        $taskKey = $this->taskKey($request->getStringInput('task'));
        $result = $this->trashEmptyService->forget($request->getStringInput('q'), $source, $taskKey, $selection->getValue());
        $this->resultHandler->log($result, __METHOD__);

        return $result->isFailure()
            ? Response::json(['error' => ReaderMessage::of($result)], 500)
            : Response::json($result->getValue());
    }

    /**
     * @return array<string, mixed>
     */
    private function tableState(Request $request): array
    {
        $search = $request->getStringQuery('q', '');
        $state = TrashLedgerState::tryFrom($request->getStringQuery('state', '')) ?? TrashLedgerState::All;
        $source = TrashLedgerSource::tryFrom($request->getStringQuery('source', '')) ?? TrashLedgerSource::All;
        $taskKey = $this->taskKey($request->getStringQuery('task', ''));
        $requestedSort = TrashLedgerSort::tryFrom($request->getStringQuery('sort', ''));
        $sort = $requestedSort ?? TrashLedgerSort::Trashed;
        $direction = $request->getStringQuery('direction', 'desc') === 'asc' ? 'asc' : 'desc';

        $page = max(1, $request->getIntQuery('page', 1));
        $perPage = $request->getIntQuery('per_page', SettingsRegistry::TRASH_DEFAULT_PER_PAGE);
        if ($perPage < 1) {
            $perPage = SettingsRegistry::TRASH_DEFAULT_PER_PAGE;
        }
        if ($perPage > SettingsRegistry::TRASH_MAX_PER_PAGE) {
            $perPage = SettingsRegistry::TRASH_MAX_PER_PAGE;
        }

        $taskDefinitions = $this->taskRegistry->all();
        $taskChangeVerbs = [];
        foreach ($taskDefinitions as $id => $definition) {
            $taskChangeVerbs[$id] = $definition->getChangeVerb();
        }
        $pageResult = $this->repository->page($search, $state, $source, $perPage, ($page - 1) * $perPage, $taskKey, $sort, $direction, $taskChangeVerbs);
        $this->resultHandler->log($pageResult, __METHOD__);
        $rows = [];
        $total = 0;
        if ($pageResult->isFailure()) {
            $this->logger->warning('Failed to load the trash ledger: ' . $pageResult->getMessage(), LogCategory::forClass(self::class));
        } else {
            /** @var array{rows: list<TrashLedgerEntry>, total: int} $payload */
            $payload = $pageResult->getValue();
            $rows = $payload['rows'];
            $total = $payload['total'];
        }

        if ($total > 0 && $page > (int) ceil($total / $perPage)) {
            $page = (int) ceil($total / $perPage);
            $lastPage = $this->repository->page($search, $state, $source, $perPage, ($page - 1) * $perPage, $taskKey, $sort, $direction, $taskChangeVerbs);
            $this->resultHandler->log($lastPage, __METHOD__);
            if ($lastPage->isFailure()) {
                $this->logger->warning('Failed to load the last trash ledger page: ' . $lastPage->getMessage(), LogCategory::forClass(self::class));
                $total = 0;
            } else {
                $rows = $lastPage->getValue()['rows'];
            }
        }

        $filtered = trim($search) !== ''
            || $state !== TrashLedgerState::All
            || $source !== TrashLedgerSource::All
            || $taskKey !== '';

        // Only asked when the filtered page came back empty, and only then: it exists to
        // tell "the trash is empty" from "nothing matches these filters", which is a
        // distinction that only matters when there is nothing on screen.
        $ledgerTotal = $total;
        if ($rows === [] && $filtered) {
            $totalResult = $this->repository->totalCount();
            $this->resultHandler->log($totalResult, __METHOD__);
            $ledgerTotal = $totalResult->isFailure() ? 0 : $totalResult->getValue();
        }

        $changeVerbs = [];
        foreach ($rows as $row) {
            if (!$row->isBackupCopy() && $row->changeTaskKey !== '' && isset($taskDefinitions[$row->changeTaskKey])) {
                $changeVerbs[$row->mediaFileId] = $taskDefinitions[$row->changeTaskKey]->getChangeVerb();
            }
        }
        $taskOptions = [];
        $keysResult = $this->repository->taskKeys()->log($this->resultHandler, __METHOD__);
        $keys = $keysResult->isFailure() ? [] : $keysResult->getValue();
        if ($taskKey !== '') {
            $keys[] = $taskKey;
        }
        foreach (array_unique($keys) as $key) {
            if ($key !== '') {
                $taskOptions[] = ['value' => $key, 'label' => isset($taskDefinitions[$key]) ? $taskDefinitions[$key]->getLabel() : 'Removed task'];
            }
        }
        usort($taskOptions, static fn(array $a, array $b): int => strcmp($a['label'], $b['label']));
        array_unshift($taskOptions, ['value' => '', 'label' => 'All Tasks']);

        [$offlineRows, $presentRows, $unrecordedRows] = $this->surveyRows($rows);

        return [
            'rows' => $rows,
            'changeVerbs' => $changeVerbs,
            'splitRows' => $this->splitRows($rows),
            'copyActions' => $this->copyActions($rows, $offlineRows),
            'offlineRows' => $offlineRows,
            'presentRows' => $presentRows,
            'unrecordedRows' => $unrecordedRows,
            'taskOptions' => $taskOptions,
            'task' => $taskKey,
            'sort' => $sort->value,
            'sortManual' => $requestedSort !== null,
            'direction' => $direction,
            'total' => $total,
            'ledgerTotal' => $ledgerTotal,
            'page' => $page,
            'perPage' => $perPage,
            'totalPages' => $total > 0 ? (int) ceil($total / $perPage) : 1,
            'search' => $search,
            'state' => $state->value,
            'source' => $source->value,
            'filtered' => $filtered,
            'retentionDays' => $this->config->settingInt('tasks.trash.retention_days'),
        ];
    }

    /**
     * The files on the page that a split took apart, whose Restore This File says what happens to
     * the parts and the subtitles. A read that fails leaves the dialog's plain words.
     *
     * Split Multi-Episode Files trashes its original as `trashed`, as every task that moves a file
     * to the trash does, so the question is asked of every trashed file on the page, and of a
     * `consumed` one, which is how a split's subtitle files leave.
     *
     * @param list<TrashLedgerEntry> $rows
     * @return array<int, true>
     */
    private function splitRows(array $rows): array
    {
        $ids = [];
        foreach ($rows as $row) {
            if (!$row->isBackupCopy() && in_array($row->deletedReason, [DeleteReason::TRASHED, DeleteReason::CONSUMED], true)) {
                $ids[] = $row->mediaFileId;
            }
        }
        if ($ids === []) {
            return [];
        }
        $split = $this->mediaFileEvents->splitOriginals($ids)->log($this->resultHandler, __METHOD__);

        return $split->isFailure() ? [] : $split->getValue();
    }

    private function taskKey(string $value): string
    {
        $taskKey = trim($value);
        return preg_match('/^[a-z0-9][a-z0-9-]{0,79}$/', $taskKey) === 1 ? $taskKey : '';
    }

    /** @return Result<list<string>|null> A supplied empty list never widens to all copies. */
    private function selectedKeys(mixed $value): Result
    {
        if ($value === null) {
            return Result::success('No trash selection supplied.', LogLevel::Debug);
        }
        $keys = is_string($value) && strlen($value) <= 7000 ? RequestJson::decodeValue($value, $error, false) : null;
        if (!is_array($keys) || !array_is_list($keys) || count($keys) > 250) {
            return Result::invalidArgumentFailure('Select up to 250 files using a JSON list of row keys.', LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
        }
        foreach ($keys as $key) {
            if (!is_string($key) || preg_match('/^(?:file|copy):[1-9]\d{0,18}$/', $key) !== 1) {
                return Result::invalidArgumentFailure('Selected rows must name a file or a backup copy.', LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
            }
        }

        return Result::successWithArray(array_values(array_unique($keys)), 'Trash selection validated.', LogLevel::Debug);
    }

    /**
     * Which rendered rows still in the trash cannot be judged now, which have a copy that
     * answered as a file, and which of the first are missing with no recorded volume, all by
     * row key.
     *
     * Each trash folder and volume on the page is asked once, through {@see TrashSurvey}. A
     * folder is not reachable when it gives no answer within the survey's patience, or when it
     * is missing and not gone. When another volume answers in its place, a copy found at its
     * path is present and one that is not is not reachable. A copy the survey did not reach is
     * not reachable too. A copy whose volume was never recorded and that answered
     * as missing is never read as missing, because another disk may answer at its path, so it
     * is in the first list and the third. A copy in a gone folder is missing.
     *
     * @param list<TrashLedgerEntry> $rows
     * @return array{0: array<string, true>, 1: array<string, true>, 2: array<string, true>}
     */
    private function surveyRows(array $rows): array
    {
        $questions = [];
        $rowQuestion = [];
        foreach ($rows as $row) {
            if (!$row->isInTrash()) {
                continue;
            }
            $path = $this->trashLocations->recordedPath($row->trashedPath);
            $root = $path === null ? null : $this->trashLocations->rootOf($path);
            if ($path === null || $root === null) {
                continue;
            }
            $volume = $row->trashVolume ?? '';
            $key = PathNormalizer::onDiskKey($root) . "\n" . $volume;
            $questions[$key] ??= ['root' => $root, 'volume' => $row->trashVolume, 'paths' => []];
            $questions[$key]['paths'][$row->key()] = $path;
            $rowQuestion[$row->key()] = $key;
        }
        $answers = $questions === [] ? [] : $this->trashSurvey->ask($questions);

        $offline = [];
        $present = [];
        $unrecorded = [];
        foreach ($rowQuestion as $rowKey => $key) {
            $answer = $answers[$key] ?? null;
            if ($answer === null || $answer->copyUnreachable($rowKey)) {
                $offline[$rowKey] = true;
                if ($answer !== null && $answer->isPresent() && $answer->copyPresent($rowKey) === false) {
                    $unrecorded[$rowKey] = true;
                }
            } elseif ($answer->copyPresent($rowKey) === true) {
                $present[$rowKey] = true;
            }
        }

        return [$offline, $present, $unrecorded];
    }

    /**
     * What each rendered backup copy offers, by copy id, from its record alone. A copy whose
     * trash folder is not reachable offers no Restore.
     *
     * @param list<TrashLedgerEntry> $rows
     * @param array<string, true> $offlineRows
     * @return array<int, BackupCopyAction>
     */
    private function copyActions(array $rows, array $offlineRows): array
    {
        $actions = [];
        foreach ($rows as $row) {
            if (!$row->isBackupCopy() || isset($offlineRows[$row->key()])) {
                continue;
            }
            $found = $this->trashCopies->find($row->rowId)->log($this->resultHandler, __METHOD__);
            $copy = $found->isFailure() ? null : $found->getValue();
            if ($copy instanceof TrashCopy) {
                $actions[$row->rowId] = $this->backupCopyActions->fromRecord($copy);
            }
        }

        return $actions;
    }
}
