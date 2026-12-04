<?php

declare(strict_types=1);

namespace App\Web\Api\V1\Controllers;

use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Models\ResultStatus;
use App\Core\Utils\Cast;
use App\Core\Utils\ResultHandler;
use App\Tasks\Jobs\TaskJob;
use App\Tasks\Jobs\TaskJobRepository;
use App\Web\Api\V1\Http\ErrorCode;
use App\Web\Api\V1\Http\Problem;
use App\Web\Api\V1\Http\V1Responder;
use App\Web\Api\V1\Resources\JobResource;
use App\Web\Http\Request;
use App\Web\Http\Response;

/**
 * The answer of every v1 request that starts work: `202` with the queued job and a
 * `Location` naming it, as docs/API.md "Long work is a job" fixes, or the refusal.
 *
 * A skipped launch, such as the same task already running for the path, is `409`
 * `conflict`. A database failure is `500` `internal_error`, and any other refusal is
 * `task_launch_failed` with the task engine's reason.
 */
final class V1JobAnswer
{
    public function __construct(
        private readonly TaskJobRepository $taskJobRepository,
        private readonly JobResource $jobResource,
        private readonly ResultHandler $resultHandler,
        private readonly LoggerInterface $logger,
    ) {}

    /**
     * A launch whose value carries the task engine's `job_id`.
     *
     * @param Result<mixed> $launched
     */
    public function launched(Request $request, Result $launched): Response
    {
        if ($launched->isFailureOrNoOp()) {
            return $this->refused($request, $launched);
        }

        $value = Cast::toStringKeyedArray($launched->getValue());
        $warning = Cast::toString($value['first_scan_warning'] ?? '');

        return $this->queued($request, Cast::toInt($value['job_id'] ?? 0), $warning === '' ? [] : [$warning]);
    }

    /**
     * The `202` with the queued job, and the launch's warnings when it has any.
     *
     * @param list<string> $warnings
     */
    public function queued(Request $request, int $jobId, array $warnings = []): Response
    {
        $job = $this->job($jobId);
        if ($job instanceof Problem) {
            return V1Responder::problem($request, $job);
        }
        $response = $warnings === []
            ? V1Responder::data($request, $this->jobResource->toArray($job), 202)
            : V1Responder::dataWithWarnings($request, $this->jobResource->toArray($job), $warnings, 202);

        return $response->withHeader('Location', '/api/v1/jobs/' . $job->id);
    }

    /** @param Result<mixed> $launched A no-op or a failure. */
    public function refused(Request $request, Result $launched): Response
    {
        $skipped = $launched->getStatus() === ResultStatus::NoOp;
        // A notice, because the launch's own Result is the refusal's one Events row.
        $this->logger->notice(sprintf('The API launch was %2$s: %1$s', $launched->getMessage(), $skipped ? 'skipped' : 'refused'), LogCategory::forClass(self::class));
        $code = match (true) {
            $skipped => ErrorCode::Conflict,
            $launched->isDatabaseFailure() => ErrorCode::InternalError,
            default => ErrorCode::TaskLaunchFailed,
        };

        return V1Responder::problem($request, new Problem($code, ReaderMessage::of($launched)));
    }

    /** The job with this id, or the problem that says why there is none. */
    public function job(int $id): TaskJob|Problem
    {
        if ($id < 1) {
            return new Problem(ErrorCode::NotFound, 'No job has this ID.');
        }
        $found = $this->taskJobRepository->getById($id)->log($this->resultHandler, __METHOD__);
        if ($found->isFileNotFoundFailure()) {
            return new Problem(ErrorCode::NotFound, sprintf('No job has the ID %d.', $id));
        }
        if ($found->isFailure()) {
            return new Problem(ErrorCode::InternalError, 'The job could not be read. The log names the request ID.');
        }

        return $found->getValue();
    }
}
