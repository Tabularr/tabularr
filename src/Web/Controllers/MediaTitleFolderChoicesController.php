<?php

declare(strict_types=1);

namespace App\Web\Controllers;

use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\ResultHandler;
use App\Web\Http\Request;
use App\Web\Http\Response;
use App\Web\Services\MediaTitleFolderChoiceService;

/**
 * The `/ui/title-folder-choices/*` endpoints behind a Find Renamed Title Folders's Keep Names and Stop
 * Keeping buttons. Each takes the run's id and the selected rows' file ids.
 */
final class MediaTitleFolderChoicesController
{
    public function __construct(
        private readonly MediaTitleFolderChoiceService $service,
        private readonly ResultHandler $resultHandler,
        private readonly LoggerInterface $logger,
    ) {}

    public function keep(Request $request): Response
    {
        return $this->handle($request, fn(int $jobId, array $fileIds): Result => $this->service->keep($jobId, $fileIds), __METHOD__);
    }

    public function forget(Request $request): Response
    {
        return $this->handle($request, fn(int $jobId, array $fileIds): Result => $this->service->forget($jobId, $fileIds), __METHOD__);
    }

    /** @param \Closure(int, list<int>): Result<string> $action */
    private function handle(Request $request, \Closure $action, string $origin): Response
    {
        $jobId = Cast::toInt($request->getBodyParam('job_id', 0));
        $raw = $request->getBodyParam('media_file_ids', []);
        $fileIds = [];
        foreach (is_array($raw) ? $raw : [] as $value) {
            $id = Cast::toInt($value);
            if ($id > 0) {
                $fileIds[] = $id;
            }
        }
        if ($jobId < 1 || $fileIds === []) {
            $this->logger->notice('Title folder choices need job_id and media_file_ids.', LogCategory::forClass(self::class));
            return Response::json(['ok' => false, 'error' => 'Select the rows first.'], 400);
        }

        $result = $action($jobId, $fileIds)->log($this->resultHandler, $origin);
        if ($result->isFailure()) {
            return Response::json(['ok' => false, 'error' => ReaderMessage::of($result)], $result->isInvalidArgumentFailure() ? 400 : 500);
        }

        return Response::json(['ok' => true, 'message' => $result->getValue()]);
    }
}
