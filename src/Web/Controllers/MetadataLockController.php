<?php

declare(strict_types=1);

namespace App\Web\Controllers;

use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\ReaderMessage;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\MediaServer\MetadataLocks\FieldLockRepository;
use App\MediaServer\MetadataLocks\LockTargetRepository;
use App\MediaServer\MetadataLocks\TitleLocks;
use App\Tasks\Execution\TaskHandler;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\User\Metadata\LockUndoLauncher;
use App\Tasks\User\Metadata\UnlockMetadataInPlex;
use App\Web\Http\ApiResponder;
use App\Web\Http\Request;
use App\Web\Http\Response;
use App\Web\Templating\ViewRenderer;

/** What the Sources tab says of the locks the app set on a title, its Unlock, and the undo of a lock run. */
final class MetadataLockController
{
    public function __construct(
        private readonly FieldLockRepository $records,
        private readonly LockTargetRepository $targets,
        private readonly TaskHandler $taskHandler,
        private readonly TaskRegistry $taskRegistry,
        private readonly LockUndoLauncher $undoLauncher,
        private readonly ViewRenderer $viewRenderer,
        private readonly ResultHandler $resultHandler,
        private readonly LoggerInterface $logger,
    ) {}

    /** GET /partials/title/{id}/metadata-locks?source=, nothing where the app locked nothing there. */
    public function block(Request $request): Response
    {
        $titleId = $request->getRouteId();

        return $titleId === null ? Response::html('', 400) : $this->blockResponse($titleId, $request->getStringQuery('source'));
    }

    /** POST /ui/title/{id}/metadata-locks/unlock, the task for this title alone. */
    public function unlock(Request $request): Response
    {
        $titleId = $request->getRouteId();
        if ($titleId === null) {
            return Response::html('', 400);
        }
        $source = $request->getStringQuery('source');
        $folder = $this->targets->titlePath($titleId)->log($this->resultHandler, __METHOD__);
        if ($folder->isFailure() || $folder->getValue() === '') {
            return $this->blockResponse($titleId, $source, 'The series or movie could not be read.', true);
        }
        $launched = $this->taskHandler->launch([
            'task_key'       => $this->taskRegistry->keyFor(UnlockMetadataInPlex::class),
            'target_paths'   => [$folder->getValue()],
            'trigger_source' => 'manual',
        ])->log($this->resultHandler, __METHOD__);
        if ($launched->isFailure()) {
            $this->logger->notice('Unlock Metadata was not queued title=' . $titleId . ' error=' . $launched->getMessage(), LogCategory::forClass(self::class));
        }

        return $launched->isFailure()
            ? $this->blockResponse($titleId, $source, ReaderMessage::of($launched), true)
            : $this->blockResponse($titleId, $source, NameMark::fromStars('*Unlock Titles and Summaries in Media Servers* is queued for this series or movie.'));
    }

    /** POST /ui/tasks/{id}/undo-lock */
    public function undo(Request $request): Response
    {
        $id = $request->getRouteId() ?? 0;
        $result = $this->undoLauncher->launch($id)->asAnswer()->log($this->resultHandler, __METHOD__);
        if ($result->isFailureOrNoOp()) {
            $this->logger->notice(NameMark::fromStars('*Undo Lock* failed id=') . $id . ' error=' . $result->getMessage(), LogCategory::forClass(self::class));

            return ApiResponder::error(ReaderMessage::of($result), $result->isFileNotFoundFailure() ? 404 : 400, 'task_undo_failed');
        }
        /** @var array<string, mixed> $value */
        $value = $result->getValue();

        return ApiResponder::ok($value);
    }

    private function blockResponse(int $titleId, string $source, string $notice = '', bool $failed = false): Response
    {
        $locks = $this->records->ofTitle($titleId)->log($this->resultHandler, __METHOD__);
        if ($locks->isFailure()) {
            return Response::html('');
        }
        $of = array_values(array_filter($locks->getValue(), static fn(TitleLocks $one): bool => $one->type === $source));

        return $of === [] ? Response::html('') : Response::html($this->viewRenderer->render('partials/media-detail/metadata-locks.php', [
            'titleId' => $titleId,
            'source'  => $source,
            'locks'   => $of,
            'notice'  => $notice,
            'failed'  => $failed,
        ]));
    }
}
