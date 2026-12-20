<?php

declare(strict_types=1);

namespace App\Web\Api\V1\Controllers;

use App\Core\Utils\Cast;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Tasks\Execution\History\JobFileState;
use App\Tasks\Jobs\TaskJobRepository;
use App\Tasks\Logging\TaskLogRepository;
use App\Tasks\Logging\TaskLogStitcher;
use App\Web\Api\CallerPathTranslator;
use App\Web\Api\V1\Http\CollectionRequest;
use App\Web\Api\V1\Http\Page;
use App\Web\Api\V1\Http\Problem;
use App\Web\Api\V1\Http\QueryParameters;
use App\Web\Api\V1\Http\SortSpec;
use App\Web\Api\V1\Http\V1Responder;
use App\Web\Api\V1\Queries\JobFileQuery;
use App\Web\Api\V1\Queries\KeysetOrder;
use App\Web\Api\V1\Resources\JobFileResource;
use App\Web\Api\V1\V1Auth;
use App\Web\Http\Request;
use App\Web\Http\Response;

/**
 * `/api/v1/jobs/{id}/files` and `/api/v1/jobs/{id}/log`: what a run did to each file, and the
 * log it saved.
 *
 * Both read `runtime.db`. The log is the one the task monitor shows for a finished run, with
 * each file's own output in place. While a run is going, its saved log holds what the
 * background runner wrote, and the worker writes the rest when the run ends, so a line number
 * is stable only once the job is finished.
 */
final class JobOutputController
{
    public function __construct(
        private readonly V1Auth $auth,
        private readonly TaskJobRepository $taskJobRepository,
        private readonly JobFileQuery $jobFiles,
        private readonly TaskLogRepository $taskLogRepository,
        private readonly TaskLogStitcher $taskLogStitcher,
        private readonly CallerPathTranslator $paths,
        private readonly ResultHandler $resultHandler,
    ) {}

    /** `GET /api/v1/jobs/{id}/files`, with `tasks:read`, filtered by `state`. */
    public function files(Request $request): Response
    {
        $caller = $this->auth->authorize($request, JobsController::SCOPE_READ);
        if ($caller instanceof Problem) {
            return V1Responder::problem($request, $caller);
        }
        $collection = CollectionRequest::fromRequest($request, ['state'], null);
        if ($collection instanceof Problem) {
            return V1Responder::problem($request, $collection);
        }
        $stateName = QueryParameters::oneOf($request, 'state', JobFileResource::STATES);
        if ($stateName instanceof Problem) {
            return V1Responder::problem($request, $stateName);
        }
        $state = $stateName === null ? null : JobFileState::from(array_flip(JobFileResource::STATES)[$stateName]);
        $jobId = $this->existingJob($request);
        if ($jobId instanceof Response) {
            return $jobId;
        }
        $order = KeysetOrder::build(new SortSpec([['field' => 'position', 'descending' => false]]), JobFileQuery::SORT_EXPRESSIONS, 'l.seq', $collection->page->after);
        if ($order instanceof Problem) {
            return V1Responder::problem($request, $order);
        }
        $page = $this->jobFiles->page($jobId, $state, $order, $collection->page->fetchLimit())->log($this->resultHandler, __METHOD__);
        if ($page->isFailure()) {
            return V1Read::failed($request, 'job files');
        }
        $path = $this->paths->toCaller($caller->token);

        return V1Read::collection($request, $collection, $page->getValue(), static fn(array $entry): array => JobFileResource::toArray($entry['record'], $path));
    }

    /** `GET /api/v1/jobs/{id}/log`, with `tasks:read`: the saved log, a line per row. */
    public function log(Request $request): Response
    {
        $caller = $this->auth->authorize($request, JobsController::SCOPE_READ);
        if ($caller instanceof Problem) {
            return V1Responder::problem($request, $caller);
        }
        $collection = CollectionRequest::fromRequest($request, [], null);
        if ($collection instanceof Problem) {
            return V1Responder::problem($request, $collection);
        }
        $after = 0;
        if ($collection->page->after !== null) {
            $after = Cast::toPositiveIntOrNull($collection->page->after['line'] ?? null);
            if ($after === null) {
                return V1Responder::problem($request, Problem::invalidField('cursor', 'invalid', 'cursor is not one this API issued.'));
            }
        }
        $jobId = $this->existingJob($request);
        if ($jobId instanceof Response) {
            return $jobId;
        }
        $text = $this->savedLog($jobId);
        if ($text === null) {
            return V1Read::failed($request, 'job log');
        }

        $lines = $text === '' ? [] : (preg_split('/\R/', rtrim($text, "\r\n")) ?: []);
        $fetched = [];
        foreach (array_slice($lines, $after, $collection->page->fetchLimit(), true) as $index => $line) {
            // A line is a sentence Tabularr wrote, so a name it marks reads as plain words.
            $fetched[] = ['line' => $index + 1, 'text' => NameMark::plain($line)];
        }
        [$rows, $block] = Page::fromFetched($collection->page, $fetched, static fn(array $row): array => ['line' => $row['line']]);

        return V1Responder::collection($request, $rows, $block);
    }

    /**
     * The job's saved log with each file's output in place, or each file's output alone for a
     * run that saved no job log, as the task monitor shows it. Null when it cannot be read.
     */
    private function savedLog(int $jobId): ?string
    {
        $raw = $this->taskLogRepository->getJobLog($jobId)->log($this->resultHandler, __METHOD__);
        if ($raw->isFailure()) {
            return null;
        }
        $text = $this->taskLogStitcher->stitch($raw->getValue());
        if (trim($text) !== '') {
            return $text;
        }
        $files = $this->taskLogRepository->getAvailableFileLogs($jobId)->log($this->resultHandler, __METHOD__);

        return $files->isFailure() ? null : $files->getValue();
    }

    /** The id of the job the route names, or the answer when there is none or it cannot be read. */
    private function existingJob(Request $request): int|Response
    {
        $id = $request->getStrictRouteId();
        if ($id === null || $id < 1) {
            return V1Read::notFound($request, 'job', $id);
        }
        $found = $this->taskJobRepository->getById($id)->log($this->resultHandler, __METHOD__);
        if ($found->isFileNotFoundFailure()) {
            return V1Read::notFound($request, 'job', $id);
        }

        return $found->isFailure() ? V1Read::failed($request, 'job') : $id;
    }
}
