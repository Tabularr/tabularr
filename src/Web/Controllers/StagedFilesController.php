<?php

declare(strict_types=1);

namespace App\Web\Controllers;

use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\ResultHandler;
use App\Tasks\Execution\ItemsAdjustment;
use App\Tasks\Execution\StagedRerun;
use App\Tasks\Execution\TaskFirstScanGate;
use App\Tasks\Execution\TimelineAdjustment;
use App\Tasks\Staging\StagedOutputDecisions;
use App\Tasks\Staging\StagedOutputRepository;
use App\Web\Http\ApiResponder;
use App\Web\Http\Request;
use App\Web\Http\Response;

/**
 * Accept, Reject, Allow Again, Run Again with Other Options, the timeline a task's output is
 * adjusted on, such as Adjust Cuts on a staged split and Choose Where to Cut on a file the split
 * skipped, the items a person keeps, leaves out, or orders in Choose Items, and the rejected count
 * the Run Task panel shows.
 *
 * None of these routes is public, so AuthGuard protects them like every other page.
 */
class StagedFilesController
{
    public function __construct(
        private readonly StagedOutputDecisions  $decisions,
        private readonly StagedOutputRepository $stagedOutputs,
        private readonly ResultHandler          $resultHandler,
        private readonly LoggerInterface        $logger,
        private readonly StagedRerun            $rerun,
        private readonly TimelineAdjustment     $timeline,
        private readonly ItemsAdjustment        $items,
    ) {}

    /** GET /ui/items/staged/{id}: what the Choose Items dialog lists for a staged output. */
    public function stagedItems(Request $request): Response
    {
        return $this->answer($this->items->forStaged($request->getRouteId() ?? 0), 'items_refused');
    }

    /**
     * POST /ui/items/staged/{id} with `items`, each `{id, kept}` in the person's order, and `then`:
     * runs the task again for the staged output with the person's items.
     */
    public function applyStagedItems(Request $request): Response
    {
        $chosen = [];
        foreach (Cast::toList($request->getBodyParam('items', [])) as $item) {
            if (is_array($item) && is_string($item['id'] ?? null) && is_bool($item['kept'] ?? null)) {
                $chosen[] = ['id' => $item['id'], 'kept' => $item['kept']];
            }
        }
        $then = Cast::toString($request->getBodyParam('then', TimelineAdjustment::THEN_WAIT));

        return $this->answer($this->items->applyStaged($request->getRouteId() ?? 0, $chosen, $then), 'items_apply_failed');
    }

    /** GET /ui/timeline/staged/{id}: what the timeline dialog draws for a staged output. */
    public function stagedTimeline(Request $request): Response
    {
        return $this->answer($this->timeline->forStaged($request->getRouteId() ?? 0), 'timeline_refused');
    }

    /**
     * POST /ui/timeline/staged/{id} with `cuts_ms`, `episodes`, and `then`, or for a timeline of
     * stretches to cut out `trims_ms`, each a start and an end, and the dialog's `exact_cuts`: runs
     * the task again for the staged output with the person's marks.
     */
    public function applyStagedTimeline(Request $request): Response
    {
        [$cuts, $episodes, $then] = $this->timelineBody($request);
        $trims = [];
        foreach (Cast::toList($request->getBodyParam('trims_ms', [])) as $trim) {
            if (is_array($trim) && is_numeric($trim[0] ?? null) && is_numeric($trim[1] ?? null)) {
                $trims[] = [Cast::toInt($trim[0]), Cast::toInt($trim[1])];
            }
        }

        return $this->answer($this->timeline->applyStaged($request->getRouteId() ?? 0, $cuts, $episodes, $then, $trims, self::exactCuts($request)), 'timeline_apply_failed');
    }

    /** GET /ui/timeline/skipped with `job_id` and `file_id`: what the dialog draws for a skipped file. */
    public function skippedTimeline(Request $request): Response
    {
        return $this->answer($this->timeline->forSkipped(Cast::toInt($request->getQueryParam('job_id', 0)), Cast::toInt($request->getQueryParam('file_id', 0))), 'timeline_refused');
    }

    /**
     * POST /ui/timeline/skipped with `job_id`, `file_id`, `cuts_ms`, `episodes`, `then`, and
     * `exact_cuts`: runs the task on the skipped file with the person's marks.
     */
    public function applySkippedTimeline(Request $request): Response
    {
        [$cuts, $episodes, $then] = $this->timelineBody($request);

        return $this->answer($this->timeline->applySkipped(
            Cast::toInt($request->getBodyParam('job_id', 0)),
            Cast::toInt($request->getBodyParam('file_id', 0)),
            $cuts,
            $episodes,
            $then,
            self::exactCuts($request),
        ), 'timeline_apply_failed');
    }

    /** The dialog's Exact Cuts switch, or null when the post carries none. */
    private static function exactCuts(Request $request): ?bool
    {
        $value = $request->getBodyParam('exact_cuts');

        return $value === null ? null : Cast::toBool($value);
    }

    /** GET /ui/timeline/offered with `file_id`: whether the file menu offers Episode Cuts on the file. */
    public function timelineOffered(Request $request): Response
    {
        $result = $this->timeline->offeredFor(Cast::toInt($request->getQueryParam('file_id', 0)))->log($this->resultHandler, __METHOD__);
        if ($result->isFailure()) {
            return ApiResponder::error(ReaderMessage::of($result), 500, 'timeline_unread');
        }

        return ApiResponder::ok(['offered' => $result->getValue() === true]);
    }

    /**
     * GET /ui/timeline/keyframes with `at`, and `staged_id` or `file_id`: the keyframes near a mark
     * in the original of a staged output or in a library file, from twice as far around with `wide`, with
     * `indexed` as an earlier answer gave it, and with `opens` for the read the dialog opens with.
     */
    public function timelineKeyframes(Request $request): Response
    {
        $indexed = $request->getQueryParam('indexed');
        $result = $this->timeline->keyframes(
            Cast::toInt($request->getQueryParam('staged_id', 0)),
            Cast::toInt($request->getQueryParam('file_id', 0)),
            Cast::toFloat($request->getQueryParam('at', 0)),
            Cast::toBool($request->getQueryParam('wide', false)),
            $indexed === null ? null : Cast::toBool($indexed),
            Cast::toBool($request->getQueryParam('opens', false)),
        );

        return $this->answer($result, 'keyframes_unread');
    }

    /**
     * The marks, episodes, and Apply's choice a timeline post carries.
     *
     * @return array{list<int>, list<int>, string}
     */
    private function timelineBody(Request $request): array
    {
        $numbers = static fn(mixed $value): array => array_values(array_map(Cast::toInt(...), array_filter(Cast::toListFromJsonOrCsv($value), is_numeric(...))));

        return [
            $numbers($request->getBodyParam('cuts_ms', [])),
            $numbers($request->getBodyParam('episodes', [])),
            Cast::toString($request->getBodyParam('then', TimelineAdjustment::THEN_WAIT)),
        ];
    }

    /** @param Result<mixed> $result */
    private function answer(Result $result, string $code): Response
    {
        $result = $result->log($this->resultHandler, __METHOD__);
        if ($result->isFailureOrNoOp()) {
            return ApiResponder::error(ReaderMessage::of($result), $result->isFileNotFoundFailure() ? 404 : 400, $code);
        }
        $value = $result->getValue();

        return ApiResponder::ok(is_array($value) ? $value : []);
    }

    /**
     * GET /ui/staged/rerun-options with `ids`: what Run Again with Other Options opens the Run Task
     * dialog with for those staged rows, their task, options, and originals.
     */
    public function rerunOptions(Request $request): Response
    {
        $ids = Cast::toUniquePositiveIntList(Cast::toListFromJsonOrCsv($request->getQueryParam('ids', [])));
        $result = $this->rerun->form($ids)->log($this->resultHandler, __METHOD__);
        if ($result->isFailure()) {
            return ApiResponder::error(ReaderMessage::of($result), $result->isFileNotFoundFailure() ? 404 : 400, 'staged_rerun_refused');
        }

        return ApiResponder::ok($result->getValue());
    }

    /**
     * POST /ui/staged/rerun with `ids`, `options`, and for Edit Tracks `preset_ids`: runs the task
     * again for those staged rows, and the new outputs take the old ones' places once they exist.
     */
    public function rerun(Request $request): Response
    {
        $ids = Cast::toUniquePositiveIntList(Cast::toListFromJsonOrCsv($request->getBodyParam('ids')));
        $options = $request->getBodyParam('options', []);
        $result = $this->rerun->launch(
            $ids,
            is_array($options) ? array_filter($options, is_string(...), ARRAY_FILTER_USE_KEY) : [],
            Cast::toUniquePositiveIntList(Cast::toListFromJsonOrCsv($request->getBodyParam('preset_ids', []))),
            [],
            Cast::toBool($request->getBodyParam(TaskFirstScanGate::ACKNOWLEDGED_INPUT, false)),
        )->log($this->resultHandler, __METHOD__);
        if ($result->isFailureOrNoOp()) {
            return ApiResponder::error(ReaderMessage::of($result), $result->isFileNotFoundFailure() ? 404 : 400, 'staged_rerun_failed');
        }
        /** @var array<string, mixed> $value */
        $value = is_array($result->getValue()) ? $result->getValue() : [];

        return ApiResponder::ok($value);
    }

    /** POST /ui/staged/accept with `ids`, the staged rows to install. */
    public function accept(Request $request): Response
    {
        $ids = Cast::toUniquePositiveIntList(Cast::toListFromJsonOrCsv($request->getBodyParam('ids')));
        if ($ids === []) {
            $this->logger->notice('accept: no staged IDs posted.', LogCategory::forClass(self::class));
            return ApiResponder::error('Choose at least one staged file to accept.', 400, 'validation_error');
        }

        $result = $this->decisions->accept($ids)->log($this->resultHandler, __METHOD__);
        if ($result->isFailureOrNoOp()) {
            return ApiResponder::error(ReaderMessage::of($result), 400, 'staged_accept_failed');
        }

        return ApiResponder::ok(['job_ids' => $result->getValue()]);
    }

    /**
     * POST /ui/staged/reject with `ids`, `skip` to skip the originals on later runs, and
     * `trash_only` when the page said the outputs go to the trash.
     */
    public function reject(Request $request): Response
    {
        $ids = Cast::toUniquePositiveIntList(Cast::toListFromJsonOrCsv($request->getBodyParam('ids')));
        if ($ids === []) {
            $this->logger->notice('reject: no staged IDs posted.', LogCategory::forClass(self::class));
            return ApiResponder::error('Choose at least one staged file to reject.', 400, 'validation_error');
        }
        $skip = Cast::toBool($request->getBodyParam('skip', false));

        $trashOnly = Cast::toBool($request->getBodyParam('trash_only', false));

        $result = $this->decisions->reject($ids, $skip, $trashOnly)->log($this->resultHandler, __METHOD__);
        if ($result->isFailure()) {
            return ApiResponder::error(ReaderMessage::of($result), 500, 'staged_reject_failed');
        }

        return ApiResponder::ok(['rejected' => $result->getValue()]);
    }

    /**
     * POST /ui/tasks/{id}/allow-again with `media_file_id`, from a task monitor row: the row of the
     * run that staged a rejected file, or the row of a later run that passed over it.
     */
    public function allowAgain(Request $request): Response
    {
        $jobId = $request->getRouteId() ?? 0;
        $mediaFileId = Cast::toInt($request->getBodyParam('media_file_id', 0));
        if ($jobId < 1 || $mediaFileId < 1) {
            $this->logger->notice('allowAgain: invalid task or file ID.', LogCategory::forClass(self::class));
            return ApiResponder::error('Invalid task or file ID.', 400, 'validation_error');
        }

        $result = $this->decisions->allowAgain($jobId, $mediaFileId)->log($this->resultHandler, __METHOD__);
        if ($result->isFailure()) {
            return ApiResponder::error(ReaderMessage::of($result), $result->isFileNotFoundFailure() ? 404 : 500, 'allow_again_failed');
        }
        $this->logger->info(sprintf('Allowed file #%d again for the task of run #%d.', $mediaFileId, $jobId), LogCategory::forClass(self::class));

        return ApiResponder::ok(['allowed' => $result->getValue()]);
    }

    /**
     * GET /ui/staged/rejections with `task_key`, `file_ids` and `folders`: how many of the
     * chosen files that task skips because they were rejected.
     */
    public function rejectionCount(Request $request): Response
    {
        $taskKey = trim($request->getStringQuery('task_key'));
        if ($taskKey === '') {
            $this->logger->notice('rejectionCount: no task_key.', LogCategory::forClass(self::class));
            return ApiResponder::error('task_key is required.', 400, 'validation_error');
        }
        $folders = [];
        foreach (Cast::toListFromJsonOrCsv($request->getQueryParam('folders', [])) as $folder) {
            $folder = Cast::toString($folder);
            if (trim($folder) !== '') {
                $folders[] = $folder;
            }
        }

        $result = $this->stagedOutputs->countRejections($taskKey, Cast::toUniquePositiveIntList(Cast::toListFromJsonOrCsv($request->getQueryParam('file_ids', []))), $folders)
            ->log($this->resultHandler, __METHOD__);
        if ($result->isFailure()) {
            return ApiResponder::error(ReaderMessage::of($result), 500, 'rejection_count_failed');
        }

        return ApiResponder::ok(['count' => $result->getValue()]);
    }

}
