<?php

declare(strict_types=1);

namespace App\Web\Controllers;

use App\Config\SettingsRegistry;
use App\Core\Files\ChunkReceipt;
use App\Core\Files\ChunkStatus;
use App\Core\Files\UnreachableRootGuard;
use App\Core\Files\UploadStaging;
use App\Core\Files\WritePolicy;
use App\Core\Files\WriteRefusal;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\ReaderMessage;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\MediaServer\Notify\AskConnectionsOptionsResolver;
use App\Tasks\Execution\Models\JobLifecycle;
use App\Tasks\Execution\TaskHandler;
use App\Tasks\Execution\TaskLifecycleService;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Jobs\TaskJob;
use App\Tasks\Jobs\TaskJobRepository;
use App\Tasks\Plans\UploadConflictPolicy;
use App\Tasks\Plans\UploadPlan;
use App\Tasks\User\Manage\UploadFiles;
use App\Web\Http\Request;
use App\Web\Http\Response;
use App\Web\Services\UploadPlanBuilder;
use App\Web\Templating\ViewRenderer;

/**
 * Uploads from a browser into a library folder. See docs/BROWSER_UPLOAD.md.
 *
 * The launch validates the whole upload, creates one empty staging file per file and
 * queues Upload Files, whose run waits for the bytes. The browser then sends each file as
 * a sequence of chunks, and every chunk is checked on arrival. Cancel stops the task and
 * deletes every staging file of the upload.
 *
 * The chunk endpoint serves one PUT per 4 MiB, so it releases the session lock first. PHP
 * holds that lock for the whole request, and a chunk crossing a slow link would otherwise
 * stall every other request of the same browser.
 *
 * The dialog asks {@see conflicts()} which chosen names are already in the folder as soon
 * as files are chosen, so it can mark them before the launch refuses the upload.
 *
 * None of these routes is in `PublicRouteRegistry`, so `AuthGuard` covers all of them, and
 * the kernel's CSRF check covers every POST and PUT.
 */
final class UploadController
{
    /** The request header carrying a chunk's CRC-32 as 8 hex digits. */
    public const string CHECKSUM_HEADER = 'X-Upload-Checksum';

    public function __construct(
        private readonly UploadPlanBuilder                $uploadPlanBuilder,
        private readonly UploadStaging                    $uploadStaging,
        private readonly TaskHandler                      $taskHandler,
        private readonly TaskJobRepository                $taskJobRepository,
        private readonly TaskLifecycleService             $taskLifecycleService,
        private readonly ViewRenderer                     $viewRenderer,
        private readonly AskConnectionsOptionsResolver $askConnectionsOptions,
        private readonly WritePolicy                      $writePolicy,
        private readonly ResultHandler                    $resultHandler,
        private readonly LoggerInterface                  $logger,
        private readonly TaskRegistry $taskRegistry,
        private readonly UnreachableRootGuard $rootGuard,
    ) {}

    /** GET /partials/ctx-dialog/upload?folder_path=… renders the upload dialog for one folder. */
    public function dialogPartial(Request $request): Response
    {
        $folderPath = PathNormalizer::normalize($request->getStringQuery('folder_path'));
        $this->logger->debug('dialogPartial: folder=' . LogText::path($folderPath), LogCategory::forClass(self::class));

        $askConnectionsData = $this->askConnectionsOptions->resolve([$folderPath]);
        $verdict = $this->writePolicy->verdictFor($folderPath);
        // A folder outside every library is refused before the disk is asked about it, so a
        // request never makes the server reach a path, or a share on another computer, it names.
        $outside = $folderPath === '' ? '' : $this->uploadPlanBuilder->outsideLibrariesRefusal($folderPath);

        return Response::html($this->viewRenderer->render('partials/ctx-dialog-upload.php', [
            'folderPath'                => $folderPath,
            'refusal'                   => $folderPath === '' ? 'No folder was chosen.' : ($outside !== '' ? $outside : $verdict->message),
            'refusedByLibraryAccess'    => $folderPath !== '' && $outside === '' && $verdict->refusal === WriteRefusal::GlobalReadOnly,
            'maxFiles'                  => SettingsRegistry::UPLOAD_MAX_FILES,
            'trashRefusal'              => $folderPath === '' || $outside !== '' ? '' : $this->uploadPlanBuilder->trashRefusal($folderPath),
            'askConnectionsData'        => $askConnectionsData,
            'askConnectionsDefaultChecked' => $askConnectionsData['enabled'],
        ]));
    }

    /** POST /ui/upload validates an upload, stages it and queues the task that receives it. */
    public function launch(Request $request): Response
    {
        $built = $this->uploadPlanBuilder->build(
            trim($request->getStringInput('destination_dir')),
            array_values((array) $request->getBodyParam('files', [])),
            Cast::toBool($request->getBodyParam('ask_connections_to_rescan', false)),
            UploadConflictPolicy::fromInput($request->getBodyParam('on_conflict')),
            Cast::toBool($request->getBodyParam('trash_replaced', false)),
        );
        if ($built->isFailure()) {
            $this->logger->notice('Upload refused: ' . $built->getMessage(), LogCategory::forClass(self::class));
            return Response::json(['ok' => false, 'error' => ReaderMessage::of($built)], 400);
        }

        $summary = $built->getValue();
        $plan = UploadPlan::fromArray($summary['plan'])->log($this->resultHandler, __METHOD__);
        $uploadPlan = $plan->isSuccess() ? $plan->getValue() : null;
        if (!$uploadPlan instanceof UploadPlan) {
            $this->logger->error('The upload plan the builder produced does not validate: ' . $plan->getMessage(), LogCategory::forClass(self::class));
            return Response::json(['ok' => false, 'error' => 'The upload could not be prepared.'], 500);
        }

        // The staging files exist before the task does, so a worker that starts at once
        // finds them rather than an upload that looks canceled.
        foreach ($uploadPlan->entries() as $entry) {
            $created = $this->uploadStaging->create($uploadPlan->stagingPathFor($entry), $entry->size)
                ->log($this->resultHandler, __METHOD__);
            if ($created->isFailure()) {
                $this->discardAll($uploadPlan);
                $this->logger->error('Upload staging failed: ' . $created->getMessage(), LogCategory::forClass(self::class));
                return Response::json(['ok' => false, 'error' => 'The folder could not receive the upload.'], 500);
            }
        }

        $launch = $this->taskHandler->launch([
            'task_key'        => $this->taskRegistry->keyFor(UploadFiles::class),
            'plan'           => $summary['plan'],
            'trigger_source' => 'manual',
        ])->asAnswer()->log($this->resultHandler, __METHOD__);
        $jobId = Cast::toInt(((array) ($launch->isSuccess() ? $launch->getValue() : []))['job_id'] ?? 0);
        if ($launch->isFailureOrNoOp() || $jobId < 1) {
            $this->discardAll($uploadPlan);
            $this->logger->notice('Upload could not be queued: ' . $launch->getMessage(), LogCategory::forClass(self::class));
            return Response::json(['ok' => false, 'error' => ReaderMessage::of($launch)], 400);
        }

        $this->logger->info(sprintf(
            'Queued upload #%d of %s, %s, into %s.',
            $jobId,
            CountFormatter::withNoun($summary['files'], 'file', 'files'),
            CountFormatter::withNoun($summary['bytes'], 'byte', 'bytes'),
            LogText::path($uploadPlan->destinationDir),
        ), LogCategory::forClass(self::class));

        return Response::json([
            'ok'   => true,
            'data' => [
                'job_id'      => $jobId,
                'chunk_bytes' => SettingsRegistry::UPLOAD_CHUNK_BYTES,
                'files'       => $summary['files'],
                'bytes'       => $summary['bytes'],
            ],
        ]);
    }

    /**
     * POST /ui/upload/conflicts lists the chosen names already in the folder, with the name
     * each would take under Keep Both.
     */
    public function conflicts(Request $request): Response
    {
        $listed = $this->uploadPlanBuilder->conflicts(
            trim($request->getStringInput('destination_dir')),
            array_values((array) $request->getBodyParam('names', [])),
        )->log($this->resultHandler, __METHOD__);
        if ($listed->isFailure()) {
            return Response::json(['ok' => false, 'error' => ReaderMessage::of($listed)], 400);
        }

        return Response::json(['ok' => true, 'data' => ['conflicts' => $listed->getValue()]]);
    }

    /** PUT /ui/upload/{id}/{index}?offset=N appends one chunk to one file of an upload. */
    public function chunk(Request $request): Response
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }

        $jobId = $request->getIntRoute('id');
        $index = $request->getIntRoute('index', -1);
        $offset = Cast::toIntOrNull($request->getQueryParam('offset'));
        $checksum = strtolower(trim($request->getHeader(self::CHECKSUM_HEADER, '') ?? ''));
        if ($offset === null || $offset < 0 || preg_match('/^[0-9a-f]{8}$/', $checksum) !== 1) {
            $this->logger->notice(sprintf('Chunk refused for upload #%d: no valid offset or checksum.', $jobId), LogCategory::forClass(self::class));
            return Response::json(['ok' => false, 'error' => 'The chunk carries no valid offset or checksum.'], 400);
        }

        $plan = $this->activeUpload($jobId);
        if ($plan instanceof Response) {
            return $plan;
        }

        $entry = $plan->entryAt($index);
        if ($entry === null) {
            $this->logger->notice(sprintf('Chunk refused for upload #%d: no file %d.', $jobId, $index), LogCategory::forClass(self::class));
            return Response::json(['ok' => false, 'error' => 'This upload has no such file.'], 400);
        }

        // The staging file is asked first, a share from a child, so a silent share answers 503
        // at once and the sender retries. Each chunk asks again rather than waiting out a mark.
        $stagingPath = $plan->stagingPathFor($entry);
        $this->rootGuard->retryNow([$stagingPath]);
        if ($this->rootGuard->fileExists($stagingPath) === null) {
            $this->logger->notice(sprintf('Chunk for upload #%d waits: the drive that holds %s is not answering.', $jobId, LogText::path($stagingPath)), LogCategory::forClass(self::class));
            return Response::json(['ok' => false, 'error' => 'The drive that holds this folder is not answering.'], 503);
        }

        $input = fopen('php://input', 'rb');
        if ($input === false) {
            $this->logger->error(sprintf('The body of a chunk for upload #%d could not be opened.', $jobId), LogCategory::forClass(self::class));
            return Response::json(['ok' => false, 'error' => 'The chunk could not be read.'], 500);
        }
        $appended = $this->uploadStaging->append(
            $plan->stagingPathFor($entry),
            $entry->size,
            $offset,
            $input,
            $checksum,
            Cast::toIntOrNull($request->getHeader('Content-Length')),
        )->log($this->resultHandler, __METHOD__);
        fclose($input);

        if ($appended->isFileNotFoundFailure()) {
            $this->logger->notice(sprintf('Chunk refused for upload #%d: %s', $jobId, $appended->getMessage()), LogCategory::forClass(self::class));
            return Response::json(['ok' => false, 'error' => ReaderMessage::of($appended)], 410);
        }
        if ($appended->isInvalidArgumentFailure()) {
            $this->logger->notice(sprintf('Chunk refused for upload #%d: %s', $jobId, $appended->getMessage()), LogCategory::forClass(self::class));
            return Response::json(['ok' => false, 'error' => ReaderMessage::of($appended)], 400);
        }
        if ($appended->isFailure()) {
            $this->logger->error(sprintf('Chunk for upload #%d could not be written: %s', $jobId, $appended->getMessage()), LogCategory::forClass(self::class));
            return Response::json(['ok' => false, 'error' => 'The server could not write the file. The disk may be full.'], 500);
        }

        $receipt = $appended->getValue();
        if (!$receipt instanceof ChunkReceipt) {
            $this->logger->error(sprintf('Chunk for upload #%d produced no receipt.', $jobId), LogCategory::forClass(self::class));
            return Response::json(['ok' => false, 'error' => 'The chunk could not be recorded.'], 500);
        }

        return $this->receiptResponse($jobId, $receipt);
    }

    /** POST /ui/upload/{id}/cancel stops an upload and deletes every file it had not finished. */
    public function cancel(Request $request): Response
    {
        $jobId = $request->getIntRoute('id');
        $job = $this->uploadJob($jobId);
        if ($job === null) {
            $this->logger->notice('Cancel refused: #' . $jobId . ' is not an upload.', LogCategory::forClass(self::class));
            return Response::json(['ok' => false, 'error' => 'There is no such upload.'], 404);
        }

        // The task first, so its worker cannot rename a file into place after the files are
        // deleted.
        $this->taskLifecycleService->cancel($jobId)->asAnswer()->log($this->resultHandler, __METHOD__);

        $plan = UploadPlan::fromArray($job->plan())->log($this->resultHandler, __METHOD__);
        $uploadPlan = $plan->isSuccess() ? $plan->getValue() : null;
        if ($uploadPlan instanceof UploadPlan) {
            $this->discardAll($uploadPlan);
        }
        $this->logger->info('Canceled upload #' . $jobId . '.', LogCategory::forClass(self::class));

        return Response::json(['ok' => true]);
    }

    /**
     * The plan of an upload that may still receive bytes, or the response that refuses the
     * chunk.
     *
     * An upload whose task has finished or been canceled deletes its staging files here,
     * because a task canceled from the task monitor is stopped outright and cannot.
     */
    private function activeUpload(int $jobId): UploadPlan|Response
    {
        $job = $this->uploadJob($jobId);
        if ($job === null) {
            $this->logger->notice('Chunk refused: #' . $jobId . ' is not an upload.', LogCategory::forClass(self::class));
            return Response::json(['ok' => false, 'error' => 'There is no such upload.'], 404);
        }

        $plan = UploadPlan::fromArray($job->plan());
        $uploadPlan = $plan->isSuccess() ? $plan->getValue() : null;
        if (!$uploadPlan instanceof UploadPlan) {
            // The plan was checked when the job was made, so one that fails now is a fault.
            $plan->withLogLevel(LogLevel::Error)->log($this->resultHandler, __METHOD__);
            $this->logger->notice('Upload #' . $jobId . ' carries a plan that does not validate.', LogCategory::forClass(self::class));
            return Response::json(['ok' => false, 'error' => 'This upload cannot receive files.'], 409);
        }
        $plan->log($this->resultHandler, __METHOD__);

        $status = JobLifecycle::tryFrom($job->status);
        if ($job->cancelRequestedAt !== null || $status === null || $status->isTerminal()) {
            $this->discardAll($uploadPlan);
            $this->logger->notice(sprintf('Chunk refused: upload #%d is %s.', $jobId, $job->status), LogCategory::forClass(self::class));
            return Response::json(['ok' => false, 'error' => 'This upload was canceled or has ended.'], 410);
        }

        return $uploadPlan;
    }

    private function uploadJob(int $jobId): ?TaskJob
    {
        if ($jobId < 1) {
            return null;
        }

        $result = $this->taskJobRepository->getById($jobId)->log($this->resultHandler, __METHOD__);
        if ($result->isFailure()) {
            return null;
        }
        $job = $result->getValue();

        return $job instanceof TaskJob && $job->taskKey === $this->taskRegistry->keyFor(UploadFiles::class) ? $job : null;
    }

    private function discardAll(UploadPlan $plan): void
    {
        foreach ($plan->entries() as $entry) {
            $this->uploadStaging->discard($plan->stagingPathFor($entry));
        }
    }

    private function receiptResponse(int $jobId, ChunkReceipt $receipt): Response
    {
        $data = ['received' => $receipt->received, 'complete' => $receipt->complete];

        if ($receipt->status === ChunkStatus::OffsetMismatch) {
            $this->logger->debug(sprintf('Upload #%d resyncs at byte %d.', $jobId, $receipt->received), LogCategory::forClass(self::class));
            return Response::json(['ok' => false, 'error' => 'The file continues at a different byte.', 'data' => $data], 409);
        }
        if ($receipt->status === ChunkStatus::ChecksumMismatch) {
            $this->logger->notice(sprintf('Upload #%d sent a damaged chunk; it is sent again.', $jobId), LogCategory::forClass(self::class));
            return Response::json(['ok' => false, 'error' => 'The chunk arrived damaged.', 'data' => $data], 422);
        }

        return Response::json(['ok' => true, 'data' => $data]);
    }
}
