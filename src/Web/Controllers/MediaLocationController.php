<?php

declare(strict_types=1);

namespace App\Web\Controllers;

use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\PathNormalizer;
use App\Core\Utils\ResultHandler;
use App\Library\Libraries\Location\MediaLocationMove;
use App\Library\Libraries\Location\MediaLocationMovePreview;
use App\Library\Libraries\Location\MediaLocationMover;
use App\Tasks\Execution\TaskHandler;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\System\ChangeMediaLocationSystemTask;
use App\Web\Http\Request;
use App\Web\Http\Response;
use App\Web\Templating\ViewRenderer;

/**
 * The Change Media Location dialog of the Libraries settings page, and the question the path
 * dialog asks when an edited path leaves indexed files behind.
 *
 * The preview is a partial rendered from {@see MediaLocationMover::preview()}. The move runs as
 * the Change Media Location task, which repeats the preview, waits for every other job and is
 * recorded on the Tasks page. docs/PATHS.md "Change Media Location" is the design.
 */
final class MediaLocationController
{
    public function __construct(
        private readonly MediaLocationMover $mover,
        private readonly TaskHandler        $taskHandler,
        private readonly TaskRegistry       $taskRegistry,
        private readonly ViewRenderer       $viewRenderer,
        private readonly ResultHandler      $resultHandler,
        private readonly LoggerInterface    $logger,
    ) {}

    /**
     * What moving `old_prefix` to `new_prefix` would do, as the dialog's preview partial.
     *
     * POST /settings/libraries/media-location/preview
     *
     * It samples {@see MediaLocationMover::QUICK_SAMPLE_TOTAL} files so it answers within the
     * request time limit on a slow mount, and the task samples the full set before it writes.
     * A refused or unreadable move still answers 200 with the reason in the partial, because
     * the reason is what the dialog shows.
     */
    public function preview(Request $request): Response
    {
        $move = $this->moveFrom($request);
        if ($move->isFailure()) {
            return Response::html($this->previewHtml(null, ReaderMessage::of($move)));
        }

        $preview = $this->mover->preview($move->getValue(), MediaLocationMover::QUICK_SAMPLE_TOTAL)->log($this->resultHandler, __METHOD__);
        if ($preview->isFailure()) {
            $this->logger->warning('preview failed error=' . $preview->getMessage(), LogCategory::forClass(self::class));

            return Response::html($this->previewHtml(null, 'The preview could not be read. ' . ReaderMessage::of($preview)));
        }

        return Response::html($this->previewHtml($preview->getValue(), ''));
    }

    /**
     * Queues the Change Media Location task for `old_prefix` and `new_prefix`, scoped to the
     * library `library_id` names, or to every library when it is 0 or absent.
     *
     * POST /settings/libraries/media-location/move
     *
     * The task repeats the preview before it writes, so a move the dialog showed as ready
     * that has since become refused fails as a job rather than running.
     */
    public function move(Request $request): Response
    {
        $move = $this->moveFrom($request);
        if ($move->isFailure()) {
            $this->logger->notice('move refused error=' . $move->getMessage(), LogCategory::forClass(self::class));
            return Response::json(['ok' => false, 'error' => ReaderMessage::of($move)], 400);
        }
        $pair = $move->getValue();

        $launch = $this->taskHandler->launch([
            'task_key'       => $this->taskRegistry->keyFor(ChangeMediaLocationSystemTask::class),
            'options'        => ['old_prefix' => $pair->oldPrefix, 'new_prefix' => $pair->newPrefix, 'library_id' => $pair->libraryId],
            'target_summary' => $pair->oldPrefix . ' to ' . $pair->newPrefix,
            'trigger_source' => 'manual',
        ])->asAnswer()->log($this->resultHandler, __METHOD__);
        if ($launch->isFailureOrNoOp()) {
            $this->logger->notice('move could not be queued error=' . $launch->getMessage(), LogCategory::forClass(self::class));

            return Response::json(['ok' => false, 'error' => ReaderMessage::of($launch)], 400);
        }

        $job = $launch->getValue();

        return Response::json([
            'ok'     => true,
            'job_id' => is_array($job) ? Cast::toInt($job['job_id'] ?? 0) : 0,
        ]);
    }

    /**
     * How many live files an edit of a library path from `orig_path` to `path` leaves indexed
     * at the old path. The path dialog asks whether the files moved only when it is above zero.
     *
     * POST /settings/libraries/media-location/files-left-behind
     */
    public function filesLeftBehind(Request $request): Response
    {
        $body = $request->getBodyParams();
        $oldPath = PathNormalizer::normalize(trim(Cast::toString($body['orig_path'] ?? '')));
        $newPath = PathNormalizer::normalize(trim(Cast::toString($body['path'] ?? '')));

        $count = $this->mover->filesLeftBehind($oldPath, $newPath)->log($this->resultHandler, __METHOD__);
        if ($count->isFailure()) {
            $this->logger->warning('filesLeftBehind failed error=' . $count->getMessage(), LogCategory::forClass(self::class));
            return Response::json(['ok' => false, 'error' => ReaderMessage::of($count)], 500);
        }

        return Response::json([
            'ok'       => true,
            'files'    => $count->getValue(),
            'old_path' => $oldPath,
            'new_path' => $newPath,
        ]);
    }

    /** @return Result<MediaLocationMove> */
    private function moveFrom(Request $request): Result
    {
        $body = $request->getBodyParams();

        return MediaLocationMove::fromInput(
            Cast::toString($body['old_prefix'] ?? ''),
            Cast::toString($body['new_prefix'] ?? ''),
            Cast::toInt($body['library_id'] ?? 0),
        )->log($this->resultHandler, __METHOD__);
    }

    private function previewHtml(?MediaLocationMovePreview $preview, string $error): string
    {
        return $this->viewRenderer->render('partials/settings/libraries/media-location-preview.php', [
            'preview' => $preview,
            'error'   => $error,
        ]);
    }
}
