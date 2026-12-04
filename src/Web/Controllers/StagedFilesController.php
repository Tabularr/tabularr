<?php

declare(strict_types=1);

namespace App\Web\Controllers;

use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\ReaderMessage;
use App\Core\Utils\Cast;
use App\Core\Utils\ResultHandler;
use App\Tasks\Staging\StagedOutputDecisions;
use App\Tasks\Staging\StagedOutputRepository;
use App\Web\Http\ApiResponder;
use App\Web\Http\Request;
use App\Web\Http\Response;

/**
 * Accept, Reject and Allow Again, and the rejected count the Run Task panel shows.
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
    ) {}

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

    /** POST /ui/tasks/{id}/allow-again with `media_file_id`, from the monitor's Skipped tab. */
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
