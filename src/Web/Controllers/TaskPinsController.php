<?php

declare(strict_types=1);

namespace App\Web\Controllers;

use App\Core\Http\RequestJson;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\Json;
use App\Core\Utils\ResultHandler;
use App\Web\Http\Request;
use App\Web\Http\Response;
use App\Web\Services\PinnedTasks\PinnedTaskList;
use App\Web\Services\PinnedTasks\PinnedTaskService;

/**
 * The `/ui/task-pins/*` endpoints behind the Run Task modal's pin buttons and Pinned view.
 *
 * Each one changes the stored pins and answers with the whole list in display order, so the
 * page redraws the header strip, the context menu and the modal from one reply.
 */
final class TaskPinsController
{
    public function __construct(
        private readonly PinnedTaskService $pinnedTaskService,
        private readonly ResultHandler $resultHandler,
        private readonly LoggerInterface $logger,
    ) {}

    public function list(Request $request): Response
    {
        return Response::json(['ok' => true, 'data' => $this->pinnedTaskService->current()->toArray()]);
    }

    public function pin(Request $request): Response
    {
        $taskKey = trim($request->getStringInput('task_key'));
        if ($taskKey === '') {
            $this->logger->notice('pin task_key required', LogCategory::forClass(self::class));
            return Response::json(['ok' => false, 'error' => 'task_key is required'], 400);
        }

        return $this->respond($this->pinnedTaskService->pin($taskKey), __METHOD__);
    }

    public function unpin(Request $request): Response
    {
        $taskKey = trim($request->getStringInput('task_key'));
        if ($taskKey === '') {
            $this->logger->notice('unpin task_key required', LogCategory::forClass(self::class));
            return Response::json(['ok' => false, 'error' => 'task_key is required'], 400);
        }

        return $this->respond($this->pinnedTaskService->unpin($taskKey), __METHOD__);
    }

    public function reorder(Request $request): Response
    {
        // A form post carries the list as one JSON field, and a JSON body carries it as an array.
        $raw = $request->getBodyParam('task_keys', null);
        if (is_string($raw) && Json::isValid($raw)) {
            $raw = RequestJson::decodeArrayOrEmpty($raw);
        }
        if (!is_array($raw)) {
            $this->logger->notice('reorder task_keys must be an array', LogCategory::forClass(self::class));
            return Response::json(['ok' => false, 'error' => 'task_keys must be an array'], 400);
        }

        $taskKeys = [];
        foreach ($raw as $value) {
            $taskKeys[] = trim(Cast::toString($value));
        }

        return $this->respond($this->pinnedTaskService->reorder($taskKeys), __METHOD__);
    }

    public function sortAlphabetically(Request $request): Response
    {
        return $this->respond($this->pinnedTaskService->sortAlphabetically(), __METHOD__);
    }

    /** @param Result<PinnedTaskList> $result */
    private function respond(Result $result, string $origin): Response
    {
        $result = $result->log($this->resultHandler, $origin);
        if ($result->isFailure()) {
            $status = $result->isInvalidArgumentFailure() ? 400 : 500;
            $this->logger->log(
                $status === 400 ? LogLevel::Notice : LogLevel::Error,
                'Pinned tasks not changed: ' . $result->getMessage(),
                LogCategory::forClass(self::class),
            );
            return Response::json(['ok' => false, 'error' => ReaderMessage::of($result)], $status);
        }

        return Response::json(['ok' => true, 'data' => $result->getValue()->toArray()]);
    }
}
