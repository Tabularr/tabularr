<?php

declare(strict_types=1);

namespace App\Web\Controllers;

use App\Config\Config;
use App\Core\Files\TempDirectoryNames;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\ReaderMessage;
use App\Core\Utils\ResultHandler;
use App\MediaInfo\Database\MediaInfoRepository;
use App\Realtime\Mercure\MercureSettings;
use App\Realtime\Mercure\MercureTopics;
use App\Tasks\Batch\Results\ReportFormatNames;
use App\Tasks\Contracts\StagedAdjustmentKind;
use App\Tasks\Execution\ItemsAdjustment;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Jobs\TaskJob;
use App\Tasks\Jobs\TaskJobRepository;
use App\Tasks\Staging\StagedOutput;
use App\Tasks\Staging\StagedOutputRepository;
use App\Tasks\Staging\WaitingRowsSummary;
use App\Web\Http\Request;
use App\Web\Http\Response;
use App\Web\Presenters\ListRowsRead;
use App\Web\Presenters\StagedChangesPresenter;
use App\Web\Presenters\StagedFilesPresenter;
use App\Web\Presenters\StagedFilesQuery;
use App\Web\Security\CsrfService;
use App\Web\Services\Files\MediaInfoVersionReader;
use App\Web\Services\Files\SubtitleCompareReader;
use App\Web\Templating\ViewRenderer;

/**
 * The Staged Files page, its content and Changes partials, and the top bar count.
 *
 * The page holds no settings. With nothing waiting it says so rather than answering 404,
 * because a tab left open after the last decision has to land somewhere. None of these
 * routes is public.
 */
class StagedFilesPageController
{
    public function __construct(
        private readonly StagedOutputRepository $stagedOutputs,
        private readonly TaskJobRepository      $jobs,
        private readonly MediaInfoRepository    $mediaInfo,
        private readonly StagedFilesPresenter   $presenter,
        private readonly StagedChangesPresenter $changesPresenter,
        private readonly SubtitleCompareReader  $subtitleCompare,
        private readonly ViewRenderer           $viewRenderer,
        private readonly CsrfService            $csrfService,
        private readonly MercureSettings        $mercureSettings,
        private readonly ResultHandler          $resultHandler,
        private readonly LoggerInterface        $logger,
        private readonly TaskRegistry           $taskRegistry,
        private readonly Config                 $config,
    ) {}

    /** GET /staged, with `?job=` to open filtered to one run. */
    public function page(Request $request): Response
    {
        $mercureUrl = $this->mercureSettings->subscribeUrl([MercureTopics::tasks(), MercureTopics::mem()]);
        $body = $this->viewRenderer->render('pages/staged/index.php', [
            'staged' => $this->viewModel($request),
        ]);

        return Response::html($this->viewRenderer->render('layout.php', [
            'pageTitle'      => 'Staged Files',
            'contentHtml'    => $body,
            'activeNav'      => 'staged',
            'topSearchValue' => '',
            'csrfToken'      => $this->csrfService->ensureSessionToken(),
            'mercureUrl'     => $mercureUrl,
        ]));
    }

    /**
     * GET /partials/staged, the page's content for a filter or a page, and again after a run
     * staged a file or a decision removed one.
     */
    public function content(Request $request): Response
    {
        return Response::html($this->viewRenderer->render('partials/staged-files-content.php', [
            'staged' => $this->viewModel($request),
        ]));
    }

    /** GET /partials/staged/{id}/changes, the Changes panel, built when it is first opened. */
    public function changes(Request $request): Response
    {
        $id = $request->getRouteId() ?? 0;
        $found = $this->stagedOutputs->find($id)->log($this->resultHandler, __METHOD__);
        $row = $found->isSuccess() ? $found->getValue() : null;
        if (!$row instanceof StagedOutput) {
            $this->logger->notice('changes: no staged row ' . $id, LogCategory::forClass(self::class));
            return Response::html('<p class="sf-foot-note">This output is no longer waiting.</p>', 404);
        }

        $original = $this->mediaInfo->findRecordByMediaFileId($row->mediaFileId)->log($this->resultHandler, __METHOD__);
        $changes = $this->changesPresenter->present($row, $original->isSuccess() ? $original->getValue() : null);

        // An in-place subtitle is drawn as the subtitle compare draws two versions.
        $subtitleDiff = null;
        $subtitleError = '';
        if ($changes['subtitle'] !== null) {
            $compared = $this->subtitleCompare->compareTexts($changes['subtitle']['original'], $changes['subtitle']['output'], pathinfo($row->sourcePath, PATHINFO_EXTENSION))
                ->log($this->resultHandler, __METHOD__);
            $subtitleDiff = $compared->isSuccess() ? $compared->getValue() : null;
            $subtitleError = $compared->isSuccess() ? '' : ReaderMessage::of($compared);
        }

        // A video or audio output opens the MediaInfo compare in full.
        $comparable = false;
        foreach ($row->files as $file) {
            $comparable = $comparable || ($file->role->holdsTemp() && MediaInfoVersionReader::reads(TempDirectoryNames::extensionOf($file->tempPath)));
        }

        return Response::html($this->viewRenderer->render('partials/staged-changes.php', [
            'changes' => $changes,
            'subtitleDiff' => $subtitleDiff,
            'subtitleError' => $subtitleError,
            'stagedId' => $row->id,
            'compareUrl' => $comparable && $changes['subtitle'] === null ? '/partials/staged/' . $row->id . '/compare' : '',
            'leftOut' => $this->leftOut($row),
        ]));
    }

    /**
     * The items a task left out of a staged output that offers Choose Items, such as the tracks a
     * track removal removed, each with the button that keeps it, or none for another task.
     *
     * @return array{item: string, items: list<array{id: string, label: string}>}
     */
    private function leftOut(StagedOutput $row): array
    {
        $declared = $this->taskRegistry->get($row->taskKey)?->stagedAdjustmentOf(StagedAdjustmentKind::ChooseItems);
        if ($declared === null) {
            return ['item' => '', 'items' => []];
        }
        $items = [];
        // Each track is named as the media table names its format, as the row and the Choose Items dialog name it.
        foreach (ItemsAdjustment::itemsOf($row->report === null ? [] : ReportFormatNames::shown($row->report, $this->config->settingBool('ui.mediainfo_friendly_labels'))->adjustment) as $item) {
            if (!$item['kept']) {
                $items[] = ['id' => $item['id'], 'label' => $item['label']];
            }
        }

        return ['item' => $declared->text('item'), 'items' => $items];
    }

    /**
     * The page's view model. The database sums every waiting row for the totals, the pills and the
     * run menu, and filters, sorts and pages the rows, so only the page's rows are read and
     * decoded, because 20,000 rows that a run at Always Wait leaves are too many to decode for
     * one page. A read for a message that named its rows reads in full only the rows
     * {@see ListRowsRead} says it draws, and the rest of the page by ID alone.
     *
     * @return array<string, mixed>
     */
    private function viewModel(Request $request): array
    {
        $beingAccepted = $this->stagedOutputs->idsBeingAccepted()->log($this->resultHandler, __METHOD__);
        $beingInstalled = $this->stagedOutputs->idsBeingInstalled()->log($this->resultHandler, __METHOD__);
        $installing = $beingInstalled->isSuccess() ? $beingInstalled->getValue() : [];

        $query = new StagedFilesQuery(
            $request->getStringQuery('task'),
            max(0, $request->getIntQuery('job', 0)),
            $request->getStringQuery('q'),
            $request->getIntQuery('page', 1),
            $request->getIntQuery('page_size', 0),
            $request->getStringQuery('sort'),
            $request->getStringQuery('dir'),
        );
        $summary = $this->stagedOutputs->waitingSummary($installing)->log($this->resultHandler, __METHOD__);
        $page = $this->pageRows($query, $installing, ListRowsRead::fromRequest($request));
        $summaryValue = $summary->isSuccess() ? $summary->getValue() : new WaitingRowsSummary();

        $jobs = [];
        foreach ($summaryValue->runs as $run) {
            $job = $this->jobs->getById($run['jobId'])->log($this->resultHandler, __METHOD__);
            if ($job->isSuccess() && $job->getValue() instanceof TaskJob) {
                $jobs[$run['jobId']] = $job->getValue();
            }
        }

        return $this->presenter->present(
            $summaryValue,
            $page ?? ['total' => 0, 'page' => 1, 'rows' => [], 'installing' => []],
            $jobs,
            $beingAccepted->isSuccess() ? $beingAccepted->getValue() : [],
            $query,
            $installing,
            $this->config->settingBool('ui.mediainfo_friendly_labels'),
        );
    }

    /**
     * The rows of the page the query asks for, in order: each row the read draws in full decoded,
     * and each other row by its ID alone, or null when the database could not be read. A row a
     * decision removed between the two reads is left out.
     *
     * @param array<int, true> $installing
     * @return array{total: int, page: int, rows: list<StagedOutput|int>, installing: list<StagedOutput|int>}|null
     */
    private function pageRows(StagedFilesQuery $query, array $installing, ListRowsRead $read): ?array
    {
        if (!$read->partial) {
            $whole = $this->stagedOutputs->waitingPage($query->filter(), $query->sort->order(), $query->descending, $query->page, $query->pageSize, $installing)
                ->log($this->resultHandler, __METHOD__);

            return $whole->isSuccess() ? $whole->getValue() : null;
        }
        $ids = $this->stagedOutputs->waitingPageIds($query->filter(), $query->sort->order(), $query->descending, $query->page, $query->pageSize, $installing)
            ->log($this->resultHandler, __METHOD__);
        if ($ids->isFailure()) {
            return null;
        }
        $found = $ids->getValue();
        $drawn = array_values(array_filter([...$found['rows'], ...$found['installing']], $read->drawsInFull(...)));
        $rows = $this->stagedOutputs->rowsById($drawn)->log($this->resultHandler, __METHOD__);
        if ($rows->isFailure()) {
            return null;
        }
        $byId = $rows->getValue();
        $inOrder = ['rows' => [], 'installing' => []];
        foreach (['rows', 'installing'] as $list) {
            foreach ($found[$list] as $id) {
                if (!$read->drawsInFull($id)) {
                    $inOrder[$list][] = $id;
                } elseif (isset($byId[$id])) {
                    $inOrder[$list][] = $byId[$id];
                }
            }
        }

        return ['total' => $found['total'], 'page' => $found['page'], 'rows' => $inOrder['rows'], 'installing' => $inOrder['installing']];
    }
}
